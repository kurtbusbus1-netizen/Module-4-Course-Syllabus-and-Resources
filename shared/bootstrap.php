<?php
// What this file does: Starts every page (config, error log, security headers, session, SQLite PDO, CSRF, and helpers).
// Who can use it: Included at the top of every PHP page in Module 4.
// What it uses: shared/config.php, validate.php, notifications.php, uploads.php, auth.php, ui.php, and migrate.php.

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
$CONFIG = require __DIR__ . '/config.php';
date_default_timezone_set($CONFIG['app']['timezone']);

// ---------- Error logging (never expose raw stack traces to normal users) ----------
ini_set('display_errors', $CONFIG['debug'] ? '1' : '0');
ini_set('log_errors', '1');

function log_error_line(string $message): string
{
    $errorId = strtoupper(bin2hex(random_bytes(4)));
    $logDir  = APP_ROOT . '/database/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'CLI';
    $uri    = $_SERVER['REQUEST_URI'] ?? '';
    $entry  = '[' . date('H:i:s') . "] [$errorId] $method $uri\n$message\n\n";
    @file_put_contents($logDir . '/error-' . date('Y-m-d') . '.log', $entry, FILE_APPEND | LOCK_EX);
    return $errorId;
}

set_exception_handler(function (Throwable $ex): void {
    global $CONFIG;
    $errorId = log_error_line((string)$ex);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, (string)$ex . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Something went wrong</title>'
        . '<body style="font-family:system-ui,sans-serif;background:#fbf3f2;color:#111;display:grid;place-items:center;min-height:100vh;margin:0;padding:24px">'
        . '<div style="max-width:520px;background:#fff;border:1px solid #f0dfe0;border-radius:20px;padding:32px;box-shadow:0 18px 40px -22px rgba(109,0,17,.25)">'
        . '<h1 style="margin:0 0 8px;font-size:22px;color:#260006">Something went wrong</h1>'
        . '<p style="margin:0 0 16px;line-height:1.6">We recorded the issue so an administrator can check it. Please go back and try again.</p>'
        . '<p style="margin:0 0 20px"><code style="background:#fbf2f2;padding:4px 8px;border-radius:6px">Ref: ' . $errorId . '</code></p>'
        . '<a href="javascript:history.back()" style="color:#003136;font-weight:700">Go back</a>'
        . ($CONFIG['debug'] ? '<pre style="white-space:pre-wrap;font-size:12px;margin-top:16px">' . htmlspecialchars((string)$ex, ENT_QUOTES, 'UTF-8') . '</pre>' : '')
        . '</div></body>';
    exit;
});

// ---------- Security Headers ----------
function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

if (PHP_SAPI !== 'cli') {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; font-src 'self'; frame-ancestors 'self'; form-action 'self'; base-uri 'self'");
}

// ---------- Session & 30-minute idle auto-logout ----------
if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    session_name('sis_mod4_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => is_https_request(),
    ]);
    session_start();

    $idleSeconds = (int)$CONFIG['security']['idle_minutes'] * 60;
    if (!empty($_SESSION['uid']) && isset($_SESSION['last_seen']) && (time() - (int)$_SESSION['last_seen']) > $idleSeconds) {
        $_SESSION = ['timed_out' => 1];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = time();
}

