<?php

declare(strict_types=1);

function temp_password(): string
{
    $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $p = '';
    for ($i = 0; $i < 14; $i++) {
        $p .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $p;
}

function check_role(): string
{
    $role = str('role', 20, true);
    if (!in_array($role, ROLES, true)) {
        fail(422, 'invalid_role');
    }
    return $role;
}

function other_admins(int $id): int
{
    return (int) value("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1 AND id <> ?", [$id]);
}

route('GET', 'users', function () {
    $u = need();
    $list = rows('SELECT * FROM users ORDER BY name');
    return $u['role'] === 'admin'
        ? array_map('public_user', $list)
        // Pengguna lain hanya perlu nama untuk memberi izin dokumen
        : array_values(array_map(fn($x) => ['id' => (int) $x['id'], 'name' => $x['name'], 'role' => $x['role'], 'active' => true], array_filter($list, fn($x) => $x['active'])));
});

route('POST', 'users', function () {
    need('admin');
    $email = check_email();
    if (value('SELECT 1 FROM users WHERE email = ?', [$email])) {
        fail(409, 'email_in_use');
    }
    $password = temp_password();
    $name = str('name', 120, true);
    insert('users', ['name' => $name, 'email' => $email, 'password_hash' => check_password($password), 'role' => check_role(), 'must_change' => true, 'stamp' => bin2hex(random_bytes(8)), 'created_at' => now()]);
    log_activity('user_added', $name);
    return ['password' => $password];
});

route('PUT', 'users/(\d+)', function (string $id) {
    need('admin');
    $x = row('SELECT * FROM users WHERE id = ?', [(int) $id]) ?? fail(404, 'not_found');
    $role = check_role();
    $active = flag('active');
    if ($x['role'] === 'admin' && ($role !== 'admin' || !$active) && other_admins((int) $id) === 0) {
        fail(422, 'last_admin');
    }
    $email = check_email();
    if (value('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$email, (int) $id])) {
        fail(409, 'email_in_use');
    }
    $name = str('name', 120, true);
    run('UPDATE users SET name = ?, email = ?, role = ?, active = ? WHERE id = ?', [$name, $email, $role, $active, (int) $id]);
    log_activity('user_updated', $name);
});

route('POST', 'users/(\d+)/reset', function (string $id) {
    need('admin');
    $x = row('SELECT * FROM users WHERE id = ?', [(int) $id]) ?? fail(404, 'not_found');
    $password = temp_password();
    run('UPDATE users SET password_hash = ?, must_change = 1, stamp = ? WHERE id = ?', [check_password($password), bin2hex(random_bytes(8)), (int) $id]);
    log_activity('user_reset', $x['name']);
    return ['password' => $password];
});

route('GET', 'settings', function () {
    need('admin');
    return [
        'programme' => setting('programme'),
        'googleEnabled' => setting('google_enabled') === '1',
        'googleClientId' => setting('google_client_id') ?? '',
        'googleHasSecret' => (string) setting('google_client_secret') !== '',
        'googleRedirect' => google_redirect(),
        'https' => is_https(),
        'uploadLimit' => upload_limit(),
        'zip' => extension_loaded('zip'),
        'storageUsed' => (int) value('SELECT COALESCE(SUM(size), 0) FROM document_versions'),
    ];
});

route('PUT', 'settings', function () {
    need('admin');
    set_setting('programme', str('programme', 160, true));
    set_setting('google_client_id', str('googleClientId', 255));
    if (str('googleClientSecret', 255) !== '') {
        set_setting('google_client_secret', str('googleClientSecret', 255));
    }
    set_setting('google_enabled', flag('googleEnabled') ? '1' : '0');
    log_activity('settings_saved');
});

route('GET', 'activity', function () {
    $u = need();
    $limit = max(1, min(200, (int) ($_GET['limit'] ?? 50)));
    // Riwayat masuk hanya untuk Admin
    $where = $u['role'] === 'admin' ? '1 = 1' : "a.action NOT IN ('login', 'password_changed', 'user_added', 'user_updated', 'user_reset', 'settings_saved', 'backup_downloaded', 'backup_restored')";
    return rows("SELECT a.id, a.action, a.subject, a.created_at createdAt, u.name FROM activity a LEFT JOIN users u ON u.id = a.user_id WHERE $where ORDER BY a.id DESC LIMIT $limit");
});

function dump_sql(string $file): void
{
    $out = fopen($file, 'w');
    fwrite($out, "-- Cadangan Zero " . APP_VERSION . ' ' . now() . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
    foreach (schema() as $table => $create) {
        fwrite($out, "DROP TABLE IF EXISTS `$table`;\n$create;\n");
        if ($table === 'login_attempts') {
            continue;
        }
        $st = db()->query("SELECT * FROM `$table`");
        while ($r = $st->fetch()) {
            $values = array_map(fn($v) => match (true) {
                $v === null => 'NULL',
                is_int($v) => (string) $v,
                default => db()->quote((string) $v),
            }, $r);
            fwrite($out, "INSERT INTO `$table` (`" . implode('`,`', array_keys($r)) . '`) VALUES (' . implode(',', $values) . ");\n");
        }
        fwrite($out, "\n");
    }
    fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\n");
    fclose($out);
}

route('GET', 'backup', function () {
    need('admin');
    if (!extension_loaded('zip')) {
        fail(501, 'zip_missing');
    }
    log_activity('backup_downloaded');
    session_write_close();
    no_time_limit();
    $sql = tempnam(storage_path(), 'sql');
    $zipFile = tempnam(storage_path(), 'zip');
    register_shutdown_function(function () use ($sql, $zipFile) {
        @unlink($sql);
        @unlink($zipFile);
    });
    dump_sql($sql);
    $zip = new ZipArchive();
    $zip->open($zipFile, ZipArchive::OVERWRITE);
    $zip->addFile($sql, 'database.sql');
    foreach (rows('SELECT DISTINCT path FROM document_versions WHERE path IS NOT NULL') as $f) {
        $full = storage_path('files/' . $f['path']);
        if (is_file($full)) {
            $zip->addFile($full, 'storage/files/' . $f['path']);
            $zip->setCompressionName('storage/files/' . $f['path'], ZipArchive::CM_STORE);
        }
    }
    if (!$zip->close()) {
        fail(500, 'backup_failed');
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($zipFile));
    header('Content-Disposition: attachment; filename="zero-backup-' . date('Ymd-His') . '.zip"');
    header('Cache-Control: no-store');
    readfile($zipFile);
    exit;
});
