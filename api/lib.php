<?php

declare(strict_types=1);

const APP_VERSION = '1.0.0';
const MAX_FILE = 50 * 1024 * 1024;
const ROLES = ['admin', 'contributor', 'reviewer'];

// Ekstensi yang boleh diunggah beserta tipe yang dikirim saat dibuka.
const FILE_TYPES = [
    'pdf' => 'application/pdf',
    'doc' => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls' => 'application/vnd.ms-excel',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'ppt' => 'application/vnd.ms-powerpoint',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'csv' => 'text/csv',
    'txt' => 'text/plain',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'webp' => 'image/webp',
    'mp4' => 'video/mp4',
    'zip' => 'application/zip',
];
const INLINE_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'mp4', 'txt'];

final class ApiError extends Exception
{
    public function __construct(public int $status, public string $key, string $message = '')
    {
        parent::__construct($message ?: $key);
    }
}

function fail(int $status, string $key): never
{
    throw new ApiError($status, $key);
}

function send(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function config(): ?array
{
    static $config = false;
    if ($config === false) {
        $file = config_path();
        $config = is_file($file) ? require $file : null;
    }
    return $config;
}

function config_path(): string
{
    return getenv('ZERO_CONFIG') ?: __DIR__ . '/config.php';
}

function storage_path(string $sub = ''): string
{
    $base = getenv('ZERO_STORAGE') ?: dirname(__DIR__) . '/storage';
    // Subfolder bernama acak: isinya tidak bisa ditebak walaupun server tidak menutup folder storage
    $private = config()['storage'] ?? '';
    return $base . ($private === '' ? '' : '/' . $private) . ($sub === '' ? '' : '/' . $sub);
}

function connect(array $c): PDO
{
    $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4";
    $pdo = new PDO($dsn, $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 8,
    ]);
    $pdo->exec("SET time_zone = '+07:00'");
    return $pdo;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $config = config() ?? fail(503, 'not_installed');
        $pdo = connect($config['db']);
    }
    return $pdo;
}

