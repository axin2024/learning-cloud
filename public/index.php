<?php
declare(strict_types=1);

use LearningCloud\Http;

require dirname(__DIR__) . '/src/bootstrap.php';

$path = parse_url($_SERVER['UNENCODED_URL'] ?? $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (PHP_SAPI === 'cli-server' && in_array($path, ['/workspace.css', '/workspace.js', '/enterprise.js', '/study.js', '/coursework.js',
    '/exams.js', '/credentials.js', '/verify.js', '/transfers.js', '/learning-paths.js', '/reports.js', '/practicums.js',
    '/qrcode.js', '/certification.js', '/review-media.js', '/role-qualifications.js', '/workshops.js'], true)) {
    return false;
}
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; media-src 'self' https: blob:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
if ($method === 'GET' && $path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    readfile(dirname(__DIR__) . '/resources/workspace.html');
    exit;
}

if ($method === 'GET' && $path === '/verify') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    readfile(dirname(__DIR__) . '/resources/verify.html');
    exit;
}

if (is_string($path) && preg_match('~^/practicums/[1-9][0-9]*/submissions$~D', $path)) {
    $path = '/api' . $path;
}
if (is_string($path) && ($path === '/healthz' || str_starts_with($path, '/api/'))) {
    (new Http())->handle($method, $path);
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Not found\n";
