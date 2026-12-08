<?php
declare(strict_types=1);

function sis_sso_cfg(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $path = __DIR__ . '/sso.local.php';
    $cfg = is_file($path) ? (array)(require $path) : [];
    return $cfg;
}

function sis_verify_with_sis(string $token): ?array
{
    $cfg = sis_sso_cfg();
    $key = trim((string)($cfg['shared_key'] ?? ''));
    $sisBase = rtrim(trim((string)($cfg['sis_local_url'] ?? 'http://localhost:8086')), '/');
    if ($key === '' || $sisBase === '' || $token === '') {
        return null;
    }

    $body = json_encode(['token' => $token, 'module' => 'syllabus']);
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\nX-SIS-Key: $key\r\n",
            'content'       => $body,
            'timeout'       => 4,
            'ignore_errors' => true,
        ],
    ]);
    $resp = @file_get_contents($sisBase . '/api/sso_verify.php', false, $ctx);
    if (!is_string($resp) || $resp === '') {
        return null;
    }
    $json = json_decode($resp, true);
    if (!is_array($json) || empty($json['ok']) || empty($json['user'])) {
        return null;
    }
    return $json;
}

function sis_back_url(): string
{
    $cfg = sis_sso_cfg();
    $local = rtrim(trim((string)($cfg['sis_local_url'] ?? 'http://localhost:8086')), '/');
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if (preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host)) {
        return $local;
    }
    if (!empty($_SESSION['sis_return_url']) && preg_match('#^https?://#i', (string)$_SESSION['sis_return_url'])) {
        return rtrim((string)$_SESSION['sis_return_url'], '/');
    }
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 1.5, 'ignore_errors' => true]]);
    $raw = @file_get_contents($local . '/api/modules.php?check=0', false, $ctx);
    if (is_string($raw)) {
        $j = json_decode($raw, true);
        if (is_array($j) && !empty($j['sis_url'])) {
            return rtrim((string)$j['sis_url'], '/');
        }
    }
    return $local;
}