function run(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    foreach ($params as $k => $v) {
        $type = match (true) {
            is_int($v) => PDO::PARAM_INT,
            is_bool($v) => PDO::PARAM_INT,
            $v === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
        $st->bindValue(is_int($k) ? $k + 1 : $k, is_bool($v) ? (int) $v : $v, $type);
    }
    $st->execute();
    return $st;
}

function rows(string $sql, array $params = []): array
{
    return run($sql, $params)->fetchAll();
}

function row(string $sql, array $params = []): ?array
{
    return run($sql, $params)->fetch() ?: null;
}

function value(string $sql, array $params = []): mixed
{
    return run($sql, $params)->fetchColumn();
}

function insert(string $table, array $data): int
{
    $cols = implode(',', array_map(fn($c) => "`$c`", array_keys($data)));
    $marks = implode(',', array_fill(0, count($data), '?'));
    run("INSERT INTO `$table` ($cols) VALUES ($marks)", array_values($data));
    return (int) db()->lastInsertId();
}

function transaction(callable $fn): mixed
{
    db()->beginTransaction();
    try {
        $result = $fn();
        db()->commit();
        return $result;
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function body(): array
{
    static $body = null;
    if ($body === null) {
        if (str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data')) {
            $body = $_POST;
        } else {
            $raw = file_get_contents('php://input') ?: '';
            $body = $raw === '' ? [] : json_decode($raw, true);
            if (!is_array($body)) {
                fail(400, 'invalid_request');
            }
        }
    }
    return $body;
}

function str(string $key, int $max = 255, bool $required = false): string
{
    $v = body()[$key] ?? '';
    if (!is_scalar($v)) {
        fail(422, 'invalid_' . $key);
    }
    $v = trim((string) $v);
    if ($required && $v === '') {
        fail(422, 'required_' . $key);
    }
    if (mb_strlen($v) > $max) {
        fail(422, 'too_long_' . $key);
    }
    return $v;
}

function flag(string $key): bool
{
    return filter_var(body()[$key] ?? false, FILTER_VALIDATE_BOOL);
}

function ids(string $key): array
{
    $v = body()[$key] ?? [];
    if (is_string($v)) {
        $v = json_decode($v, true) ?? [];
    }
    if (!is_array($v)) {
        fail(422, 'invalid_' . $key);
    }
    return array_values(array_unique(array_filter(array_map('intval', $v), fn($n) => $n > 0)));
}

function date_or_null(string $key): ?string
{
    $v = str($key, 10);
    if ($v === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        fail(422, 'invalid_' . $key);
    }
    return $v;
}

function http_url(string $v, string $key = 'url'): string
{
    $scheme = strtolower((string) parse_url($v, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true) || !filter_var($v, FILTER_VALIDATE_URL)) {
        fail(422, 'invalid_' . $key);
    }
    return $v;
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function origin(): string
{
    return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
}

/** Alamat folder Zero, misalnya "/" atau "/zero/". */
function base_path(): string
{
    $uri = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    return preg_match('#^(/(?:.*/)?)api(?:/|$)#', $uri, $m) ? $m[1] : '/';
}

function google_redirect(): string
{
    return origin() . base_path() . 'api/index.php?r=google/callback';
}

function boot_session(): void
{
    $dir = storage_path('sessions');
    if (is_dir($dir) && is_writable($dir)) {
        session_save_path($dir);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
    }
    ini_set('session.gc_maxlifetime', (string) (12 * 3600));
    ini_set('session.use_strict_mode', '1');
    session_name('zero_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => base_path(),
        'httponly' => true,
        'secure' => is_https(),
        'samesite' => 'Lax',
    ]);
    session_start();
}

function user(): ?array
{
    static $user = false;
    if ($user === false) {
        $id = $_SESSION['uid'] ?? null;
        $user = $id ? row('SELECT * FROM users WHERE id = ? AND active = 1', [$id]) : null;
        // Kata sandi yang diganti membatalkan sesi lama
        if ($user && ($_SESSION['stamp'] ?? '') !== $user['stamp']) {
            $user = null;
        }
    }
    return $user;
}

function need(string ...$roles): array
{
    $u = user() ?? fail(401, 'login_required');
    if ($u['must_change']) {
        fail(403, 'password_change_required');
    }
    if ($roles && !in_array($u['role'], $roles, true)) {
        fail(403, 'forbidden');
    }
    return $u;
}

function sign_in(array $u): void
{
    session_regenerate_id(true);
    $_SESSION = ['uid' => (int) $u['id'], 'stamp' => $u['stamp']];
    run('UPDATE users SET last_login = ? WHERE id = ?', [now(), (int) $u['id']]);
}

function public_user(array $u): array
{
    return [
        'id' => (int) $u['id'],
        'name' => $u['name'],
        'email' => $u['email'],
        'role' => $u['role'],
        'active' => (bool) $u['active'],
        'mustChange' => (bool) $u['must_change'],
        'lastLogin' => $u['last_login'],
    ];
}

function log_activity(string $action, string $subject = ''): void
{
    insert('activity', [
        'user_id' => user()['id'] ?? $_SESSION['uid'] ?? null,
        'action' => $action,
        'subject' => mb_substr($subject, 0, 255),
        'created_at' => now(),
    ]);
}

function setting(string $key): ?string
{
    $v = value('SELECT v FROM settings WHERE k = ?', [$key]);
    return $v === false ? null : $v;
}

function set_setting(string $key, string $v): void
{
    run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$key, $v]);
}

function ini_bytes(string $v): int
{
    $n = (int) $v;
    return match (strtolower(substr(trim($v), -1))) {
        'g' => $n * 1024 ** 3,
        'm' => $n * 1024 ** 2,
        'k' => $n * 1024,
        default => $n,
    };
}

function upload_limit(): int
{
    $post = ini_bytes((string) ini_get('post_max_size'));
    $file = ini_bytes((string) ini_get('upload_max_filesize'));
    return min(MAX_FILE, $post > 0 ? $post : MAX_FILE, $file > 0 ? $file : MAX_FILE);
}

/** Menyimpan satu berkas unggahan dengan nama acak tanpa ekstensi. */
function store_upload(): array
{
    if (!$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > ini_bytes((string) ini_get('post_max_size'))) {
        fail(413, 'file_too_large');
    }
    $f = $_FILES['file'] ?? fail(422, 'required_file');
    if (is_array($f['error'])) {
        fail(422, 'invalid_file');
    }
    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > MAX_FILE) {
        fail(413, 'file_too_large');
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        fail(422, 'upload_failed');
    }
    $name = basename(str_replace('\\', '/', $f['name']));
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!isset(FILE_TYPES[$ext])) {
        fail(422, 'file_type_not_allowed');
    }
    $sub = date('Y/m');
    $dir = storage_path('files/' . $sub);
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
        fail(500, 'storage_not_writable');
    }
    $path = $sub . '/' . bin2hex(random_bytes(16));
    if (!move_uploaded_file($f['tmp_name'], storage_path('files/' . $path))) {
        fail(500, 'storage_not_writable');
    }
    return ['kind' => 'file', 'filename' => mb_substr($name, -200), 'path' => $path, 'ext' => $ext, 'size' => (int) $f['size'], 'url' => null];
}

