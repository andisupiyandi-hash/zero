<?php

// Hanya untuk mencoba di laptop: coba-lokal.cmd
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (preg_match('#^/api(/|$)#', $path)) {
    require __DIR__ . '/api/index.php';
    return true;
}
$public = is_dir(__DIR__ . '/dist/client') ? __DIR__ . '/dist/client' : __DIR__;
$file = realpath($public . $path);
if (preg_match('#^/(assets/|favicon)#', $path)) {
    if (!$file || !is_file($file) || !str_starts_with($file, realpath($public))) {
        http_response_code(404);
        return true;
    }
    $types = ['js' => 'text/javascript', 'css' => 'text/css', 'svg' => 'image/svg+xml', 'woff2' => 'font/woff2', 'json' => 'application/json'];
    header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
    readfile($file);
    return true;
}
if (!in_array($path, ['/', '/index.php', '/index.html'], true)) {
    header('Location: /#/' . ltrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'), true, 302);
    return true;
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
readfile($public . '/index.html');
return true;