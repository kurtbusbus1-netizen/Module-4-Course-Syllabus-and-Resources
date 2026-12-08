<?php
// What this file does: Handles login/logout, role guards, and program/enrollment-based course access rules.
// Who can use it: Internal helper loaded automatically by shared/bootstrap.php.
// What it uses: PHP sessions, password_verify(), users/programs/courses/enrollments tables, and audit().

const ROLE_LABELS = [
    'admin'   => 'Administrator',
    'dean'    => 'Dean',
    'chair'   => 'Department Chair',
    'faculty' => 'Faculty',
    'student' => 'Student',
];

const DEPARTMENTS = [
    'IT'  => 'Information Technology (IT)',
    'CS'  => 'Computer Science (CS)',
    'IS'  => 'Information Systems (IS)',
    'EMC' => 'Entertainment & Multimedia Computing (EMC)',
    'GEN' => 'General Education (GEN)',
];

function department_label(?string $code): string
{
    $clean = strtoupper(trim((string)$code));
    return DEPARTMENTS[$clean] ?? ($clean !== '' ? $clean : '—');
}

/**
 * Maps an official program code (e.g., BSCS, BSIT, BSIS, BSEMC) to its short department label.
 */
function program_to_department(?string $programCode): string
{
    $code = strtoupper(trim((string)$programCode));
    return match (true) {
        $code === 'BSCS'  || str_starts_with($code, 'CS')  => 'CS',
        $code === 'BSIT'  || str_starts_with($code, 'IT')  => 'IT',
        $code === 'BSIS'  || str_starts_with($code, 'IS')  => 'IS',
        $code === 'BSEMC' || str_starts_with($code, 'EMC') => 'EMC',
        default                                            => $code,
    };
}

/**
 * Formats a user's program label for badges and profile screens.
 */
function user_program_label(?array $user): string
{
    if (!$user) {
        return '—';
    }
    $code = trim((string)($user['program_code'] ?? ''));
    $name = trim((string)($user['program_name'] ?? ''));
    if ($code !== '' && $name !== '') {
        return $code . ' — ' . $name;
    }
    return $code !== '' ? $code : '—';
}

function current_user(bool $reload = false): ?array
{
    static $cached = false;
    if ($reload) {
        $cached = false;
    }
    if ($cached !== false) {
        return $cached;
    }
    $uid = $_SESSION['uid'] ?? null;
    if (!$uid) {
        $cached = null;
        return null;
    }
    $user = q_one(
        "SELECT u.id, u.name, u.email, u.role, u.program_id, u.department, u.created_at,
                p.code AS program_code, p.name AS program_name
         FROM users u
         LEFT JOIN programs p ON p.id = u.program_id
         WHERE u.id = ?",
        [(int)$uid]
    );
    if (!$user) {
        unset($_SESSION['uid']);
        $cached = null;
        return null;
    }
    $cached = $user;
    return $cached;
}

function home_for(?array $user): string
{
    if (!$user) {
        return '1-accounts/login.php';
    }
    return match ($user['role']) {
        'admin'   => '5-dashboard/admin.php',
        'dean'    => '5-dashboard/dean.php',
        'chair'   => '5-dashboard/chair.php',
        'faculty' => '5-dashboard/faculty.php',
        default   => '5-dashboard/student.php',
    };
}

function attempt_login(string $email, string $password): ?string
{
    $cleanEmail = strtolower(trim($email));
    if ($cleanEmail === '' || $password === '') {
        return 'Please enter both your email and password.';
    }

    $user = q_one("SELECT * FROM users WHERE lower(email) = ?", [$cleanEmail]);
    if (!$user || !password_verify($password, $user['password_hash'])) {
        return 'Invalid email or password. Please check your credentials and try again.';
    }

    session_regenerate_id(true);
    $_SESSION['uid']       = (int)$user['id'];
    $_SESSION['last_seen'] = time();
    unset($_SESSION['timed_out']);
    current_user(true);

    audit('login', 'user', (int)$user['id'], ['role' => $user['role']]);
    return null;
}

function logout_user(): void
{
    $user = current_user();
    if ($user) {
        audit('logout', 'user', (int)$user['id']);
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        if (!empty($_SESSION['timed_out'])) {
            unset($_SESSION['timed_out']);
            flash('info', 'You were signed out after 30 minutes of inactivity. Please log in again.');
        } else {
            flash('info', 'Please log in to continue.');
        }
        redirect('1-accounts/login.php');
    }
    return $user;
}

function require_role(string ...$roles): array
{
    $user = require_login();
    if (!in_array($user['role'], $roles, true)) {
        audit('access_denied', 'page', null, ['script' => current_rel_path(), 'role' => $user['role']]);
        render_error(403, 'Access denied', 'Your account role (' . (ROLE_LABELS[$user['role']] ?? $user['role']) . ') does not have permission to view this page.');
    }
    return $user;
}

/**
 * Fetches a course offering with joined subject, term, program, instructor, and syllabus summary.
 */
