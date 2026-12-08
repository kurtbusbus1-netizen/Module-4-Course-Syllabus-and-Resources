<?php
declare(strict_types=1);

require __DIR__ . '/shared/bootstrap.php';
require __DIR__ . '/shared/sso.php';

$token = trim((string)($_GET['token'] ?? ''));
if ($token === '') {
    redirect('1-accounts/login.php');
}

$verified = sis_verify_with_sis($token);
if ($verified === null) {
    flash('error', 'Single sign-on link is invalid or expired. Please sign in normally.');
    redirect('1-accounts/login.php');
}

$sisUser = $verified['user'];
$email = strtolower(trim((string)($sisUser['email'] ?? '')));
$name  = trim((string)($sisUser['name'] ?? 'SIS User'));
$sisRole = trim((string)($sisUser['role'] ?? 'student'));
$progCode = strtoupper(trim((string)($sisUser['program_code'] ?? '')));

$mappedRole = match ($sisRole) {
    'super_admin', 'admin' => 'admin',
    'chair'                => 'chair',
    'instructor'           => 'faculty',
    default                => 'student',
};

$user = $email !== '' ? q_one('SELECT * FROM users WHERE lower(email) = ?', [$email]) : null;
if (!$user) {
    $progId = $progCode !== '' ? q_val('SELECT id FROM programs WHERE UPPER(code) = ?', [$progCode]) : null;
    $dept = $progCode !== '' ? program_to_department($progCode) : '';
    $pwHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    q(
        'INSERT INTO users (name, email, password_hash, role, program_id, department, sis_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$name, $email, $pwHash, $mappedRole, $progId ? (int)$progId : null, $dept, (int)($sisUser['uid'] ?? 0)]
    );
    $uid = (int)db()->lastInsertId();
    $user = q_one('SELECT * FROM users WHERE id = ?', [$uid]);
}

session_regenerate_id(true);
$_SESSION['uid'] = (int)$user['id'];
$_SESSION['last_seen'] = time();
if (!empty($verified['sis_url'])) {
    $_SESSION['sis_return_url'] = (string)$verified['sis_url'];
}
unset($_SESSION['timed_out']);
current_user(true);

audit('sso_login', 'user', (int)$user['id'], ['role' => $user['role']]);
flash('ok', 'Signed in via SIS as ' . $user['name'] . '.');
redirect(home_for($user));
