<?php
// What this file does: Auto-creates SQLite tables on first run, upgrades older databases once per version, and seeds demo data.
// Who can use it: Internal helper loaded and executed by shared/bootstrap.php.
// What it uses: database/schema.sql, database/seed.php, and SQLite PRAGMA user_version.

const MOD4_SCHEMA_VERSION = 10;

function run_migrations(): void
{
    static $ran = false;
    if ($ran) {
        return;
    }
    $ran = true;

    $hasUsers = (int)q_val("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'users'");
    if ($hasUsers === 0) {
        $schemaFile = APP_ROOT . '/database/schema.sql';
        $sql        = (string)file_get_contents($schemaFile);
        $lines      = preg_split('/\R/', $sql) ?: [];
        $cleanLines = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*--/', $line)) {
                continue;
            }
            $cleanLines[] = $line;
        }
        $statements = array_filter(array_map('trim', explode(';', implode("\n", $cleanLines))));
        foreach ($statements as $statement) {
            if ($statement !== '') {
                db()->exec($statement);
            }
        }
        db()->exec('PRAGMA user_version = ' . MOD4_SCHEMA_VERSION);
    } else {
        // Only run non-destructive schema upgrades when the database version is behind
        $dbVersion = (int)q_val("PRAGMA user_version");
        if ($dbVersion < MOD4_SCHEMA_VERSION) {
            upgrade_existing_schema();
            db()->exec('PRAGMA user_version = ' . MOD4_SCHEMA_VERSION);
        }
    }

    // Automatically seed sample data when database is completely fresh (zero users)
    if ((int)q_val("SELECT COUNT(*) FROM users") === 0) {
        require_once APP_ROOT . '/database/seed.php';
        seed_mod4_data(false);
    } else {
        // Ensure a demo Department Chair account exists if demo accounts are present
        ensure_chair_demo_account();
    }
}

/**
 * Safely upgrades an existing mod4.sqlite database to support:
 * - Department Chair role (`chair`)
 * - Syllabus approval workflow (`pending_approval`, `returned`, review metadata)
 * - Syllabus version snapshots (`syllabus_versions`)
 * - Download counts (`resources.download_count`, `resource_downloads`)
 * - Notifications (`notifications`)
 */
