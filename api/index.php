<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80100) {
    header('Content-Type: application/json', true, 503);
    exit('{"error":"php_too_old"}');
}
require __DIR__ . '/lib.php';

date_default_timezone_set('Asia/Jakarta');
ini_set('display_errors', '0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: SAMEORIGIN');

// Bentuk utama: api/index.php?r=documents/5. Bentuk /api/documents/5 tetap diterima jika server mendukungnya.
$path = is_string($_GET['r'] ?? null)
    ? trim($_GET['r'], '/')
    : trim((string) preg_replace('#^.*/api(?:/index\.php)?(?=/|$)#', '', (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)), '/');
$method = $_SERVER['REQUEST_METHOD'];
// Sebagian hosting memblokir PUT dan DELETE, jadi keduanya dikirim sebagai POST dengan header ini.
if ($method === 'POST' && in_array($_SERVER['HTTP_X_ZERO_METHOD'] ?? '', ['PUT', 'DELETE'], true)) {
    $method = $_SERVER['HTTP_X_ZERO_METHOD'];
}

const ROUTE_FILES = ['setup', 'auth', 'documents', 'periods', 'share', 'admin', 'restore'];

$routes = [];
function route(string $method, string $pattern, callable $fn): void
{
    global $routes;
    $routes[] = [$method, '#^' . $pattern . '$#', $fn];
}
foreach (ROUTE_FILES as $file) {
    require __DIR__ . "/routes/$file.php";
}

try {
    // Header khusus tidak bisa dikirim situs lain tanpa izin CORS, jadi ini menahan CSRF.
    if (!in_array($method, ['GET', 'HEAD'], true) && ($_SERVER['HTTP_X_ZERO'] ?? '') !== '1') {
        fail(403, 'bad_origin');
    }
    boot_session();
    foreach ($routes as [$m, $pattern, $fn]) {
        if ($m === $method && preg_match($pattern, $path, $match)) {
            array_shift($match);
            send($fn(...$match) ?? ['ok' => true]);
        }
    }
    fail(404, 'not_found');
} catch (ApiError $e) {
    send(['error' => $e->key], $e->status);
} catch (Throwable $e) {
    $id = bin2hex(random_bytes(4));
    @file_put_contents(storage_path('error.log'), sprintf("[%s] %s %s %s: %s in %s:%d\n", now(), $id, $method, $path, $e->getMessage(), $e->getFile(), $e->getLine()), FILE_APPEND);
    send(['error' => 'server_error', 'ref' => $id], 500);
}
