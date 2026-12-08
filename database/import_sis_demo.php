<?php
// What this file does: Safely imports non-conflicting Module 4 records from Jomer's sis-demo-data-main CSV export in a single transaction.
// Who can use it: CLI only (`php database/import_sis_demo.php --source=<folder>`).
// What it uses: shared/bootstrap.php, validate_subject_code(), validate_section(), subject_year_level(), and SQLite transactions.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../shared/bootstrap.php';

// Parse --source=<path> argument (defaults to extracted folder in scratch or ./sis-demo-data-main)
$sourceDir = '';
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--source=')) {
        $sourceDir = substr($arg, 9);
    }
}
if ($sourceDir === '') {
    $sourceDir = __DIR__ . '/sis-demo-data-main';
}
$sourceDir = rtrim($sourceDir, "/\\");

if (!is_dir($sourceDir) || !is_file($sourceDir . '/programs.csv')) {
    fwrite(STDERR, "Source folder not found or missing CSV files: $sourceDir\n");
    fwrite(STDERR, "Usage: php database/import_sis_demo.php --source=PATH_TO_SIS_DEMO_DATA_MAIN\n");
    exit(1);
}

/** Reads a UTF-8 CSV file into an array of associative rows. */
function load_sis_csv(string $path): array
{
    $rows = [];
    if (!is_file($path)) {
        return $rows;
    }
    $fh = fopen($path, 'r');
    if (!$fh) {
        return $rows;
    }
    $headers = fgetcsv($fh);
    if (!$headers) {
        fclose($fh);
        return $rows;
    }
    while (($data = fgetcsv($fh)) !== false) {
        if (count($data) === count($headers)) {
            $rows[] = array_combine($headers, $data);
        }
    }
    fclose($fh);
    return $rows;
}

$zProgs   = load_sis_csv($sourceDir . '/programs.csv');
$zTerms   = load_sis_csv($sourceDir . '/terms.csv');
$zCourses = load_sis_csv($sourceDir . '/courses.csv');
$zPrereqs = load_sis_csv($sourceDir . '/course_prerequisites.csv');
$zCurric  = load_sis_csv($sourceDir . '/curricula.csv');
$zCurCrs  = load_sis_csv($sourceDir . '/curriculum_courses.csv');
$zSecs    = load_sis_csv($sourceDir . '/sections.csv');
$zMeets   = load_sis_csv($sourceDir . '/section_meetings.csv');
$zUsers   = load_sis_csv($sourceDir . '/users.csv');
$zStus    = load_sis_csv($sourceDir . '/students.csv');
$zEnrs    = load_sis_csv($sourceDir . '/enrollments.csv');

$stats = [
    'test_offerings_removed' => 0,
    'programs_inserted'      => 0,
    'terms_inserted'         => 0,
    'subjects_inserted'      => 0,
    'subjects_kept'          => 0,
    'subjects_skipped'       => 0,
    'sections_inserted'      => 0,
    'prereqs_inserted'       => 0,
    'curricula_inserted'     => 0,
    'cur_subjects_inserted'  => 0,
    'users_inserted'         => 0,
    'courses_inserted'       => 0,
    'meetings_inserted'      => 0,
    'enrollments_inserted'   => 0,
];

$pdo = db();
$pdo->beginTransaction();