/** Sebagian hosting mematikan set_time_limit, dan memanggilnya di sana membuat galat. */
function no_time_limit(): void
{
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }
}

function send_file(array $v, bool $download): never
{
    if ($v['kind'] === 'link') {
        header('Location: ' . http_url($v['url']), true, 302);
        exit;
    }
    $file = storage_path('files/' . $v['path']);
    if (!is_file($file)) {
        fail(404, 'file_missing');
    }
    session_write_close();
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    no_time_limit();
    $inline = !$download && in_array($v['ext'], INLINE_TYPES, true);
    $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $v['filename']);
    header('Content-Type: ' . (FILE_TYPES[$v['ext']] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($file));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($v['filename']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($file);
    exit;
}

function schema(): array
{
    $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $id = 'id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    return [
        'settings' => "CREATE TABLE settings (k VARCHAR(64) NOT NULL PRIMARY KEY, v TEXT NOT NULL) $o",
        'users' => "CREATE TABLE users ($id, name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, must_change TINYINT(1) NOT NULL DEFAULT 0, stamp CHAR(16) NOT NULL, last_login DATETIME NULL, created_at DATETIME NOT NULL) $o",
        'periods' => "CREATE TABLE periods ($id, name VARCHAR(120) NOT NULL, ts_year SMALLINT UNSIGNED NOT NULL, submit_on DATE NULL, expires_on DATE NULL, is_active TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL) $o",
        'documents' => "CREATE TABLE documents ($id, title VARCHAR(255) NOT NULL, description TEXT NOT NULL, category VARCHAR(30) NOT NULL, number VARCHAR(120) NOT NULL DEFAULT '', year SMALLINT UNSIGNED NULL, tags VARCHAR(500) NOT NULL DEFAULT '', confidential TINYINT(1) NOT NULL DEFAULT 0, current_version INT UNSIGNED NULL, uploaded_by INT UNSIGNED NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, deleted_at DATETIME NULL, KEY list_idx (deleted_at, updated_at), KEY cat_idx (category), FOREIGN KEY (uploaded_by) REFERENCES users(id)) $o",
        'document_versions' => "CREATE TABLE document_versions ($id, document_id INT UNSIGNED NOT NULL, version SMALLINT UNSIGNED NOT NULL, kind VARCHAR(10) NOT NULL, filename VARCHAR(255) NOT NULL DEFAULT '', path VARCHAR(255) NULL, ext VARCHAR(10) NOT NULL DEFAULT '', size BIGINT UNSIGNED NOT NULL DEFAULT 0, url TEXT NULL, uploaded_by INT UNSIGNED NOT NULL, created_at DATETIME NOT NULL, UNIQUE KEY v_idx (document_id, version), FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE, FOREIGN KEY (uploaded_by) REFERENCES users(id)) $o",
        'document_grants' => "CREATE TABLE document_grants (document_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, PRIMARY KEY (document_id, user_id), FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) $o",
        'evidence' => "CREATE TABLE evidence ($id, period_id INT UNSIGNED NOT NULL, indicator_no TINYINT UNSIGNED NOT NULL, item TINYINT UNSIGNED NOT NULL, document_id INT UNSIGNED NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'pending', note VARCHAR(500) NOT NULL DEFAULT '', linked_by INT UNSIGNED NULL, verified_by INT UNSIGNED NULL, verified_at DATETIME NULL, created_at DATETIME NOT NULL, UNIQUE KEY e_idx (period_id, indicator_no, item, document_id), KEY d_idx (document_id), FOREIGN KEY (period_id) REFERENCES periods(id) ON DELETE CASCADE, FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE, FOREIGN KEY (linked_by) REFERENCES users(id) ON DELETE SET NULL, FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL) $o",
        'waivers' => "CREATE TABLE waivers (period_id INT UNSIGNED NOT NULL, indicator_no TINYINT UNSIGNED NOT NULL, item TINYINT UNSIGNED NOT NULL, reason VARCHAR(500) NOT NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL, PRIMARY KEY (period_id, indicator_no, item), FOREIGN KEY (period_id) REFERENCES periods(id) ON DELETE CASCADE, FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL) $o",
        'table_data' => "CREATE TABLE table_data (period_id INT UNSIGNED NOT NULL, table_key VARCHAR(8) NOT NULL, content LONGTEXT NOT NULL, version INT UNSIGNED NOT NULL, updated_by INT UNSIGNED NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (period_id, table_key), FOREIGN KEY (period_id) REFERENCES periods(id) ON DELETE CASCADE, FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL) $o",
        'assessments' => "CREATE TABLE assessments (period_id INT UNSIGNED NOT NULL, indicator_no TINYINT UNSIGNED NOT NULL, score TINYINT UNSIGNED NOT NULL, reason TEXT NOT NULL, updated_by INT UNSIGNED NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (period_id, indicator_no), FOREIGN KEY (period_id) REFERENCES periods(id) ON DELETE CASCADE, FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL) $o",
        'narratives' => "CREATE TABLE narratives (period_id INT UNSIGNED NOT NULL, section VARCHAR(20) NOT NULL, content LONGTEXT NOT NULL, version INT UNSIGNED NOT NULL, updated_by INT UNSIGNED NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (period_id, section), FOREIGN KEY (period_id) REFERENCES periods(id) ON DELETE CASCADE, FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL) $o",
        'comments' => "CREATE TABLE comments ($id, period_id INT UNSIGNED NOT NULL, indicator_no TINYINT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, content TEXT NOT NULL, resolved TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, KEY c_idx (period_id, indicator_no), FOREIGN KEY (period_id) REFERENCES periods(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id)) $o",
        'shares' => "CREATE TABLE shares ($id, period_id INT UNSIGNED NOT NULL, label VARCHAR(120) NOT NULL, token CHAR(48) NOT NULL UNIQUE, allow_confidential TINYINT(1) NOT NULL DEFAULT 0, expires_at DATETIME NOT NULL, revoked_at DATETIME NULL, last_used DATETIME NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL, FOREIGN KEY (period_id) REFERENCES periods(id) ON DELETE CASCADE, FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL) $o",
        'share_documents' => "CREATE TABLE share_documents (share_id INT UNSIGNED NOT NULL, document_id INT UNSIGNED NOT NULL, PRIMARY KEY (share_id, document_id), FOREIGN KEY (share_id) REFERENCES shares(id) ON DELETE CASCADE, FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE) $o",
        'activity' => "CREATE TABLE activity ($id, user_id INT UNSIGNED NULL, action VARCHAR(40) NOT NULL, subject VARCHAR(255) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, KEY a_idx (created_at), FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL) $o",
        'login_attempts' => "CREATE TABLE login_attempts ($id, k CHAR(64) NOT NULL, created_at DATETIME NOT NULL, KEY l_idx (k, created_at)) $o",
    ];
}