function fetch_course(int $courseId): ?array
{
    return q_one(
        "SELECT c.*,
                p.code AS program_code, p.name AS program_name,
                s.code AS subject_code, s.title AS subject_title, s.department AS subject_department,
                s.units AS subject_units, s.description AS subject_description,
                t.name AS term_name, t.is_current AS term_is_current,
                u.name AS instructor_name, u.email AS instructor_email, u.program_id AS instructor_program_id,
                sy.id AS syllabus_id, COALESCE(sy.status, 'draft') AS syllabus_status
         FROM courses c
         LEFT JOIN programs p ON p.id = c.program_id
         JOIN subjects s ON s.id = c.subject_id
         JOIN terms t ON t.id = c.term_id
         JOIN users u ON u.id = c.instructor_id
         LEFT JOIN syllabi sy ON sy.course_id = c.id
         WHERE c.id = ?",
        [$courseId]
    );
}

/**
 * True if the user can edit/submit a course syllabus.
 * ONLY the Faculty member assigned to that course (within their own program) can author or submit it.
 */
function can_edit_syllabus(array $user, int $courseId): bool
{
    if ($user['role'] !== 'faculty') {
        return false;
    }
    $progId = (int)($user['program_id'] ?? 0);
    if ($progId <= 0) {
        return false;
    }
    return (int)q_val(
        "SELECT COUNT(*) FROM courses WHERE id = ? AND instructor_id = ? AND program_id = ?",
        [$courseId, (int)$user['id'], $progId]
    ) > 0;
}

/**
 * True if the user can manage learning resources (upload/edit/archive/delete) for a course.
 * Admin can manage resources system-wide; Faculty can manage ONLY courses assigned to them in their program.
 */
function can_manage_course(array $user, int $courseId): bool
{
    if ($user['role'] === 'admin') {
        return true;
    }
    if ($user['role'] === 'faculty') {
        return can_edit_syllabus($user, $courseId);
    }
    return false;
}

/**
 * True if the user can review/approve/return a syllabus:
 * - Dean: final approver across all programs
 * - Department Chair: first reviewer, scoped strictly to courses in their own program (program_id)
 * - Admin, Faculty, Student: never
 */
function can_approve_syllabus(array $user, ?int $courseProgramId = null): bool
{
    if ($user['role'] === 'dean') {
        return true;
    }
    if ($user['role'] === 'chair') {
        $userProgId = (int)($user['program_id'] ?? 0);
        if ($userProgId <= 0) {
            return false;
        }
        if ($courseProgramId !== null) {
            return $courseProgramId === $userProgId;
        }
        return true;
    }
    return false;
}

/**
 * True if the user can view a course:
 * - Admin: any course (read-only for syllabi)
 * - Dean: any course across all programs
 * - Chair: ONLY courses whose program matches the chair's program
 * - Faculty: ONLY courses assigned to them in their program
 * - Student: ONLY courses they are currently enrolled in (matching their program)
 */
function can_view_course(array $user, int $courseId): bool
{
    if (in_array($user['role'], ['admin', 'dean'], true)) {
        return true;
    }
    $progId = (int)($user['program_id'] ?? 0);
    if ($progId <= 0) {
        return false;
    }
    if ($user['role'] === 'chair') {
        return (int)q_val(
            "SELECT COUNT(*) FROM courses WHERE id = ? AND program_id = ?",
            [$courseId, $progId]
        ) > 0;
    }
    if ($user['role'] === 'faculty') {
        return can_edit_syllabus($user, $courseId);
    }
    if ($user['role'] === 'student') {
        return (int)q_val(
            "SELECT COUNT(*)
             FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             WHERE e.course_id = ? AND e.student_id = ? AND c.program_id = ?",
            [$courseId, (int)$user['id'], $progId]
        ) > 0;
    }
    return false;
}

/**
 * Returns the list of courses accessible to the given user (for dropdowns & listings).
 */
function accessible_courses_for(array $user): array
{
    $baseSql = "SELECT c.id, c.subject_id, c.program_id, c.section_code, c.instructor_id, c.term_id,
                       p.code AS program_code,
                       s.code AS subject_code, s.title AS subject_title, s.department AS subject_department, s.units AS subject_units,
                       t.name AS term_name, t.is_current AS term_is_current,
                       u.name AS instructor_name,
                       COALESCE(sy.status, 'draft') AS syllabus_status
                FROM courses c
                LEFT JOIN programs p ON p.id = c.program_id
                JOIN subjects s ON s.id = c.subject_id
                JOIN terms t ON t.id = c.term_id
                JOIN users u ON u.id = c.instructor_id
                LEFT JOIN syllabi sy ON sy.course_id = c.id";

    if (in_array($user['role'], ['admin', 'dean'], true)) {
        return q_all("$baseSql ORDER BY t.is_current DESC, t.start_date DESC, s.code ASC, c.section_code ASC");
    }

    $progId = (int)($user['program_id'] ?? 0);
    if ($progId <= 0) {
        return [];
    }

    if ($user['role'] === 'chair') {
        return q_all(
            "$baseSql WHERE c.program_id = ? ORDER BY t.is_current DESC, t.start_date DESC, s.code ASC, c.section_code ASC",
            [$progId]
        );
    }
    if ($user['role'] === 'faculty') {
        return q_all(
            "$baseSql WHERE c.instructor_id = ? AND c.program_id = ? ORDER BY t.is_current DESC, t.start_date DESC, s.code ASC, c.section_code ASC",
            [(int)$user['id'], $progId]
        );
    }
    return q_all(
        "$baseSql JOIN enrollments e ON e.course_id = c.id
         WHERE e.student_id = ? AND c.program_id = ?
         ORDER BY t.is_current DESC, t.start_date DESC, s.code ASC, c.section_code ASC",
        [(int)$user['id'], $progId]
    );
}
