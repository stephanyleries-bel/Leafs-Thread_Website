<?php
/**
 * Leafs & Thread — Local Security Router for PHP's Built-In Server
 * Usage: php -S 127.0.0.1:8080 router.php
 */

declare(strict_types=1);

$projectRoot = realpath(__DIR__);
if ($projectRoot === false) {
    http_response_code(500);
    exit('Server configuration error.');
}

require_once $projectRoot . '/errors/error-page.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net; font-src 'self' https://fonts.gstatic.com data:; img-src 'self' data: blob:; media-src 'self'; connect-src 'self' https://psgc.gitlab.io; frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'");

$parsedPath  = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path        = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';
$decodedPath = rawurldecode($path);
$lowerPath   = strtolower($decodedPath);

// Block null bytes & path traversal
if (str_contains($decodedPath, "\0") || str_contains($decodedPath, '..') || str_contains($decodedPath, '\\')) {
    lt_render_error_page(403, $path, 'Malformed or suspicious path request was blocked.');
}

// Block hidden dotfiles & dot-directories (.env, .git, .htaccess, etc.)
foreach (explode('/', trim($decodedPath, '/')) as $segment) {
    if ($segment !== '' && str_starts_with($segment, '.')) {
        lt_render_error_page(403, $path, 'Direct access to hidden configuration or repository files is restricted.');
    }
}

// Block internal directories, sensitive files, and common scanner probes
$restrictedPrefixes = ['/config', '/database', '/storage', '/wp-admin', '/wp-content', '/phpmyadmin', '/cgi-bin'];
foreach ($restrictedPrefixes as $prefix) {
    if ($lowerPath === $prefix || str_starts_with($lowerPath, $prefix . '/')) {
        lt_render_error_page(403, $path, 'Access to internal directories and protected routes is restricted.');
    }
}

$restrictedFiles = ['/router.php', '/errors/error-page.php', '/readme.md', '/wp-login.php', '/xmlrpc.php', '/phpinfo.php'];
$blockedExts     = ['sql', 'env', 'bak', 'log', 'ini', 'sh', 'bat', 'ps1', 'md'];
$ext             = strtolower(pathinfo($decodedPath, PATHINFO_EXTENSION));

if (in_array($lowerPath, $restrictedFiles, true) || ($ext !== '' && in_array($ext, $blockedExts, true))) {
    lt_render_error_page(403, $path, 'Direct access to protected system files is not permitted.');
}

if ($decodedPath === '/') {
    return false;
}

$realTarget = realpath($projectRoot . DIRECTORY_SEPARATOR . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $decodedPath), DIRECTORY_SEPARATOR));
if ($realTarget === false) {
    lt_render_error_page(404, $path);
}

$normRoot   = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/';
$normTarget = str_replace('\\', '/', $realTarget);
if (stripos($normTarget, $normRoot) !== 0) {
    lt_render_error_page(403, $path, 'Access outside the public application root is forbidden.');
}

if (is_dir($realTarget)) {
    lt_render_error_page(403, $path, 'Directory listing is disabled to protect site structure and internal files.');
}

return false;