try {
    // 0. Clean up empty test offerings (#4..#7) left from earlier manual testing, keeping core #1-#3 intact
    $extraEmptyCourses = q_all(
        "SELECT c.id
         FROM courses c
         WHERE c.id > 3
           AND c.sis_id IS NULL
           AND (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.id) = 0
           AND (SELECT COUNT(*) FROM resources r WHERE r.course_id = c.id) = 0"
    );
    if ($extraEmptyCourses) {
        $removeIds = array_map(fn($r) => (int)$r['id'], $extraEmptyCourses);
        delete_course_files($removeIds);
        foreach ($removeIds as $cid) {
            q("DELETE FROM courses WHERE id = ?", [$cid]);
            $stats['test_offerings_removed']++;
        }
    }

    // 1. PROGRAMS (map by code; preserve existing BSCS & BSIT IDs; insert BSIS & BSEMC)
    $progBySisId = []; // zip_program_id -> ['id' => mod4_id, 'code' => code]
    $progByCode  = [];
    foreach ($zProgs as $zp) {
        $code  = strtoupper(trim($zp['code']));
        $name  = trim($zp['name']);
        $sisId = (int)$zp['id'];

        $existing = q_one("SELECT id, code FROM programs WHERE upper(code) = ?", [$code]);
        if ($existing) {
            q("UPDATE programs SET sis_id = ? WHERE id = ?", [$sisId, (int)$existing['id']]);
            $mod4Id = (int)$existing['id'];
        } else {
            q("INSERT INTO programs (code, name, sis_id) VALUES (?, ?, ?)", [$code, $name, $sisId]);
            $mod4Id = (int)$pdo->lastInsertId();
            $stats['programs_inserted']++;
        }
        $progBySisId[$sisId] = ['id' => $mod4Id, 'code' => $code];
        $progByCode[$code]   = $mod4Id;
    }

    // 2. TERMS (map by Mod4 name format "1st Semester 2026-2027"; keep existing current term untouched)
    $termBySisId = []; // zip_term_id -> mod4_term_id
    foreach ($zTerms as $zt) {
        $sisId    = (int)$zt['id'];
        $mod4Name = trim($zt['semester']) . ' Semester ' . trim($zt['school_year']);
        $existing = q_one("SELECT id FROM terms WHERE name = ?", [$mod4Name]);
        if ($existing) {
            q("UPDATE terms SET sis_id = ? WHERE id = ?", [$sisId, (int)$existing['id']]);
            $mod4Id = (int)$existing['id'];
        } else {
            q(
                "INSERT INTO terms (name, start_date, end_date, is_current, sis_id) VALUES (?, ?, ?, 0, ?)",
                [$mod4Name, trim($zt['start_date']), trim($zt['end_date']), $sisId]
            );
            $mod4Id = (int)$pdo->lastInsertId();
            $stats['terms_inserted']++;
        }
        $termBySisId[$sisId] = $mod4Id;
    }

    // 3. SUBJECTS (from zip courses.csv — protect existing CS201/IT201/IT301 titles; enforce Mod4 code validator)
    $subjBySisId = []; // zip_course_id -> ['id' => mod4_subject_id, 'code' => code, 'sis_program_id' => ?int]
    foreach ($zCourses as $zc) {
        $sisId     = (int)$zc['id'];
        $codeCheck = validate_subject_code($zc['code']);
        $code      = strtoupper(trim($zc['code']));
        $sisProgId = $zc['program_id'] !== '' ? (int)$zc['program_id'] : null;

        $existing = q_one("SELECT id, code FROM subjects WHERE upper(code) = ?", [$code]);
        if ($existing) {
            // Protected overlap: keep Mod4 title/department/description untouched, only link sis_id
            q("UPDATE subjects SET sis_id = ? WHERE id = ?", [$sisId, (int)$existing['id']]);
            $subjBySisId[$sisId] = ['id' => (int)$existing['id'], 'code' => $code, 'sis_program_id' => $sisProgId];
            $stats['subjects_kept']++;
            continue;
        }

        if (!$codeCheck['ok']) {
            $stats['subjects_skipped']++;
            continue;
        }

        $dept = 'GEN';
        if ($sisProgId !== null && isset($progBySisId[$sisProgId])) {
            $dept = program_to_department($progBySisId[$sisProgId]['code']);
        }
        $units = max(1.0, min(6.0, (float)$zc['units']));
        q(
            "INSERT INTO subjects (code, title, department, units, description, sis_id) VALUES (?, ?, ?, ?, ?, ?)",
            [$codeCheck['value'], trim($zc['title']), $dept, $units, trim($zc['description']), $sisId]
        );
        $mod4Id = (int)$pdo->lastInsertId();
        $subjBySisId[$sisId] = ['id' => $mod4Id, 'code' => $codeCheck['value'], 'sis_program_id' => $sisProgId];
        $stats['subjects_inserted']++;
    }

    // 4. SUBJECT PREREQUISITES (only pairs where both subjects exist in Mod4)
    foreach ($zPrereqs as $zp) {
        $s1 = $subjBySisId[(int)$zp['course_id']] ?? null;
        $s2 = $subjBySisId[(int)$zp['prereq_course_id']] ?? null;
        if (!$s1 || !$s2) {
            continue;
        }
        $stmt = q(
            "INSERT OR IGNORE INTO subject_prerequisites (subject_id, prereq_subject_id) VALUES (?, ?)",
            [$s1['id'], $s2['id']]
        );
        if ($stmt->rowCount() > 0) {
            $stats['prereqs_inserted']++;
        }
    }

    // 5. CURRICULA & CURRICULUM SUBJECTS
    $curBySisId = [];
    foreach ($zCurric as $zcu) {
        $sisId  = (int)$zcu['id'];
        $prog   = $progBySisId[(int)$zcu['program_id']] ?? null;
        if (!$prog) {
            continue;
        }
        $existing = q_one("SELECT id FROM curricula WHERE program_id = ? AND name = ?", [$prog['id'], trim($zcu['name'])]);
        if ($existing) {
            q("UPDATE curricula SET sis_id = ? WHERE id = ?", [$sisId, (int)$existing['id']]);
            $curBySisId[$sisId] = (int)$existing['id'];
        } else {
            q(
                "INSERT INTO curricula (program_id, name, effective_year, sis_id) VALUES (?, ?, ?, ?)",
                [$prog['id'], trim($zcu['name']), (int)$zcu['effective_year'], $sisId]
            );
            $curBySisId[$sisId] = (int)$pdo->lastInsertId();
            $stats['curricula_inserted']++;
        }
    }
    foreach ($zCurCrs as $zcc) {
        $curId = $curBySisId[(int)$zcc['curriculum_id']] ?? 0;
        $subj  = $subjBySisId[(int)$zcc['course_id']] ?? null;
        $yr    = (int)$zcc['year_level'];
        if ($curId <= 0 || !$subj || $yr < 1 || $yr > 4) {
            continue;
        }
        $stmt = q(
            "INSERT OR IGNORE INTO curriculum_subjects (curriculum_id, subject_id, year_level, semester) VALUES (?, ?, ?, ?)",
            [$curId, $subj['id'], $yr, trim($zcc['semester'])]
        );
        if ($stmt->rowCount() > 0) {
            $stats['cur_subjects_inserted']++;
        }
    }

    // 6. OFFICIAL BLOCKS/SECTIONS (derived cleanly from valid Program-Block codes in sections.csv)
    $secLookup = []; // "BSIT-2A" -> ['id' => mod4_section_id, 'program_id' => pid, 'code' => '2A']
    foreach (q_all("SELECT s.id, s.program_id, p.code AS pcode, s.code FROM sections s JOIN programs p ON p.id = s.program_id") as $r) {
        $secLookup[strtoupper($r['pcode'] . '-' . $r['code'])] = [
            'id'         => (int)$r['id'],
            'program_id' => (int)$r['program_id'],
            'code'       => strtoupper($r['code']),
        ];
    }
    foreach ($zSecs as $zs) {
        $parts = explode('-', strtoupper(trim($zs['code'])), 2);
        if (count($parts) !== 2) {
            continue;
        }
        [$pCode, $blk] = $parts;
        if (!isset($progByCode[$pCode])) {
            continue;
        }
        $secChk = validate_section($blk);
        if (!$secChk['ok']) {
            continue;
        }
        $fullKey = $pCode . '-' . $secChk['value'];
        if (isset($secLookup[$fullKey])) {
            continue;
        }
        q(
            "INSERT OR IGNORE INTO sections (program_id, code, year_level) VALUES (?, ?, ?)",
            [$progByCode[$pCode], $secChk['value'], $secChk['year_level']]
        );
        $sid = (int)q_val("SELECT id FROM sections WHERE program_id = ? AND code = ?", [$progByCode[$pCode], $secChk['value']]);
        if ($sid > 0) {
            $secLookup[$fullKey] = [
                'id'         => $sid,
                'program_id' => $progByCode[$pCode],
                'code'       => $secChk['value'],
            ];
            $stats['sections_inserted']++;
        }
    }

    // 7. USERS (clean .demo accounts only; protect Maria/Paolo existing Mod4 programs; add BSIS Faculty & Chair)
    $zStuByUid = [];
    foreach ($zStus as $zst) {
        if ($zst['user_id'] !== '') {
            $zStuByUid[(int)$zst['user_id']] = $zst;
        }
    }
    $userByEmail = [];
    foreach (q_all("SELECT id, email, role, program_id FROM users") as $u) {
        $userByEmail[strtolower($u['email'])] = $u;
    }

    foreach ($zUsers as $zu) {
        $email = strtolower(trim($zu['email']));
        $zRole = trim($zu['role']);
        $sisId = (int)$zu['id'];

        if (!str_ends_with($email, '.demo') || $zRole === 'cashier') {
            continue;
        }

        if (isset($userByEmail[$email])) {
            // Protected overlap (e.g., maria.santos & paolo.garcia): ONLY store sis_id, never change role/program
            q("UPDATE users SET sis_id = ? WHERE id = ?", [$sisId, (int)$userByEmail[$email]['id']]);
            continue;
        }

        $mod4Role = match ($zRole) {
            'super_admin', 'admin' => 'admin',
            'chair'                => 'chair',
            'instructor'           => 'faculty',
            'student'              => 'student',
            default                => null,
        };
        if ($mod4Role === null) {
            continue;
        }

        $progId = null;
        $dept   = '';
        if ($mod4Role === 'student' && isset($zStuByUid[$sisId])) {
            $zPid = (int)$zStuByUid[$sisId]['program_id'];
            if (isset($progBySisId[$zPid])) {
                $progId = $progBySisId[$zPid]['id'];
                $dept   = program_to_department($progBySisId[$zPid]['code']);
            }
        } elseif ($mod4Role === 'chair') {
            $zPid = (int)$zu['program_id'];
            if (isset($progBySisId[$zPid])) {
                $progId = $progBySisId[$zPid]['id'];
                $dept   = program_to_department($progBySisId[$zPid]['code']);
            }
        } elseif ($mod4Role === 'faculty') {
            // prof.cruz@sis.demo has program_id=NULL in zip -> assign BSIT to match his IT sections cleanly
            $zPid = $zu['program_id'] !== '' ? (int)$zu['program_id'] : 1;
            if (isset($progBySisId[$zPid])) {
                $progId = $progBySisId[$zPid]['id'];
                $dept   = program_to_department($progBySisId[$zPid]['code']);
            }
        }

        q(
            "INSERT INTO users (name, email, password_hash, role, program_id, department, sis_id) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [trim($zu['name']), $email, trim($zu['password_hash']), $mod4Role, $progId, $dept, $sisId]
        );
        $newUid = (int)$pdo->lastInsertId();
        $userByEmail[$email] = ['id' => $newUid, 'email' => $email, 'role' => $mod4Role, 'program_id' => $progId];
        $stats['users_inserted']++;
    }

    // Add 1 BSIS Faculty + 1 BSIS Chair so BSIS offerings & two-step approvals follow all Mod4 rules
    $extraBsisStaff = [
        ['Prof. Carlo Soriano',  'faculty.bsis@sis.demo', 'Faculty123', 'faculty', $progByCode['BSIS'], 'IS'],
        ['Dr. Patricia Domingo', 'chair.bsis@sis.demo',   'Chair123',   'chair',   $progByCode['BSIS'], 'IS'],
    ];
    foreach ($extraBsisStaff as [$sName, $sEmail, $sPass, $sRole, $sPid, $sDept]) {
        if (!isset($userByEmail[$sEmail])) {
            q(
                "INSERT INTO users (name, email, password_hash, role, program_id, department) VALUES (?, ?, ?, ?, ?, ?)",
                [$sName, $sEmail, password_hash($sPass, PASSWORD_DEFAULT), $sRole, $sPid, $sDept]
            );
            $newUid = (int)$pdo->lastInsertId();
            $userByEmail[$sEmail] = ['id' => $newUid, 'email' => $sEmail, 'role' => $sRole, 'program_id' => $sPid];
            $stats['users_inserted']++;
        }
    }

    // 8. COURSES: Keep the demo compact (3 core offerings) — link existing #1 CS201 (sis=49) & #2 IT301 (sis=58)
    //    so their room, seat capacity, and weekly schedule slots stay synced without adding bulk draft offerings.
    $targetZipSectionIds = [49, 58];
    $targetSet           = array_flip($targetZipSectionIds);

    $facultyForSection = function (array $zs, string $pCode) use ($userByEmail): int {
        if ($pCode === 'BSCS') {
            return (int)$userByEmail['elena.lim@sis.demo']['id'];
        }
        if ($pCode === 'BSIS') {
            return (int)$userByEmail['faculty.bsis@sis.demo']['id'];
        }
        // BSIT: sections taught by zip user #14 (Prof. Cruz) -> prof.cruz@sis.demo; others -> marco.cruz@sis.demo
        if ((int)$zs['instructor_user_id'] === 14 && isset($userByEmail['prof.cruz@sis.demo'])) {
            return (int)$userByEmail['prof.cruz@sis.demo']['id'];
        }
        return (int)$userByEmail['marco.cruz@sis.demo']['id'];
    };

    $courseBySisSecId = []; // zip_section_id -> ['id' => mod4_course_id, 'room' => room, 'program_id' => pid]
    foreach ($zSecs as $zs) {
        $zSecId = (int)$zs['id'];
        if (!isset($targetSet[$zSecId])) {
            continue;
        }
        $subj   = $subjBySisId[(int)$zs['course_id']] ?? null;
        $termId = $termBySisId[(int)$zs['term_id']] ?? 0;
        $secKey = strtoupper(trim($zs['code']));
        $secRow = $secLookup[$secKey] ?? null;

        if (!$subj || $termId <= 0 || !$secRow) {
            continue;
        }
        [$pCode, $blk] = explode('-', $secKey, 2);

        // Enforce Mod4 year-level consistency
        $subjYr = subject_year_level($subj['code']);
        if ($subjYr > 0 && $subjYr !== (int)$blk[0]) {
            continue;
        }

        $room     = trim($zs['room']);
        $capacity = max(1, min(200, (int)($zs['capacity'] ?: 40)));

        $existing = q_one(
            "SELECT id, program_id FROM courses WHERE subject_id = ? AND term_id = ? AND section_code = ?",
            [$subj['id'], $termId, $secKey]
        );
        if ($existing) {
            q(
                "UPDATE courses SET sis_id = ?, room = CASE WHEN trim(room) = '' THEN ? ELSE room END, capacity = ? WHERE id = ?",
                [$zSecId, $room, $capacity, (int)$existing['id']]
            );
            $courseBySisSecId[$zSecId] = [
                'id'         => (int)$existing['id'],
                'room'       => $room,
                'program_id' => (int)$existing['program_id'],
            ];
            continue;
        }

        $instId = $facultyForSection($zs, $pCode);
        q(
            "INSERT INTO courses (subject_id, term_id, instructor_id, program_id, section_id, program, section, section_code, room, capacity, sis_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$subj['id'], $termId, $instId, $secRow['program_id'], $secRow['id'], $pCode, $blk, $secKey, $room, $capacity, $zSecId]
        );
        $newCid = (int)$pdo->lastInsertId();
        q("INSERT OR IGNORE INTO syllabi (course_id, status) VALUES (?, 'draft')", [$newCid]);

        $courseBySisSecId[$zSecId] = [
            'id'         => $newCid,
            'room'       => trim($zs['room']),
            'program_id' => $secRow['program_id'],
        ];
        $stats['courses_inserted']++;
    }

    // 9. COURSE MEETINGS (schedules from section_meetings.csv for all mapped & inserted courses)
    foreach ($zMeets as $zm) {
        $zSecId = (int)$zm['section_id'];
        if (!isset($courseBySisSecId[$zSecId])) {
            continue;
        }
        $cInfo = $courseBySisSecId[$zSecId];
        $stmt  = q(
            "INSERT OR IGNORE INTO course_meetings (course_id, day, start_time, end_time, room, sis_section_id)
             VALUES (?, ?, ?, ?, ?, ?)",
            [$cInfo['id'], (int)$zm['day'], trim($zm['start_time']), trim($zm['end_time']), $cInfo['room'], $zSecId]
        );
        if ($stmt->rowCount() > 0) {
            $stats['meetings_inserted']++;
        }
    }

    // 10. ENROLLMENTS (strictly same-program .demo students with login accounts; protects Maria & Paolo)
    $zStuById = [];
    foreach ($zStus as $zst) {
        $zStuById[(int)$zst['id']] = $zst;
    }
    $zUsrById = [];
    foreach ($zUsers as $zu) {
        $zUsrById[(int)$zu['id']] = $zu;
    }

    foreach ($zEnrs as $ze) {
        $zSecId = (int)$ze['section_id'];
        if (!isset($courseBySisSecId[$zSecId])) {
            continue;
        }
        $zStu = $zStuById[(int)$ze['student_id']] ?? null;
        if (!$zStu || $zStu['user_id'] === '') {
            continue;
        }
        $zUsr = $zUsrById[(int)$zStu['user_id']] ?? null;
        if (!$zUsr) {
            continue;
        }
        $email = strtolower(trim($zUsr['email']));
        $mUser = $userByEmail[$email] ?? null;
        if (!$mUser || $mUser['role'] !== 'student') {
            continue;
        }
        // Strict Mod4 same-program rule (automatically blocks Maria->BSIT and Paolo->BSCS!)
        $cInfo = $courseBySisSecId[$zSecId];
        if ((int)($mUser['program_id'] ?? 0) !== (int)$cInfo['program_id']) {
            continue;
        }

        $stmt = q(
            "INSERT OR IGNORE INTO enrollments (course_id, student_id) VALUES (?, ?)",
            [$cInfo['id'], (int)$mUser['id']]
        );
        if ($stmt->rowCount() > 0) {
            $stats['enrollments_inserted']++;
        }
    }

    // Audit summary entry
    q(
        "INSERT INTO audit_log (user_id, user_name, action, entity, entity_id, details, ip)
         VALUES (NULL, 'System', 'import_sis_demo', 'system', NULL, ?, '127.0.0.1')",
        [json_encode($stats, JSON_UNESCAPED_UNICODE)]
    );

    $pdo->commit();
} catch (Throwable $ex) {
    $pdo->rollBack();
    fwrite(STDERR, "Import failed and rolled back cleanly: " . $ex->getMessage() . "\n");
    exit(1);
}

// Verify SQLite foreign key integrity after commit
$fkErrors = q_all("PRAGMA foreign_key_check");
if ($fkErrors) {
    fwrite(STDERR, "Foreign key violations detected:\n" . print_r($fkErrors, true));
    exit(1);
}

echo "SIS demo import committed cleanly with 0 foreign key violations!\n";
foreach ($stats as $k => $v) {
    echo "  $k: $v\n";
}