function upgrade_existing_schema(): void
{
    $pdo = db();

    // 1. Upgrade users table if its CHECK constraint does not yet include 'chair'
    $usersSql = (string)q_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'users'");
    if ($usersSql !== '' && !str_contains($usersSql, "'chair'")) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        try {
            $pdo->exec("CREATE TABLE users_new (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                name          TEXT NOT NULL,
                email         TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role          TEXT NOT NULL CHECK (role IN ('admin', 'chair', 'faculty', 'student')),
                created_at    TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )");
            $pdo->exec("INSERT INTO users_new (id, name, email, password_hash, role, created_at)
                        SELECT id, name, email, password_hash, role, created_at FROM users");
            $pdo->exec("DROP TABLE users");
            $pdo->exec("ALTER TABLE users_new RENAME TO users");
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    // 2. Upgrade ancient v1 syllabi table if it has neither 'pending_approval' nor 'pending_chair'
    $sylSql = (string)q_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'syllabi'");
    if ($sylSql !== '' && !str_contains($sylSql, 'pending_approval') && !str_contains($sylSql, 'pending_chair')) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        try {
            $pdo->exec("CREATE TABLE syllabi_new (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                course_id       INTEGER NOT NULL UNIQUE,
                overview        TEXT NOT NULL DEFAULT '',
                objectives      TEXT NOT NULL DEFAULT '[]',
                grading_policy  TEXT NOT NULL DEFAULT '',
                file_path       TEXT DEFAULT NULL,
                file_name       TEXT DEFAULT NULL,
                file_size       INTEGER DEFAULT NULL,
                mime_type       TEXT DEFAULT NULL,
                status          TEXT NOT NULL DEFAULT 'draft'
                                CHECK (status IN ('draft', 'pending_approval', 'published', 'returned')),
                submitted_at    TEXT DEFAULT NULL,
                reviewed_by     INTEGER DEFAULT NULL,
                reviewed_at     TEXT DEFAULT NULL,
                review_note     TEXT NOT NULL DEFAULT '',
                current_version INTEGER NOT NULL DEFAULT 1,
                updated_at      TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
                FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
            )");
            $pdo->exec("INSERT INTO syllabi_new (id, course_id, overview, objectives, grading_policy, file_path, file_name, file_size, mime_type, status, updated_at)
                        SELECT id, course_id, overview, objectives, grading_policy, file_path, file_name, file_size, mime_type, status, updated_at FROM syllabi");
            $pdo->exec("DROP TABLE syllabi");
            $pdo->exec("ALTER TABLE syllabi_new RENAME TO syllabi");
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    // 3. Add download_count column to resources if missing
    $resCols = array_column(q_all("PRAGMA table_info(resources)"), 'name');
    if (!in_array('download_count', $resCols, true)) {
        $pdo->exec("ALTER TABLE resources ADD COLUMN download_count INTEGER NOT NULL DEFAULT 0");
    }

    // 3b. Add program & section columns to courses if missing, and backfill from section_code
    $courseCols = array_column(q_all("PRAGMA table_info(courses)"), 'name');
    if (!in_array('program', $courseCols, true)) {
        $pdo->exec("ALTER TABLE courses ADD COLUMN program TEXT NOT NULL DEFAULT ''");
    }
    if (!in_array('section', $courseCols, true)) {
        $pdo->exec("ALTER TABLE courses ADD COLUMN section TEXT NOT NULL DEFAULT ''");
    }
    $coursesToBackfill = q_all("SELECT id, section_code FROM courses WHERE program = '' OR section = ''");
    foreach ($coursesToBackfill as $row) {
        $parts   = explode('-', (string)$row['section_code'], 2);
        $program = strtoupper(trim($parts[0] ?? ''));
        $section = strtoupper(trim($parts[1] ?? $program));
        if (count($parts) === 1) {
            $program = '';
            $section = strtoupper(trim($parts[0]));
        }
        q("UPDATE courses SET program = ?, section = ? WHERE id = ?", [$program, $section, (int)$row['id']]);
    }

    // 4. Create new feature tables if missing
    $pdo->exec("CREATE TABLE IF NOT EXISTS syllabus_versions (
        id                 INTEGER PRIMARY KEY AUTOINCREMENT,
        syllabus_id        INTEGER NOT NULL,
        version_number     INTEGER NOT NULL,
        status_snapshot    TEXT NOT NULL DEFAULT 'draft',
        overview           TEXT NOT NULL DEFAULT '',
        objectives         TEXT NOT NULL DEFAULT '[]',
        grading_policy     TEXT NOT NULL DEFAULT '',
        grading_components TEXT NOT NULL DEFAULT '[]',
        units_snapshot     TEXT NOT NULL DEFAULT '[]',
        file_name          TEXT DEFAULT NULL,
        change_note        TEXT NOT NULL DEFAULT '',
        created_by         INTEGER DEFAULT NULL,
        created_at         TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        FOREIGN KEY (syllabus_id) REFERENCES syllabi(id) ON DELETE CASCADE,
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS resource_downloads (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        resource_id   INTEGER NOT NULL,
        user_id       INTEGER DEFAULT NULL,
        mode          TEXT NOT NULL DEFAULT 'download' CHECK (mode IN ('download', 'inline', 'link')),
        downloaded_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        FOREIGN KEY (resource_id) REFERENCES resources(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id     INTEGER NOT NULL,
        course_id   INTEGER DEFAULT NULL,
        resource_id INTEGER DEFAULT NULL,
        type        TEXT NOT NULL DEFAULT 'info',
        title       TEXT NOT NULL,
        message     TEXT NOT NULL DEFAULT '',
        link        TEXT NOT NULL DEFAULT '',
        is_read     INTEGER NOT NULL DEFAULT 0 CHECK (is_read IN (0, 1)),
        is_hidden   INTEGER NOT NULL DEFAULT 0 CHECK (is_hidden IN (0, 1)),
        created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
        FOREIGN KEY (resource_id) REFERENCES resources(id) ON DELETE CASCADE
    )");

    // 4b. Upgrade existing notifications table with course_id, resource_id, is_hidden if missing
    $notifCols = array_column(q_all("PRAGMA table_info(notifications)"), 'name');
    if (!in_array('course_id', $notifCols, true)) {
        $pdo->exec("ALTER TABLE notifications ADD COLUMN course_id INTEGER DEFAULT NULL");
    }
    if (!in_array('resource_id', $notifCols, true)) {
        $pdo->exec("ALTER TABLE notifications ADD COLUMN resource_id INTEGER DEFAULT NULL");
    }
    if (!in_array('is_hidden', $notifCols, true)) {
        $pdo->exec("ALTER TABLE notifications ADD COLUMN is_hidden INTEGER NOT NULL DEFAULT 0");
    }

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_syllabus_versions_syl ON syllabus_versions(syllabus_id, version_number)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_resource_downloads_res ON resource_downloads(resource_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notifications_user ON notifications(user_id, is_hidden, is_read, id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notifications_resource ON notifications(resource_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notifications_course ON notifications(course_id)");

    // 5. v4 upgrade: department scoping, submitted_by, and pending_chair status
    upgrade_v4_departments_and_workflow();

    // 6. v5 upgrade: add Dean role, pending_dean status, and chair_approved_by/at columns
    upgrade_v5_dean_role();

    // 7. v6 upgrade: add official programs & sections tables and map existing courses safely
    upgrade_v6_programs_and_sections();

    // 8. v7 upgrade: link users (student, faculty, chair) to official programs without losing existing data
    upgrade_v7_user_programs();

    // 9. v8 upgrade: add cross-module sis_id links + prerequisites, curricula, and course_meetings tables
    upgrade_v8_sis_cross_module_links();

    // 10. v9 upgrade: add seat capacity and room fields to courses (non-destructive)
    upgrade_v9_course_seats_and_room();

    // 11. v10 upgrade: enforce database-level numeric/room bounds via SQLite triggers
    upgrade_v10_validation_triggers();

    // 12. Clean up any stale notifications referencing archived/deleted/unenrolled/wrong-program items
    cleanup_stale_notifications();
}

/**
 * Migration cleanup: removes notifications for deleted resources and hides notifications
 * whose resource is archived or whose course syllabus is unpublished (for students).
 */
function cleanup_stale_notifications(): void
{
    // Backfill course_id from link where missing
    $missingCourse = q_all("SELECT id, link FROM notifications WHERE course_id IS NULL AND link LIKE '%course_id=%'");
    foreach ($missingCourse as $n) {
        if (preg_match('/course_id=(\d+)/', (string)$n['link'], $m)) {
            q("UPDATE notifications SET course_id = ? WHERE id = ?", [(int)$m[1], (int)$n['id']]);
        }
    }

    // Backfill resource_id from link where missing
    $missingRes = q_all("SELECT id, link FROM notifications WHERE resource_id IS NULL AND (link LIKE '%resource_id=%' OR link LIKE '%download.php?id=%')");
    foreach ($missingRes as $n) {
        if (preg_match('/(?:resource_id|download\.php\?id)=(\d+)/', (string)$n['link'], $m)) {
            q("UPDATE notifications SET resource_id = ? WHERE id = ?", [(int)$m[1], (int)$n['id']]);
        }
    }

    // Backfill legacy resource notifications (no resource_id in link) by matching course_id + quoted title in message
    $legacyResNotifs = q_all("SELECT id, course_id, message FROM notifications WHERE resource_id IS NULL AND type = 'resource' AND course_id IS NOT NULL");
    foreach ($legacyResNotifs as $ln) {
        if (preg_match('/"([^"]+)"/', (string)$ln['message'], $tm)) {
            $matchedId = q_val(
                "SELECT id FROM resources WHERE course_id = ? AND title = ? ORDER BY id DESC LIMIT 1",
                [(int)$ln['course_id'], $tm[1]]
            );
            if ($matchedId) {
                q("UPDATE notifications SET resource_id = ? WHERE id = ?", [(int)$matchedId, (int)$ln['id']]);
            } else {
                // Resource with that title no longer exists in that course — remove stale notification
                q("DELETE FROM notifications WHERE id = ?", [(int)$ln['id']]);
            }
        }
    }

    // Remove notifications pointing to resources that no longer exist
    q("DELETE FROM notifications WHERE resource_id IS NOT NULL AND resource_id NOT IN (SELECT id FROM resources)");

    // Hide notifications pointing to archived resources
    q("UPDATE notifications SET is_hidden = 1 WHERE resource_id IN (SELECT id FROM resources WHERE status <> 'active')");

    // Hide student resource/syllabus notifications for courses whose syllabus is not published
    q(
        "UPDATE notifications
         SET is_hidden = 1
         WHERE type IN ('resource', 'syllabus')
           AND user_id IN (SELECT id FROM users WHERE role = 'student')
           AND course_id IS NOT NULL
           AND course_id NOT IN (SELECT course_id FROM syllabi WHERE status = 'published')"
    );

    // Hide student course notifications if the student is not currently enrolled or program differs
    q(
        "UPDATE notifications
         SET is_hidden = 1
         WHERE course_id IS NOT NULL
           AND user_id IN (SELECT id FROM users WHERE role = 'student')
           AND NOT EXISTS (
               SELECT 1 FROM enrollments e
               JOIN courses c ON c.id = e.course_id
               JOIN users u ON u.id = e.student_id
               WHERE e.course_id = notifications.course_id
                 AND e.student_id = notifications.user_id
                 AND u.program_id IS NOT NULL
                 AND c.program_id = u.program_id
           )"
    );

    // Hide chair course notifications if the chair's program does not match the course program
    q(
        "UPDATE notifications
         SET is_hidden = 1
         WHERE course_id IS NOT NULL
           AND user_id IN (SELECT id FROM users WHERE role = 'chair')
           AND NOT EXISTS (
               SELECT 1 FROM courses c
               JOIN users u ON u.id = notifications.user_id
               WHERE c.id = notifications.course_id
                 AND u.program_id IS NOT NULL
                 AND c.program_id = u.program_id
           )"
    );

    // Hide faculty course notifications if they are not the course's assigned instructor
    q(
        "UPDATE notifications
         SET is_hidden = 1
         WHERE course_id IS NOT NULL
           AND user_id IN (SELECT id FROM users WHERE role = 'faculty')
           AND NOT EXISTS (
               SELECT 1 FROM courses c
               JOIN users u ON u.id = notifications.user_id
               WHERE c.id = notifications.course_id
                 AND c.instructor_id = u.id
                 AND u.program_id IS NOT NULL
                 AND c.program_id = u.program_id
           )"
    );

    // Hide syllabus/resource course notifications from Admin accounts (Admin only receives system events)
    q(
        "UPDATE notifications
         SET is_hidden = 1
         WHERE course_id IS NOT NULL
           AND type IN ('resource', 'syllabus', 'approval', 'returned', 'course')
           AND user_id IN (SELECT id FROM users WHERE role = 'admin')"
    );
}

/**
 * v4 Upgrade: Adds department to users & subjects, submitted_by to syllabi,
 * and safely converts pending_approval -> pending_chair without losing data.
 */
function upgrade_v4_departments_and_workflow(): void
{
    $pdo      = db();
    $userCols = array_column(q_all("PRAGMA table_info(users)"), 'name');
    if (!in_array('department', $userCols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN department TEXT NOT NULL DEFAULT ''");
    }

    $subCols = array_column(q_all("PRAGMA table_info(subjects)"), 'name');
    if (!in_array('department', $subCols, true)) {
        $pdo->exec("ALTER TABLE subjects ADD COLUMN department TEXT NOT NULL DEFAULT ''");
    }

    // Backfill subject departments from course code prefix (CS* -> CS, others -> IT)
    $pdo->exec("UPDATE subjects SET department = CASE WHEN upper(code) LIKE 'CS%' THEN 'CS' ELSE 'IT' END WHERE trim(department) = ''");

    // Upgrade syllabi table to support 'pending_chair' status and 'submitted_by' column without losing existing rows
    $sylSqlNow = (string)q_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'syllabi'");
    $sylCols   = array_column(q_all("PRAGMA table_info(syllabi)"), 'name');
    if ($sylSqlNow !== '' && (!str_contains($sylSqlNow, 'pending_chair') || !in_array('submitted_by', $sylCols, true))) {
        $hasSubmittedBy = in_array('submitted_by', $sylCols, true);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        try {
            $pdo->exec("CREATE TABLE syllabi_v4 (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                course_id       INTEGER NOT NULL UNIQUE,
                overview        TEXT NOT NULL DEFAULT '',
                objectives      TEXT NOT NULL DEFAULT '[]',
                grading_policy  TEXT NOT NULL DEFAULT '',
                file_path       TEXT DEFAULT NULL,
                file_name       TEXT DEFAULT NULL,
                file_size       INTEGER DEFAULT NULL,
                mime_type       TEXT DEFAULT NULL,
                status          TEXT NOT NULL DEFAULT 'draft'
                                CHECK (status IN ('draft', 'pending_chair', 'published', 'returned')),
                submitted_by    INTEGER DEFAULT NULL,
                submitted_at    TEXT DEFAULT NULL,
                reviewed_by     INTEGER DEFAULT NULL,
                reviewed_at     TEXT DEFAULT NULL,
                review_note     TEXT NOT NULL DEFAULT '',
                current_version INTEGER NOT NULL DEFAULT 1,
                updated_at      TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
                FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
            )");
            $subByExpr = $hasSubmittedBy ? 'submitted_by' : 'NULL';
            $pdo->exec("INSERT INTO syllabi_v4 (
                    id, course_id, overview, objectives, grading_policy,
                    file_path, file_name, file_size, mime_type,
                    status, submitted_by, submitted_at, reviewed_by, reviewed_at, review_note, current_version, updated_at
                )
                SELECT
                    id, course_id, overview, objectives, grading_policy,
                    file_path, file_name, file_size, mime_type,
                    CASE WHEN status = 'pending_approval' THEN 'pending_chair' ELSE status END,
                    $subByExpr, submitted_at, reviewed_by, reviewed_at, review_note, current_version, updated_at
                FROM syllabi");
            $pdo->exec("DROP TABLE syllabi");
            $pdo->exec("ALTER TABLE syllabi_v4 RENAME TO syllabi");
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    // Update any old pending_approval snapshots and backfill submitted_by from the course's assigned instructor
    $pdo->exec("UPDATE syllabus_versions SET status_snapshot = 'pending_chair' WHERE status_snapshot = 'pending_approval'");
    $pdo->exec(
        "UPDATE syllabi
         SET submitted_by = (SELECT c.instructor_id FROM courses c WHERE c.id = syllabi.course_id)
         WHERE submitted_by IS NULL AND status IN ('pending_chair', 'published', 'returned')"
    );

    // Backfill departments for existing demo users so Chairs have a department assigned
    $pdo->exec("UPDATE users SET department = 'IT' WHERE email = 'chair@sis.demo' AND trim(department) = ''");
    $pdo->exec("UPDATE users SET department = 'IT' WHERE email = 'marco.cruz@sis.demo' AND trim(department) = ''");
    $pdo->exec("UPDATE users SET department = 'CS' WHERE email = 'elena.lim@sis.demo' AND trim(department) = ''");
    $pdo->exec("UPDATE users SET department = 'IT' WHERE role = 'chair' AND trim(department) = ''");
}

function ensure_chair_demo_account(): void
{
    $hasDemoAdmin = (int)q_val("SELECT COUNT(*) FROM users WHERE email = 'admin@sis.demo'") > 0;
    if (!$hasDemoAdmin) {
        return;
    }
    $bsitId = (int)q_val("SELECT id FROM programs WHERE code = 'BSIT'");
    $hasItChair = (int)q_val("SELECT COUNT(*) FROM users WHERE role = 'chair'") > 0;
    if (!$hasItChair) {
        q(
            "INSERT OR IGNORE INTO users (name, email, password_hash, role, program_id, department) VALUES (?, ?, ?, 'chair', ?, 'IT')",
            ['Dr. Sofia Villanueva', 'chair@sis.demo', password_hash('Chair123', PASSWORD_DEFAULT), $bsitId > 0 ? $bsitId : null]
        );
    }
    $hasDean = (int)q_val("SELECT COUNT(*) FROM users WHERE role = 'dean'") > 0;
    if (!$hasDean) {
        q(
            "INSERT OR IGNORE INTO users (name, email, password_hash, role, program_id, department) VALUES (?, ?, ?, 'dean', NULL, '')",
            ['Dr. Ricardo Mendoza', 'dean@sis.demo', password_hash('Dean123', PASSWORD_DEFAULT)]
        );
    }
}

/**
 * v5 Upgrade: Adds 'dean' to users.role, adds 'pending_dean' and chair_approved_by/at to syllabi
 * without deleting or modifying any existing rows.
 */
function upgrade_v5_dean_role(): void
{
    $pdo = db();

    // 1. Rebuild users table if CHECK constraint does not yet include 'dean'
    $usersSql = (string)q_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'users'");
    if ($usersSql !== '' && !str_contains($usersSql, "'dean'")) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        try {
            $pdo->exec("CREATE TABLE users_v5 (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                name          TEXT NOT NULL,
                email         TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role          TEXT NOT NULL CHECK (role IN ('admin', 'dean', 'chair', 'faculty', 'student')),
                department    TEXT NOT NULL DEFAULT '',
                created_at    TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )");
            $pdo->exec("INSERT INTO users_v5 (id, name, email, password_hash, role, department, created_at)
                        SELECT id, name, email, password_hash, role, department, created_at FROM users");
            $pdo->exec("DROP TABLE users");
            $pdo->exec("ALTER TABLE users_v5 RENAME TO users");
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    // 2. Rebuild syllabi table if CHECK does not include 'pending_dean' or lacks chair_approved_by
    $sylSql  = (string)q_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'syllabi'");
    $sylCols = array_column(q_all("PRAGMA table_info(syllabi)"), 'name');
    if ($sylSql !== '' && (!str_contains($sylSql, 'pending_dean') || !in_array('chair_approved_by', $sylCols, true))) {
        $hasChairBy = in_array('chair_approved_by', $sylCols, true);
        $hasChairAt = in_array('chair_approved_at', $sylCols, true);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        try {
            $pdo->exec("CREATE TABLE syllabi_v5 (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                course_id         INTEGER NOT NULL UNIQUE,
                overview          TEXT NOT NULL DEFAULT '',
                objectives        TEXT NOT NULL DEFAULT '[]',
                grading_policy    TEXT NOT NULL DEFAULT '',
                file_path         TEXT DEFAULT NULL,
                file_name         TEXT DEFAULT NULL,
                file_size         INTEGER DEFAULT NULL,
                mime_type         TEXT DEFAULT NULL,
                status            TEXT NOT NULL DEFAULT 'draft'
                                  CHECK (status IN ('draft', 'pending_chair', 'pending_dean', 'published', 'returned')),
                submitted_by      INTEGER DEFAULT NULL,
                submitted_at      TEXT DEFAULT NULL,
                chair_approved_by INTEGER DEFAULT NULL,
                chair_approved_at TEXT DEFAULT NULL,
                reviewed_by       INTEGER DEFAULT NULL,
                reviewed_at       TEXT DEFAULT NULL,
                review_note       TEXT NOT NULL DEFAULT '',
                current_version   INTEGER NOT NULL DEFAULT 1,
                updated_at        TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
                FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (chair_approved_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
            )");
            $chairByExpr = $hasChairBy ? 'chair_approved_by' : 'NULL';
            $chairAtExpr = $hasChairAt ? 'chair_approved_at' : 'NULL';
            $pdo->exec("INSERT INTO syllabi_v5 (
                    id, course_id, overview, objectives, grading_policy,
                    file_path, file_name, file_size, mime_type,
                    status, submitted_by, submitted_at, chair_approved_by, chair_approved_at,
                    reviewed_by, reviewed_at, review_note, current_version, updated_at
                )
                SELECT
                    id, course_id, overview, objectives, grading_policy,
                    file_path, file_name, file_size, mime_type,
                    status, submitted_by, submitted_at, $chairByExpr, $chairAtExpr,
                    reviewed_by, reviewed_at, review_note, current_version, updated_at
                FROM syllabi");
            $pdo->exec("DROP TABLE syllabi");
            $pdo->exec("ALTER TABLE syllabi_v5 RENAME TO syllabi");
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }
}

/**
 * v6 Upgrade: Adds official `programs` and `sections` tables, seeds BSCS/BSIT + blocks 1A–4C,
 * adds `courses.program_id` and `courses.section_id`, and maps existing courses WITHOUT deleting any row.
 */
function upgrade_v6_programs_and_sections(): void
{
    $pdo = db();

    $pdo->exec("CREATE TABLE IF NOT EXISTS programs (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        code       TEXT NOT NULL UNIQUE,
        name       TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS sections (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        program_id INTEGER NOT NULL,
        code       TEXT NOT NULL,
        year_level INTEGER NOT NULL CHECK (year_level BETWEEN 1 AND 4),
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        FOREIGN KEY (program_id) REFERENCES programs(id) ON DELETE CASCADE,
        UNIQUE (program_id, code)
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sections_program ON sections(program_id, year_level, code)");

    // Seed official programs (BSCS, BSIT) and compact starter blocks if not already present
    $defaultPrograms = [
        ['BSCS', 'Bachelor of Science in Computer Science',    ['2A', '2B', '3A']],
        ['BSIT', 'Bachelor of Science in Information Technology', ['2A', '2B', '3A', '3B']],
    ];
    foreach ($defaultPrograms as [$pCode, $pName, $blocks]) {
        q("INSERT OR IGNORE INTO programs (code, name) VALUES (?, ?)", [$pCode, $pName]);
        $pid = (int)q_val("SELECT id FROM programs WHERE code = ?", [$pCode]);
        if ($pid > 0) {
            foreach ($blocks as $blk) {
                q(
                    "INSERT OR IGNORE INTO sections (program_id, code, year_level) VALUES (?, ?, ?)",
                    [$pid, $blk, (int)$blk[0]]
                );
            }
        }
    }

    // Add program_id & section_id to courses table if missing
    $courseCols = array_column(q_all("PRAGMA table_info(courses)"), 'name');
    if (!in_array('program_id', $courseCols, true)) {
        $pdo->exec("ALTER TABLE courses ADD COLUMN program_id INTEGER DEFAULT NULL");
    }
    if (!in_array('section_id', $courseCols, true)) {
        $pdo->exec("ALTER TABLE courses ADD COLUMN section_id INTEGER DEFAULT NULL");
    }

    // Safely map existing course rows to official programs & sections without deleting unmatched rows
    $allCourses = q_all("SELECT id, program, section, section_code, program_id, section_id FROM courses");
    foreach ($allCourses as $c) {
        $progCode = strtoupper(trim((string)$c['program']));
        $secCode  = strtoupper(trim((string)$c['section']));
        if ($progCode === '' && str_contains((string)$c['section_code'], '-')) {
            [$pPart, $sPart] = explode('-', (string)$c['section_code'], 2);
            $progCode = strtoupper(trim($pPart));
            $secCode  = strtoupper(trim($sPart));
        }

        $pid = $progCode !== '' ? (int)q_val("SELECT id FROM programs WHERE upper(code) = ?", [$progCode]) : 0;
        $sid = ($pid > 0 && $secCode !== '') ? (int)q_val("SELECT id FROM sections WHERE program_id = ? AND upper(code) = ?", [$pid, $secCode]) : 0;

        if ($pid > 0 && $sid > 0) {
            q(
                "UPDATE courses SET program_id = ?, section_id = ?, program = ?, section = ?, section_code = ? WHERE id = ?",
                [$pid, $sid, $progCode, $secCode, $progCode . '-' . $secCode, (int)$c['id']]
            );
        } elseif ($pid > 0) {
            q("UPDATE courses SET program_id = ? WHERE id = ?", [$pid, (int)$c['id']]);
            log_error_line("Migration v6 notice: Course #{$c['id']} has unmapped section '{$c['section']}' for program '$progCode' (kept intact for Admin review).");
        } else {
            log_error_line("Migration v6 notice: Course #{$c['id']} has unmapped program '{$c['program']}' / section '{$c['section']}' (kept intact for Admin review).");
        }
    }
}

/**
 * v7 Upgrade: Adds program_id to users (linked to programs table) and safely backfills
 * existing students, faculty, and chairs from their department, courses, or enrollments.
 * Admin and Dean accounts keep program_id = NULL.
 */
function upgrade_v7_user_programs(): void
{
    $pdo      = db();
    $userCols = array_column(q_all("PRAGMA table_info(users)"), 'name');
    if (!in_array('program_id', $userCols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN program_id INTEGER DEFAULT NULL");
    }
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_users_program ON users(program_id, role)");

    $bscsId = (int)q_val("SELECT id FROM programs WHERE upper(code) = 'BSCS'");
    $bsitId = (int)q_val("SELECT id FROM programs WHERE upper(code) = 'BSIT'");

    // Admin and Dean are college/system-wide and have no program
    $pdo->exec("UPDATE users SET program_id = NULL WHERE role IN ('admin', 'dean')");

    // Backfill Chair and Faculty from existing department column first
    if ($bscsId > 0) {
        q("UPDATE users SET program_id = ? WHERE role IN ('chair', 'faculty') AND program_id IS NULL AND upper(department) = 'CS'", [$bscsId]);
    }
    if ($bsitId > 0) {
        q("UPDATE users SET program_id = ? WHERE role IN ('chair', 'faculty') AND program_id IS NULL AND upper(department) = 'IT'", [$bsitId]);
    }

    // Backfill remaining Faculty from the program of their assigned courses
    $unmappedFaculty = q_all("SELECT id FROM users WHERE role = 'faculty' AND program_id IS NULL");
    foreach ($unmappedFaculty as $uf) {
        $courseProg = (int)q_val("SELECT program_id FROM courses WHERE instructor_id = ? AND program_id IS NOT NULL ORDER BY id ASC LIMIT 1", [(int)$uf['id']]);
        if ($courseProg > 0) {
            q("UPDATE users SET program_id = ? WHERE id = ?", [$courseProg, (int)$uf['id']]);
        }
    }

    // Backfill Students from their existing enrolled courses
    $unmappedStudents = q_all("SELECT id FROM users WHERE role = 'student' AND program_id IS NULL");
    foreach ($unmappedStudents as $us) {
        $enProg = (int)q_val(
            "SELECT c.program_id
             FROM enrollments e
             JOIN courses c ON c.id = e.course_id
             WHERE e.student_id = ? AND c.program_id IS NOT NULL
             ORDER BY e.id ASC LIMIT 1",
            [(int)$us['id']]
        );
        if ($enProg > 0) {
            q("UPDATE users SET program_id = ? WHERE id = ?", [$enProg, (int)$us['id']]);
        }
    }
}

/**
 * v8 Upgrade: Adds nullable sis_id reference columns for cross-module SIS linkage
 * plus subject_prerequisites, curricula, curriculum_subjects, and course_meetings tables.
 */
function upgrade_v8_sis_cross_module_links(): void
{
    $pdo = db();

    foreach (['programs', 'terms', 'subjects', 'users', 'courses'] as $tbl) {
        $cols = array_column(q_all("PRAGMA table_info($tbl)"), 'name');
        if (!in_array('sis_id', $cols, true)) {
            $pdo->exec("ALTER TABLE $tbl ADD COLUMN sis_id INTEGER DEFAULT NULL");
        }
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS subject_prerequisites (
        subject_id        INTEGER NOT NULL,
        prereq_subject_id INTEGER NOT NULL,
        PRIMARY KEY (subject_id, prereq_subject_id),
        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
        FOREIGN KEY (prereq_subject_id) REFERENCES subjects(id) ON DELETE CASCADE
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS curricula (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        program_id     INTEGER NOT NULL,
        name           TEXT NOT NULL,
        effective_year INTEGER NOT NULL,
        sis_id         INTEGER DEFAULT NULL,
        created_at     TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        FOREIGN KEY (program_id) REFERENCES programs(id) ON DELETE CASCADE,
        UNIQUE (program_id, name)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS curriculum_subjects (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        curriculum_id INTEGER NOT NULL,
        subject_id    INTEGER NOT NULL,
        year_level    INTEGER NOT NULL CHECK (year_level BETWEEN 1 AND 4),
        semester      TEXT NOT NULL,
        FOREIGN KEY (curriculum_id) REFERENCES curricula(id) ON DELETE CASCADE,
        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
        UNIQUE (curriculum_id, subject_id)
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS course_meetings (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        course_id      INTEGER NOT NULL,
        day            INTEGER NOT NULL CHECK (day BETWEEN 1 AND 7),
        start_time     TEXT NOT NULL,
        end_time       TEXT NOT NULL,
        room           TEXT NOT NULL DEFAULT '',
        sis_section_id INTEGER DEFAULT NULL,
        FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
        UNIQUE (course_id, day, start_time, end_time)
    )");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_subject_prereqs_sub ON subject_prerequisites(subject_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_curricula_program ON curricula(program_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cur_subjects_sub ON curriculum_subjects(subject_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_course_meetings_course ON course_meetings(course_id, day, start_time)");
}

/**
 * v9 Upgrade: Adds seat capacity and room columns to courses without modifying existing rows.
 */
function upgrade_v9_course_seats_and_room(): void
{
    $pdo  = db();
    $cols = array_column(q_all("PRAGMA table_info(courses)"), 'name');
    if (!in_array('room', $cols, true)) {
        $pdo->exec("ALTER TABLE courses ADD COLUMN room TEXT NOT NULL DEFAULT ''");
    }
    if (!in_array('capacity', $cols, true)) {
        $pdo->exec("ALTER TABLE courses ADD COLUMN capacity INTEGER NOT NULL DEFAULT 40");
    }
    // Backfill courses.room from linked course_meetings if empty
    $pdo->exec(
        "UPDATE courses
         SET room = (SELECT cm.room FROM course_meetings cm WHERE cm.course_id = courses.id AND cm.room <> '' ORDER BY cm.id ASC LIMIT 1)
         WHERE trim(room) = ''
           AND EXISTS (SELECT 1 FROM course_meetings cm WHERE cm.course_id = courses.id AND cm.room <> '')"
    );
}

/**
 * v10 Upgrade: Adds non-destructive SQLite validation triggers so seat capacity (5–100),
 * room length (<=25), subject units (1–6), and unit weeks (1–20) are enforced at DB level too.
 */
function upgrade_v10_validation_triggers(): void
{
    $pdo = db();

    // Clamp any legacy out-of-range capacity before enabling strict triggers
    $pdo->exec("UPDATE courses SET capacity = 40 WHERE capacity < 5 OR capacity > 100");

    $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_courses_validate_ins BEFORE INSERT ON courses BEGIN
        SELECT CASE WHEN NEW.capacity < 5 OR NEW.capacity > 100
            THEN RAISE(ABORT, 'Seat capacity must be between 5 and 100.') END;
        SELECT CASE WHEN length(NEW.room) > 25
            THEN RAISE(ABORT, 'Room label must be 25 characters or fewer.') END;
    END");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_courses_validate_upd BEFORE UPDATE ON courses BEGIN
        SELECT CASE WHEN NEW.capacity < 5 OR NEW.capacity > 100
            THEN RAISE(ABORT, 'Seat capacity must be between 5 and 100.') END;
        SELECT CASE WHEN length(NEW.room) > 25
            THEN RAISE(ABORT, 'Room label must be 25 characters or fewer.') END;
    END");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_subjects_units_ins BEFORE INSERT ON subjects BEGIN
        SELECT CASE WHEN NEW.units < 1 OR NEW.units > 6
            THEN RAISE(ABORT, 'Subject units must be between 1 and 6.') END;
    END");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_subjects_units_upd BEFORE UPDATE ON subjects BEGIN
        SELECT CASE WHEN NEW.units < 1 OR NEW.units > 6
            THEN RAISE(ABORT, 'Subject units must be between 1 and 6.') END;
    END");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_units_week_ins BEFORE INSERT ON units BEGIN
        SELECT CASE WHEN NEW.week_number < 1 OR NEW.week_number > 20
            THEN RAISE(ABORT, 'Week number must be between 1 and 20.') END;
    END");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_units_week_upd BEFORE UPDATE ON units BEGIN
        SELECT CASE WHEN NEW.week_number < 1 OR NEW.week_number > 20
            THEN RAISE(ABORT, 'Week number must be between 1 and 20.') END;
    END");
}
