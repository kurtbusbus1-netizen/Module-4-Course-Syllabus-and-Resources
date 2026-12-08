<?php
// What this file does: Security router for PHP's built-in server that blocks direct access to private folders and files.
// Who can use it: Passed automatically to PHP by start.bat (not opened directly in a browser).
// What it uses: PHP request path inspection only.

$requestPath = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

$isPrivate =
    str_starts_with($requestPath, '/database/')
    || str_starts_with($requestPath, '/filesTeam/')
    || str_starts_with($requestPath, '/docs/')
    || preg_match('#^/shared/.*\.php$#i', $requestPath)
    || $requestPath === '/router.php'
    || preg_match('#^/[^/]+\.pdf$#i', $requestPath)
    || preg_match('#/\.#', $requestPath)
    || preg_match('#\.(md|bat|sh|sql|sqlite|sqlite-wal|sqlite-shm|log)$#i', $requestPath);

if ($isPrivate) {
    http_response_code(403);
    exit('Forbidden');
}

// Serve static files directly when they exist on disk
$fullPath = __DIR__ . $requestPath;
if ($requestPath !== '/' && is_file($fullPath) && !str_ends_with(strtolower($fullPath), '.php')) {
    return false;
}

return false;