// ---------- Database (PDO SQLite with foreign keys ON) ----------
function db(): PDO
{
    static $pdo = null;
    global $CONFIG;
    if ($pdo === null) {
        $dbPath = $CONFIG['db']['path'];
        if (!is_dir(dirname($dbPath))) {
            mkdir(dirname($dbPath), 0775, true);
        }
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $pdo->exec('PRAGMA synchronous = NORMAL');
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    foreach (array_values($params) as $index => $value) {
        $type = match (true) {
            is_int($value)  => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default         => PDO::PARAM_STR,
        };
        $stmt->bindValue($index + 1, $value, $type);
    }
    $stmt->execute();
    return $stmt;
}

function q_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function q_one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function q_val(string $sql, array $params = [])
{
    $val = q($sql, $params)->fetchColumn();
    return $val === false ? null : $val;
}

function now_sql(): string
{
    return date('Y-m-d H:i:s');
}

// ---------- Audit Log ----------
function audit(string $action, ?string $entity = null, ?int $entityId = null, array $details = []): void
{
    $user = function_exists('current_user') ? current_user() : null;
    try {
        q(
            "INSERT INTO audit_log (user_id, user_name, action, entity, entity_id, details, ip)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            [
                $user['id'] ?? null,
                $user['name'] ?? 'System',
                $action,
                $entity,
                $entityId,
                $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
                substr((string)($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45),
            ]
        );
    } catch (Throwable $ex) {
        log_error_line('Audit log write failed: ' . $ex->getMessage());
    }
}

function log_resource_history(int $resourceId, string $action, string $details, ?int $userId = null): void
{
    $actorId = $userId ?? (function_exists('current_user') ? (current_user()['id'] ?? null) : null);
    try {
        q(
            "INSERT INTO resource_history (resource_id, action, details, user_id) VALUES (?, ?, ?, ?)",
            [$resourceId, $action, $details, $actorId]
        );
    } catch (Throwable $ex) {
        log_error_line('Resource history write failed: ' . $ex->getMessage());
    }
}

// ---------- Syllabus Versioning Helper ----------
function record_syllabus_version(int $syllabusId, string $changeNote = '', ?int $actorId = null): int
{
    $syl = q_one("SELECT * FROM syllabi WHERE id = ?", [$syllabusId]);
    if (!$syl) {
        return 0;
    }
    $nextVersion = ((int)q_val("SELECT COALESCE(MAX(version_number), 0) FROM syllabus_versions WHERE syllabus_id = ?", [$syllabusId])) + 1;
    $comps       = q_all("SELECT name, percent FROM grading_components WHERE syllabus_id = ? ORDER BY sort_order ASC, id ASC", [$syllabusId]);
    $units       = q_all("SELECT week_number, title FROM units WHERE syllabus_id = ? ORDER BY sort_order ASC, week_number ASC, id ASC", [$syllabusId]);
    $userId      = $actorId ?? (function_exists('current_user') ? (current_user()['id'] ?? null) : null);

    q(
        "INSERT INTO syllabus_versions
         (syllabus_id, version_number, status_snapshot, overview, objectives, grading_policy, grading_components, units_snapshot, file_name, change_note, created_by, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        [
            $syllabusId,
            $nextVersion,
            (string)$syl['status'],
            (string)$syl['overview'],
            (string)$syl['objectives'],
            (string)$syl['grading_policy'],
            json_encode($comps, JSON_UNESCAPED_UNICODE),
            json_encode($units, JSON_UNESCAPED_UNICODE),
            $syl['file_name'],
            $changeNote,
            $userId,
            now_sql(),
        ]
    );
    q("UPDATE syllabi SET current_version = ? WHERE id = ?", [$nextVersion, $syllabusId]);
    return $nextVersion;
}

// ---------- URLs & Redirects ----------
function base_url(): string
{
    static $base = null;
    if ($base === null) {
        $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
        $dir = preg_replace('#/(1-accounts|2-terms-subjects|3-syllabus|4-resources|5-dashboard|shared|database)$#', '', $dir);
        $base = rtrim((string)$dir, '/');
    }
    return $base;
}

function url(string $path = ''): string
{
    return base_url() . '/' . ltrim($path, '/');
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

function current_script(): string
{
    return basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
}

function current_rel_path(): string
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $base   = base_url();
    if ($base !== '' && str_starts_with($script, $base . '/')) {
        $script = substr($script, strlen($base) + 1);
    }
    return ltrim($script, '/');
}

// ---------- Output, Input & Flash Helpers ----------
function e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function app_name(): string
{
    global $CONFIG;
    return $CONFIG['app']['name'];
}

function school_name(): string
{
    global $CONFIG;
    return $CONFIG['app']['school'];
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function input(string $key, string $default = ''): string
{
    $val = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($val) ? trim($val) : $default;
}

function old(string $key, string $default = ''): string
{
    $val = $_POST[$key] ?? $default;
    return e(is_string($val) ? $val : $default);
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = [$type, $message];
}

function take_flashes(): array
{
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $items;
}

// ---------- CSRF Protection ----------
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    if (!is_post()) {
        return;
    }
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        if (function_exists('render_error')) {
            render_error(419, 'Session expired', 'Your security token expired or did not match. Go back, refresh the page, and try again.');
        }
        http_response_code(419);
        exit('Your session expired or the security token is invalid. Go back, refresh the page, and try again.');
    }
}

// ---------- Formatting Helpers ----------
function fmt_date(?string $dateStr, string $format = 'M j, Y'): string
{
    if (!$dateStr) {
        return '';
    }
    $ts = strtotime($dateStr);
    return $ts ? date($format, $ts) : $dateStr;
}

function fmt_datetime(?string $dateStr): string
{
    return fmt_date($dateStr, 'M j, Y · g:i A');
}

function format_bytes(?int $bytes): string
{
    if ($bytes === null || $bytes <= 0) {
        return '—';
    }
    $units = ['B', 'KB', 'MB', 'GB'];
    $size  = (float)$bytes;
    $idx   = 0;
    while ($size >= 1024 && $idx < count($units) - 1) {
        $size /= 1024;
        $idx++;
    }
    return ($idx === 0 ? (string)(int)$size : number_format($size, 1)) . ' ' . $units[$idx];
}

function is_new_resource(?string $uploadedAt): bool
{
    if (!$uploadedAt) {
        return false;
    }
    $ts = strtotime($uploadedAt);
    return $ts !== false && (time() - $ts) <= (7 * 86400);
}

function file_ext(?string $fileName): string
{
    if (!$fileName) {
        return '';
    }
    return strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
}

function current_term(): ?array
{
    $term = q_one("SELECT * FROM terms WHERE is_current = 1 ORDER BY id DESC LIMIT 1");
    if (!$term) {
        $term = q_one("SELECT * FROM terms ORDER BY start_date DESC, id DESC LIMIT 1");
    }
    return $term;
}

// ---------- Load Shared Modules ----------
require_once __DIR__ . '/validate.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/migrate.php';

// Auto-create tables and seed demo data on first run
try {
    run_migrations();
} catch (PDOException $ex) {
    log_error_line('Database migration failed: ' . $ex->getMessage());
    http_response_code(503);
    exit('<!doctype html><meta charset="utf-8"><title>Database unavailable</title>'
        . '<body style="font-family:system-ui,sans-serif;padding:40px;max-width:600px">'
        . '<h1>Cannot open the database</h1>'
        . '<p>Make sure the <code>database/</code> folder is writable and PHP has the <code>pdo_sqlite</code> extension enabled.</p>'
        . '</body>');
}
