<?php
// What this file does: Creates, edits, and deletes course offerings and manages the official Programs and Blocks/Sections tables.
// Who can use it: Admin only.
// What it uses: shared/bootstrap.php, validate_program(), validate_section_for_program(), subject_year_level(), courses, programs, and sections tables.
require __DIR__ . '/../shared/bootstrap.php';

$admin   = require_role('admin');
$error   = null;
$editId  = parse_positive_id($_GET['edit'] ?? 0);
$editing = $editId > 0 ? q_one("SELECT * FROM courses WHERE id = ?", [$editId]) : null;

if (is_post()) {
    verify_csrf();
    $action = input('action');

    if ($action === 'save') {
        $id           = parse_positive_id($_POST['id'] ?? 0);
        $subjectId    = parse_positive_id($_POST['subject_id'] ?? 0);
        $termId       = parse_positive_id($_POST['term_id'] ?? 0);
        $instructorId = parse_positive_id($_POST['instructor_id'] ?? 0);

        $subjectRow    = $subjectId > 0 ? q_one("SELECT id, code, title, department FROM subjects WHERE id = ?", [$subjectId]) : null;
        $termRow       = $termId > 0 ? q_one("SELECT id, name FROM terms WHERE id = ?", [$termId]) : null;
        $instructorRow = $instructorId > 0 ? q_one(
            "SELECT u.id, u.name, u.role, u.program_id, p.code AS program_code
             FROM users u
             LEFT JOIN programs p ON p.id = u.program_id
             WHERE u.id = ? AND u.role = 'faculty'",
            [$instructorId]
        ) : null;

        $progCheck = validate_program(input('program'));
        $secCheck  = $progCheck['ok']
            ? validate_section_for_program($progCheck['id'], input('section'))
            : ['ok' => false, 'id' => 0, 'code' => '', 'year_level' => 0, 'error' => $progCheck['error']];
        $roomCheck = validate_room_label(input('room'), false);
        $capCheck  = validate_int_range($_POST['capacity'] ?? '40', 5, 100, 'Seat capacity');

        if (!$subjectRow || !$termRow || !$instructorRow) {
            $error = 'Please choose a valid subject, term, and faculty instructor.';
        } elseif (!$progCheck['ok']) {
            $error = $progCheck['error'];
        } elseif (!$secCheck['ok']) {
            $error = $secCheck['error'];
        } elseif (!$roomCheck['ok']) {
            $error = $roomCheck['error'];
        } elseif (!$capCheck['ok']) {
            $error = $capCheck['error'];
        } elseif ((int)($instructorRow['program_id'] ?? 0) !== (int)$progCheck['id']) {
            $facProgLabel = !empty($instructorRow['program_code']) ? $instructorRow['program_code'] : 'no program';
            audit('instructor_program_mismatch', 'course', $id ?: null, [
                'instructor_id'   => $instructorId,
                'instructor_prog' => $facProgLabel,
                'course_prog'     => $progCheck['code'],
            ]);
            $error = "Program mismatch: {$instructorRow['name']} belongs to {$facProgLabel} and cannot be assigned to a {$progCheck['code']} class offering.";
        } elseif (!in_array(strtoupper((string)$subjectRow['department']), [program_to_department($progCheck['code']), 'GEN', ''], true)) {
            $error = "Subject mismatch: {$subjectRow['code']} belongs to the {$subjectRow['department']} department and cannot be offered under {$progCheck['code']}. Choose a {$progCheck['code']} or General Education subject.";
        } else {
            // Check year-level consistency between the subject code (e.g., CS201 -> Year 2) and chosen block (e.g., 2A -> Year 2)
            $subjectYear = subject_year_level((string)$subjectRow['code']);
            if ($subjectYear > 0 && $subjectYear !== (int)$secCheck['year_level']) {
                $error = "Year-level mismatch: {$subjectRow['code']} is a Year {$subjectYear} subject, so please choose a Year {$subjectYear} block (such as {$subjectYear}A) instead of {$secCheck['code']}.";
            } else {
                $programId   = $progCheck['id'];
                $sectionId   = $secCheck['id'];
                $program     = $progCheck['code'];
                $section     = $secCheck['code'];
                $sectionCode = $program . '-' . $section;
                $room        = $roomCheck['value'];
                $capacity    = (int)$capCheck['value'];
                try {
                    if ($id > 0) {
                        $existingCourse = q_one("SELECT * FROM courses WHERE id = ?", [$id]);
                        $unchanged = $existingCourse
                            && (int)$existingCourse['subject_id'] === $subjectId
                            && (int)$existingCourse['term_id'] === $termId
                            && (int)$existingCourse['instructor_id'] === $instructorId
                            && strtoupper((string)$existingCourse['program']) === $program
                            && strtoupper((string)$existingCourse['section']) === $section
                            && trim((string)($existingCourse['room'] ?? '')) === $room
                            && (int)($existingCourse['capacity'] ?? 40) === $capacity;
                        if ($unchanged) {
                            $error = 'No changes were made. Please review and update at least one field before saving.';
                        } else {
                            q(
                                "UPDATE courses
                                 SET subject_id = ?, term_id = ?, instructor_id = ?,
                                     program_id = ?, section_id = ?, program = ?, section = ?, section_code = ?,
                                     room = ?, capacity = ?
                                 WHERE id = ?",
                                [$subjectId, $termId, $instructorId, $programId, $sectionId, $program, $section, $sectionCode, $room, $capacity, $id]
                            );
                            $reassigned = ($existingCourse && (int)$existingCourse['instructor_id'] !== $instructorId);
                            if ($reassigned) {
                                notify_course_event(
                                    $id,
                                    'course_assigned',
                                    'course',
                                    'Course assigned: ' . $subjectRow['code'] . ' (' . $sectionCode . ')',
                                    $admin['name'] . ' assigned you to ' . $subjectRow['code'] . ' — ' . $subjectRow['title'] . ' (' . $termRow['name'] . ' · ' . $sectionCode . '). Open the Syllabus Editor to review or update the syllabus.',
                                    '3-syllabus/editor.php?course_id=' . $id
                                );
                            }
                            refresh_course_notifications($id);
                            audit('update_course', 'course', $id, ['section_code' => $sectionCode, 'room' => $room, 'capacity' => $capacity]);
                            flash('ok', "Course offering updated ($sectionCode)." . ($reassigned ? ' Newly assigned instructor notified.' : ''));
                            redirect('2-terms-subjects/courses.php');
                        }
                    } else {
                        q(
                            "INSERT INTO courses (subject_id, term_id, instructor_id, program_id, section_id, program, section, section_code, room, capacity)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                            [$subjectId, $termId, $instructorId, $programId, $sectionId, $program, $section, $sectionCode, $room, $capacity]
                        );
                        $newCourseId = (int)db()->lastInsertId();
                        q("INSERT OR IGNORE INTO syllabi (course_id, status) VALUES (?, 'draft')", [$newCourseId]);
                        notify_course_event(
                            $newCourseId,
                            'course_assigned',
                            'course',
                            'New course assigned: ' . $subjectRow['code'] . ' (' . $sectionCode . ')',
                            $admin['name'] . ' assigned you to ' . $subjectRow['code'] . ' — ' . $subjectRow['title'] . ' (' . $termRow['name'] . ' · ' . $sectionCode . '). Open the Syllabus Editor to write and submit your syllabus.',
                            '3-syllabus/editor.php?course_id=' . $newCourseId
                        );
                        audit('create_course', 'course', $newCourseId, ['section_code' => $sectionCode, 'instructor_id' => $instructorId]);
                        flash('ok', "Course offering ($sectionCode) created with a starter draft syllabus. Assigned instructor notified.");
                        redirect('2-terms-subjects/courses.php');
                    }
                } catch (PDOException $ex) {
                    $error = "A course offering for {$subjectRow['code']} in that term and block ($sectionCode) already exists.";
                }
            }
        }
    } elseif ($action === 'delete') {
        $id = parse_positive_id($_POST['id'] ?? 0);
        if ($id > 0) {
            delete_course_files([$id]);
            q("DELETE FROM courses WHERE id = ?", [$id]);
            audit('delete_course', 'course', $id);
            flash('ok', 'Course offering and its syllabus/resources were deleted.');
        }
        redirect('2-terms-subjects/courses.php');
    } elseif ($action === 'add_meeting') {
        $cid       = parse_positive_id($_POST['course_id'] ?? 0);
        $dayChk    = validate_int_range($_POST['day'] ?? '', 1, 7, 'Day');
        $timeChk   = validate_meeting_time_range(input('start_time'), input('end_time'));
        $mRoomChk  = validate_room_label(input('meeting_room'), false);
        $courseRow = $cid > 0 ? q_one("SELECT id, room FROM courses WHERE id = ?", [$cid]) : null;

        if (!$courseRow) {
            $error = 'Invalid course offering for schedule slot.';
        } elseif (!$dayChk['ok']) {
            $error = $dayChk['error'];
        } elseif (!$timeChk['ok']) {
            $error = $timeChk['error'];
        } elseif (!$mRoomChk['ok']) {
            $error = $mRoomChk['error'];
        } else {
            $startTime = $timeChk['start'];
            $endTime   = $timeChk['end'];
            $slotRoom  = $mRoomChk['value'] !== '' ? $mRoomChk['value'] : (string)($courseRow['room'] ?? '');
            $overlap   = (int)q_val(
                "SELECT COUNT(*) FROM course_meetings
                 WHERE course_id = ? AND day = ? AND start_time < ? AND end_time > ?",
                [$cid, $dayChk['value'], $endTime, $startTime]
            );
            if ($overlap > 0) {
                $error = 'This schedule slot overlaps with an existing meeting time for this class on the same day.';
            } else {
                try {
                    q(
                        "INSERT INTO course_meetings (course_id, day, start_time, end_time, room) VALUES (?, ?, ?, ?, ?)",
                        [$cid, $dayChk['value'], $startTime, $endTime, $slotRoom]
                    );
                    audit('add_course_meeting', 'course', $cid, ['day' => $dayChk['value'], 'start' => $startTime, 'end' => $endTime, 'room' => $slotRoom]);
                    flash('ok', 'Class schedule slot added.');
                    redirect('2-terms-subjects/courses.php?edit=' . $cid . '#schedule-box');
                } catch (PDOException $ex) {
                    $error = 'That exact day and time slot already exists for this class.';
                }
            }
        }
    } elseif ($action === 'delete_meeting') {
        $mid = parse_positive_id($_POST['meeting_id'] ?? 0);
        $cid = parse_positive_id($_POST['course_id'] ?? 0);
        if ($mid > 0) {
            q("DELETE FROM course_meetings WHERE id = ?", [$mid]);
            audit('delete_course_meeting', 'course', $cid ?: null, ['meeting_id' => $mid]);
            flash('ok', 'Class schedule slot removed.');
        }
        redirect($cid > 0 ? '2-terms-subjects/courses.php?edit=' . $cid . '#schedule-box' : '2-terms-subjects/courses.php');
    } elseif ($action === 'add_roster_student') {
        $cid = parse_positive_id($_POST['course_id'] ?? 0);
        $sid = parse_positive_id($_POST['student_id'] ?? 0);
        $courseRow = $cid > 0 ? q_one(
            "SELECT c.id, c.program_id, c.section_code, c.capacity, p.code AS program_code
             FROM courses c LEFT JOIN programs p ON p.id = c.program_id WHERE c.id = ?",
            [$cid]
        ) : null;
        $stuRow = $sid > 0 ? q_one(
            "SELECT u.id, u.name, u.program_id, p.code AS program_code
             FROM users u LEFT JOIN programs p ON p.id = u.program_id
             WHERE u.id = ? AND u.role = 'student'",
            [$sid]
        ) : null;

        if (!$courseRow || !$stuRow) {
            $error = 'Please select a valid student for this class roster.';
        } elseif ((int)($stuRow['program_id'] ?? 0) !== (int)($courseRow['program_id'] ?? 0)) {
            $stuProg = !empty($stuRow['program_code']) ? $stuRow['program_code'] : 'no program';
            $crsProg = !empty($courseRow['program_code']) ? $courseRow['program_code'] : 'this program';
            audit('roster_program_mismatch', 'course', $cid, ['student_id' => $sid, 'student_prog' => $stuProg, 'course_prog' => $crsProg]);
            $error = "Program mismatch: {$stuRow['name']} ({$stuProg}) cannot be assigned to a {$crsProg} class.";
        } else {
            $already = (int)q_val("SELECT COUNT(*) FROM enrollments WHERE course_id = ? AND student_id = ?", [$cid, $sid]) > 0;
            $curCnt  = (int)q_val("SELECT COUNT(*) FROM enrollments WHERE course_id = ?", [$cid]);
            $cap     = (int)($courseRow['capacity'] ?? 40);

            if ($already) {
                flash('info', "{$stuRow['name']} is already on this class roster.");
                redirect('2-terms-subjects/courses.php?edit=' . $cid . '#roster-box');
            } elseif ($curCnt >= $cap) {
                audit('roster_seat_limit_reached', 'course', $cid, ['enrolled' => $curCnt, 'capacity' => $cap]);
                $error = "Seat limit reached ({$curCnt} / {$cap} seats). Increase Seat Capacity before assigning another student.";
            } else {
                q("INSERT OR IGNORE INTO enrollments (course_id, student_id) VALUES (?, ?)", [$cid, $sid]);
                refresh_course_notifications($cid);
                audit('add_roster_student', 'course', $cid, ['student_id' => $sid, 'student_name' => $stuRow['name']]);
                flash('ok', "Assigned {$stuRow['name']} to {$courseRow['section_code']} roster.");
                redirect('2-terms-subjects/courses.php?edit=' . $cid . '#roster-box');
            }
        }
    } elseif ($action === 'remove_roster_student') {
        $cid = parse_positive_id($_POST['course_id'] ?? 0);
        $sid = parse_positive_id($_POST['student_id'] ?? 0);
        if ($cid > 0 && $sid > 0) {
            q("DELETE FROM enrollments WHERE course_id = ? AND student_id = ?", [$cid, $sid]);
            refresh_course_notifications($cid);
            audit('remove_roster_student', 'course', $cid, ['student_id' => $sid]);
            flash('ok', 'Student removed from class roster and their notifications for this class are now hidden.');
        }
        redirect($cid > 0 ? '2-terms-subjects/courses.php?edit=' . $cid . '#roster-box' : '2-terms-subjects/courses.php');
    } elseif ($action === 'add_program') {
        $codeChk = validate_program_code(input('program_code'));
        $nameChk = validate_program_name(input('program_name'));
        if (!$codeChk['ok']) {
            $error = $codeChk['error'];
        } elseif (!$nameChk['ok']) {
            $error = $nameChk['error'];
        } else {
            try {
                q("INSERT INTO programs (code, name) VALUES (?, ?)", [$codeChk['value'], $nameChk['value']]);
                $newProgId = (int)db()->lastInsertId();
                // Auto-create starter blocks 1A–4A so the new program can be used right away
                for ($yr = 1; $yr <= 4; $yr++) {
                    q("INSERT OR IGNORE INTO sections (program_id, code, year_level) VALUES (?, ?, ?)", [$newProgId, $yr . 'A', $yr]);
                }
                audit('create_program', 'program', $newProgId, ['code' => $codeChk['value']]);
                flash('ok', "Program {$codeChk['value']} added (with starter blocks 1A–4A).");
                redirect('2-terms-subjects/courses.php#programs-blocks');
            } catch (PDOException $ex) {
                $error = "Program code {$codeChk['value']} already exists.";
            }
        }
    } elseif ($action === 'delete_program') {
        $pid  = parse_positive_id($_POST['program_id'] ?? 0);
        $prog = $pid > 0 ? q_one("SELECT id, code FROM programs WHERE id = ?", [$pid]) : null;
        if ($prog) {
            $inUse = (int)q_val("SELECT COUNT(*) FROM courses WHERE program_id = ? OR upper(program) = ?", [$pid, strtoupper((string)$prog['code'])]);
            if ($inUse > 0) {
                flash('error', "Cannot remove {$prog['code']} because $inUse course offering(s) still use it.");
            } else {
                q("DELETE FROM programs WHERE id = ?", [$pid]);
                audit('delete_program', 'program', $pid, ['code' => $prog['code']]);
                flash('ok', "Program {$prog['code']} and its blocks were removed.");
            }
        }
        redirect('2-terms-subjects/courses.php#programs-blocks');
    } elseif ($action === 'add_section') {
        $pid    = parse_positive_id($_POST['section_program_id'] ?? 0);
        $prog   = $pid > 0 ? q_one("SELECT id, code FROM programs WHERE id = ?", [$pid]) : null;
        $secChk = validate_section(input('section_code_new'));
        if (!$prog) {
            $error = 'Please choose a valid program for the new block.';
        } elseif (!$secChk['ok']) {
            $error = $secChk['error'];
        } else {
            try {
                q(
                    "INSERT INTO sections (program_id, code, year_level) VALUES (?, ?, ?)",
                    [$pid, $secChk['value'], $secChk['year_level']]
                );
                $newSecId = (int)db()->lastInsertId();
                audit('create_section', 'section', $newSecId, ['program' => $prog['code'], 'code' => $secChk['value']]);
                flash('ok', "Block {$prog['code']}-{$secChk['value']} added.");
                redirect('2-terms-subjects/courses.php#programs-blocks');
            } catch (PDOException $ex) {
                $error = "Block {$prog['code']}-{$secChk['value']} already exists.";
            }
        }
    } elseif ($action === 'delete_section') {
        $sid = parse_positive_id($_POST['section_id'] ?? 0);
        $sec = $sid > 0 ? q_one(
            "SELECT s.id, s.code, p.code AS program_code
             FROM sections s JOIN programs p ON p.id = s.program_id WHERE s.id = ?",
            [$sid]
        ) : null;
        if ($sec) {
            $inUse = (int)q_val("SELECT COUNT(*) FROM courses WHERE section_id = ?", [$sid]);
            if ($inUse > 0) {
                flash('error', "Cannot remove block {$sec['program_code']}-{$sec['code']} because $inUse course offering(s) still use it.");
            } else {
                q("DELETE FROM sections WHERE id = ?", [$sid]);
                audit('delete_section', 'section', $sid, ['code' => $sec['program_code'] . '-' . $sec['code']]);
                flash('ok', "Block {$sec['program_code']}-{$sec['code']} removed.");
            }
        }
        redirect('2-terms-subjects/courses.php#programs-blocks');
    }
}

$termFilter = parse_positive_id($_GET['term_id'] ?? 0);
$whereSql   = $termFilter > 0 ? 'WHERE c.term_id = ?' : '';
$params     = $termFilter > 0 ? [$termFilter] : [];

$courses = q_all(
    "SELECT c.*,
            s.code AS subject_code, s.title AS subject_title, s.units AS subject_units,
            t.name AS term_name, t.is_current AS term_is_current,
            u.name AS instructor_name,
            COALESCE(sy.status, 'draft') AS syllabus_status,
            (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.id) AS student_count,
            (SELECT COUNT(*) FROM resources r WHERE r.course_id = c.id AND r.status = 'active') AS active_resources,
            (SELECT COUNT(*) FROM grading_components gc JOIN syllabi sy2 ON sy2.id = gc.syllabus_id WHERE sy2.course_id = c.id) AS grading_count
     FROM courses c
     JOIN subjects s ON s.id = c.subject_id
     JOIN terms t ON t.id = c.term_id
     JOIN users u ON u.id = c.instructor_id
     LEFT JOIN syllabi sy ON sy.course_id = c.id
     $whereSql
     ORDER BY t.is_current DESC, t.start_date DESC, s.code ASC, c.section_code ASC",
    $params
);

// Report any legacy courses whose program/block did not match official tables during migration
$unmappedCourses = q_all(
    "SELECT c.id, c.section_code, s.code AS subject_code
     FROM courses c
     JOIN subjects s ON s.id = c.subject_id
     WHERE c.program_id IS NULL OR c.section_id IS NULL
     ORDER BY c.id ASC"
);

$subjectsList = q_all("SELECT id, code, title, department FROM subjects ORDER BY code ASC");
$termsList    = q_all("SELECT id, name, is_current FROM terms ORDER BY is_current DESC, start_date DESC");
$facultyList  = q_all(
    "SELECT u.id, u.name, u.email, u.program_id, p.code AS program_code
     FROM users u
     LEFT JOIN programs p ON p.id = u.program_id
     WHERE u.role = 'faculty'
     ORDER BY p.code ASC, u.name ASC"
);
$programsList = q_all(
    "SELECT p.*,
            (SELECT COUNT(*) FROM sections sc WHERE sc.program_id = p.id) AS block_count,
            (SELECT COUNT(*) FROM courses c WHERE c.program_id = p.id) AS course_count
     FROM programs p
     ORDER BY p.code ASC"
);
$sectionsList = q_all(
    "SELECT sc.*, p.code AS program_code,
            (SELECT COUNT(*) FROM courses c WHERE c.section_id = sc.id) AS course_count
     FROM sections sc
     JOIN programs p ON p.id = sc.program_id
     ORDER BY p.code ASC, sc.year_level ASC, sc.code ASC"
);

$sectionsByProgram = [];
foreach ($sectionsList as $sc) {
    $sectionsByProgram[$sc['program_code']][] = [
        'code'       => $sc['code'],
        'year_level' => (int)$sc['year_level'],
    ];
}

$subjectOpts       = ['' => 'Select subject...'];
$subjectYears      = [];
$subjectsByProgram = [];
foreach ($programsList as $p) {
    $subjectsByProgram[$p['code']] = [];
}
foreach ($subjectsList as $s) {
    $yr   = subject_year_level((string)$s['code']);
    $dept = strtoupper(trim((string)$s['department']));
    $lbl  = $s['code'] . ' — ' . $s['title'] . ($yr > 0 ? " (Year $yr)" : '');
    $subjectYears[(string)$s['id']] = $yr;
    $subjectOpts[$s['id']]          = $lbl;
    foreach ($programsList as $p) {
        $pDept = program_to_department((string)$p['code']);
        if ($dept === $pDept || $dept === 'GEN' || $dept === '') {
            $subjectsByProgram[$p['code']][] = [
                'id'    => (int)$s['id'],
                'label' => $lbl . ($dept === 'GEN' ? ' [GenEd]' : ''),
                'year'  => $yr,
            ];
        }
    }
}

$termOpts       = ['' => 'Select term...'];
$termFilterOpts = ['0' => 'All Terms'];
foreach ($termsList as $t) {
    $lbl = $t['name'] . ((int)$t['is_current'] ? ' (Current)' : '');
    $termOpts[$t['id']]       = $lbl;
    $termFilterOpts[$t['id']] = $lbl;
}

$facultyOpts      = ['' => 'Select faculty instructor...'];
$facultyByProgram = [];
foreach ($facultyList as $f) {
    $pLabel = !empty($f['program_code']) ? $f['program_code'] : 'Unassigned';
    $facultyOpts[$f['id']] = $f['name'] . ' (' . $pLabel . ' · ' . $f['email'] . ')';
    if (!empty($f['program_code'])) {
        $facultyByProgram[$f['program_code']][] = [
            'id'    => (int)$f['id'],
            'label' => $f['name'] . ' (' . $pLabel . ')',
        ];
    }
}

$programOpts   = ['' => 'Select program...'];
$programIdOpts = ['' => 'Select program...'];
foreach ($programsList as $p) {
    $programOpts[$p['code']] = $p['code'] . ' — ' . $p['name'];
    $programIdOpts[$p['id']] = $p['code'] . ' — ' . $p['name'];
}

$selectedProgram = (string)($editing['program'] ?? ($_POST['program'] ?? ($programsList[0]['code'] ?? '')));
$selectedSection = (string)($editing['section'] ?? ($_POST['section'] ?? ''));

$dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
$meetingsByCourse = [];
foreach (q_all("SELECT id, course_id, day, start_time, end_time, room FROM course_meetings ORDER BY day ASC, start_time ASC") as $mt) {
    $meetingsByCourse[(int)$mt['course_id']][] = $mt;
}
$editingMeetings = $editing ? ($meetingsByCourse[(int)$editing['id']] ?? []) : [];
$editingRoster   = $editing ? q_all(
    "SELECT u.id, u.name, u.email, p.code AS program_code
     FROM enrollments e
     JOIN users u ON u.id = e.student_id
     LEFT JOIN programs p ON p.id = u.program_id
     WHERE e.course_id = ?
     ORDER BY u.name ASC",
    [(int)$editing['id']]
) : [];
$availableRosterOpts = ['' => 'Select matching-program student...'];
if ($editing && !empty($editing['program_id'])) {
    $availStus = q_all(
        "SELECT u.id, u.name, u.email
         FROM users u
         WHERE u.role = 'student'
           AND u.program_id = ?
           AND u.id NOT IN (SELECT student_id FROM enrollments WHERE course_id = ?)
         ORDER BY u.name ASC",
        [(int)$editing['program_id'], (int)$editing['id']]
    );
    foreach ($availStus as $st) {
        $availableRosterOpts[$st['id']] = $st['name'] . ' (' . $st['email'] . ')';
    }
}

page_header('Classes, Schedules & Seats');
page_hero(
    'Classes, Schedules',
    '& Seats',
    'Set up class offerings, weekly schedules, rooms, seat limits, official programs/blocks, and assigned faculty instructors.',
    '<a class="btn btn-gold" href="' . url('4-resources/index.php') . '">' . icon('folder') . ' Learning Materials</a>'
);
?>
<div class="wrap">
  <?php if ($error): ?>
    <div class="notice bad" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <?php if ($unmappedCourses): ?>
    <div class="notice info" role="status">
      <strong>Legacy offerings need review:</strong>
      <?php
        $labels = array_map(fn($u) => $u['subject_code'] . ' (' . $u['section_code'] . ')', $unmappedCourses);
        echo e(implode(', ', $labels));
      ?>
      — these older records were kept safely during migration. Click Edit to link each one to an official Program and Block.
    </div>
  <?php endif; ?>

  <div class="two-col">
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Class Offerings (<?= count($courses) ?>)</h2>
          <p>Each class offering pairs a Program + Block with a Subject, Term, Schedule, Room/Seats, and Faculty.</p>
        </div>
        <form method="get" class="panel-tools" data-auto-filter>
          <label class="sr-only" for="filter-term">Filter by term</label>
          <select id="filter-term" name="term_id" style="height:36px;border:1px solid var(--line-strong);border-radius:10px;padding:0 10px;background:var(--surface)">
            <?= select_options($termFilterOpts, $termFilter) ?>
          </select>
        </form>
      </div>

      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>Course &amp; Schedule</th>
              <th>Term &amp; Instructor</th>
              <th>Syllabus</th>
              <th class="num">Seats / Files</th>
              <th class="num">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$courses): ?>
              <tr class="empty-row"><td colspan="5">No course offerings found for this filter.</td></tr>
            <?php else: foreach ($courses as $c):
              $cMeetings = $meetingsByCourse[(int)$c['id']] ?? [];
            ?>
              <tr>
                <td>
                  <span class="course-code"><?= e($c['subject_code']) ?> · <?= e($c['section_code']) ?></span><br>
                  <b style="color:var(--ink)"><?= e($c['subject_title']) ?></b>
                  <?php if ($cMeetings): ?>
                    <div class="muted" style="font-size:11.5px;margin-top:3px">
                      <?php
                        $schedParts = array_map(
                            fn($m) => ($dayNames[(int)$m['day']] ?? 'D' . $m['day']) . ' ' . $m['start_time'] . '–' . $m['end_time'],
                            $cMeetings
                        );
                        echo e(implode(' · ', $schedParts));
                      ?>
                    </div>
                  <?php endif; ?>
                </td>
                <td>
                  <span><?= e($c['term_name']) ?></span><br>
                  <span class="muted" style="font-size:12.5px"><?= e($c['instructor_name']) ?></span>
                  <?php if (!empty($c['room'])): ?>
                    <br><span class="muted" style="font-size:11.5px">Room: <?= e($c['room']) ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <?= status_chip($c['syllabus_status']) ?>
                  <br><span class="muted" style="font-size:11.5px"><?= (int)$c['grading_count'] ?> grading item(s)</span>
                </td>
                <td class="num">
                  <span class="num" title="Current roster / seat limit"><?= (int)$c['student_count'] ?> / <?= (int)($c['capacity'] ?? 40) ?> seats</span><br>
                  <a href="<?= url('4-resources/index.php?course_id=' . (int)$c['id']) ?>"><?= (int)$c['active_resources'] ?> resource(s)</a>
                </td>
                <td>
                  <div class="row-actions">
                    <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . (int)$c['id']) ?>"><?= icon('eye') ?> View</a>
                    <a class="btn btn-ghost btn-sm" href="<?= url('2-terms-subjects/courses.php?edit=' . (int)$c['id']) ?>"><?= icon('edit') ?></a>
                    <form method="post" class="inline"
                          data-confirm-modal="Delete <?= e($c['subject_code'] . ' ' . $c['section_code']) ?>? Its syllabus, schedules, and all uploaded resources will be permanently deleted."
                          data-confirm-title="Delete Course Offering"
                          data-confirm-ok="Delete Offering">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                      <button class="btn btn-danger-ghost btn-sm" type="submit"><?= icon('trash') ?></button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <section class="panel">
      <div class="panel-head">
        <div>
          <h2><?= $editing ? 'Edit Class Offering' : 'New Class Offering' ?></h2>
          <p>Pick the Program (Course) first — Subject, Block, and Faculty filter automatically.</p>
        </div>
        <?php if ($editing): ?>
          <a class="btn btn-ghost btn-sm" href="<?= url('2-terms-subjects/courses.php') ?>">Cancel</a>
        <?php endif; ?>
      </div>
      <div class="panel-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">

          <div class="form-grid">
            <div class="field">
              <label for="course-program">Program (Degree Course)</label>
              <select id="course-program" name="program" required>
                <?= select_options($programOpts, $selectedProgram) ?>
              </select>
            </div>
            <div class="field">
              <label for="course-section">Block / Section</label>
              <select id="course-section" name="section" data-selected="<?= e($selectedSection) ?>" required>
                <option value="">Select block...</option>
              </select>
            </div>
          </div>

          <div class="field" style="margin-top:14px">
            <label for="subject_id">Subject (filtered by Program)</label>
            <select id="subject_id" name="subject_id" data-selected="<?= e((string)($editing['subject_id'] ?? ($_POST['subject_id'] ?? ''))) ?>" required>
              <?= select_options($subjectOpts, $editing['subject_id'] ?? ($_POST['subject_id'] ?? '')) ?>
            </select>
          </div>
          <span class="hint" id="course-year-hint" style="display:block;margin-top:8px">
            Block year (1–4) must match the subject's year level (e.g., CS201 &rarr; 2A).
          </span>

          <div class="field" style="margin-top:14px">
            <label for="term_id">Academic Term</label>
            <select id="term_id" name="term_id" required>
              <?= select_options($termOpts, $editing['term_id'] ?? ($_POST['term_id'] ?? '')) ?>
            </select>
          </div>
          <div class="field" style="margin-top:14px">
            <label for="instructor_id">Assigned Instructor (Faculty — same program only)</label>
            <select id="instructor_id" name="instructor_id" data-selected="<?= e((string)($editing['instructor_id'] ?? ($_POST['instructor_id'] ?? ''))) ?>" required>
              <?= select_options($facultyOpts, $editing['instructor_id'] ?? ($_POST['instructor_id'] ?? '')) ?>
            </select>
          </div>

          <div class="form-grid" style="margin-top:14px">
            <div class="field">
              <label for="course-room">Room / Lab (Single Venue)</label>
              <input id="course-room" name="room" type="text" maxlength="25" list="campus-rooms-list" data-room-label value="<?= e($editing['room'] ?? old('room')) ?>" placeholder="e.g., Room 203 or Lab 1">
              <span class="hint">Room 100–599, Lab 1–20, Lecture Hall 1–10, AVR, Gymnasium, Library, Online, or TBA.</span>
            </div>
            <div class="field">
              <label for="course-capacity">Seat Capacity (5–100)</label>
              <input id="course-capacity" name="capacity" type="number" inputmode="numeric" data-digits-only min="5" max="100" maxlength="3" value="<?= e((string)($editing['capacity'] ?? old('capacity', '40'))) ?>" required>
              <span class="hint">Whole number between 5 and 100 seats.</span>
            </div>
          </div>
          <datalist id="campus-rooms-list">
            <option value="Lab 1"><option value="Lab 2"><option value="Lab 3"><option value="Lab 4">
            <option value="Room 201"><option value="Room 202"><option value="Room 203"><option value="Room 204"><option value="Room 205">
            <option value="AVR"><option value="Gymnasium"><option value="Auditorium"><option value="Library"><option value="Online"><option value="TBA">
          </datalist>

          <div class="form-actions">
            <button class="btn btn-red" type="submit"><?= $editing ? 'Save Class Offering' : 'Create Class Offering' ?></button>
          </div>
        </form>

        <?php if ($editing): ?>
          <hr style="border:0;border-top:1px solid var(--line);margin:22px 0 18px">
          <div id="schedule-box">
            <h3 style="margin:0 0 6px;font-size:15px">Class Schedule Slots (<span class="num"><?= count($editingMeetings) ?></span>)</h3>
            <p class="muted" style="margin:0 0 12px;font-size:12.5px">Manage weekly meeting days, times, and rooms for this class.</p>
            <?php if ($editingMeetings): ?>
              <div style="display:grid;gap:8px;margin-bottom:14px">
                <?php foreach ($editingMeetings as $em): ?>
                  <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 12px;border:1px solid var(--line);border-radius:10px;background:var(--surface-2)">
                    <span class="num" style="font-size:13px">
                      <b><?= e($dayNames[(int)$em['day']] ?? 'Day ' . $em['day']) ?></b>
                      <?= e($em['start_time']) ?>–<?= e($em['end_time']) ?>
                      <?= $em['room'] !== '' ? ' · ' . e($em['room']) : '' ?>
                    </span>
                    <form method="post" class="inline">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete_meeting">
                      <input type="hidden" name="course_id" value="<?= (int)$editing['id'] ?>">
                      <input type="hidden" name="meeting_id" value="<?= (int)$em['id'] ?>">
                      <button class="btn btn-danger-ghost btn-sm" type="submit" aria-label="Remove schedule slot"><?= icon('trash') ?></button>
                    </form>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>

            <form method="post" class="form-grid" style="align-items:end">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="add_meeting">
              <input type="hidden" name="course_id" value="<?= (int)$editing['id'] ?>">
              <div class="field">
                <label for="mt-day">Day</label>
                <select id="mt-day" name="day" required>
                  <?= select_options($dayNames, 1) ?>
                </select>
              </div>
              <div class="field">
                <label for="mt-room">Room / Lab (optional)</label>
                <input id="mt-room" name="meeting_room" type="text" maxlength="25" list="campus-rooms-list" data-room-label value="<?= e((string)($editing['room'] ?? '')) ?>" placeholder="e.g., Room 203 or Lab 1">
              </div>
              <div class="field">
                <label for="mt-start">Start Time (06:00–21:00)</label>
                <input id="mt-start" name="start_time" type="time" min="06:00" max="21:00" value="08:00" required>
              </div>
              <div class="field">
                <label for="mt-end">End Time (06:30–21:30)</label>
                <input id="mt-end" name="end_time" type="time" min="06:30" max="21:30" value="09:30" required>
              </div>
              <div class="field full">
                <button class="btn btn-ghost btn-sm" type="submit"><?= icon('plus') ?> Add Schedule Slot</button>
              </div>
            </form>
          </div>

          <hr style="border:0;border-top:1px solid var(--line);margin:22px 0 18px">
          <div id="roster-box">
            <?php
              $rosterCount = count($editingRoster);
              $seatCap     = (int)($editing['capacity'] ?? 40);
              $isFull      = $rosterCount >= $seatCap;
            ?>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:6px">
              <h3 style="margin:0;font-size:15px">Class Roster <span class="muted" style="font-weight:500;font-size:12.5px">(Core SIS Sync · Demo Helper)</span></h3>
              <span class="chip <?= $isFull ? 'red' : 'green' ?>"><span class="num"><?= $rosterCount ?> / <?= $seatCap ?></span> seats</span>
            </div>
            <p class="muted" style="margin:0 0 12px;font-size:12.5px">
              Synced with the shared <code>enrollments</code> table. Only <b><?= e($editing['program']) ?></b> students can be assigned, up to the seat limit.
            </p>
            <?php if ($editingRoster): ?>
              <div style="display:grid;gap:8px;margin-bottom:14px">
                <?php foreach ($editingRoster as $rs): ?>
                  <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 12px;border:1px solid var(--line);border-radius:10px;background:var(--surface-2)">
                    <span style="font-size:13px">
                      <b><?= e($rs['name']) ?></b>
                      <span class="muted" style="font-size:12px"> · <?= e($rs['email']) ?></span>
                    </span>
                    <form method="post" class="inline"
                          data-confirm-modal="Remove <?= e($rs['name']) ?> from this class roster? Their notifications for this class will be hidden."
                          data-confirm-title="Remove From Roster"
                          data-confirm-ok="Remove">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="remove_roster_student">
                      <input type="hidden" name="course_id" value="<?= (int)$editing['id'] ?>">
                      <input type="hidden" name="student_id" value="<?= (int)$rs['id'] ?>">
                      <button class="btn btn-danger-ghost btn-sm" type="submit" aria-label="Remove student from roster"><?= icon('trash') ?></button>
                    </form>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <p class="muted" style="margin:0 0 12px;font-size:12.5px">No students on this class roster yet.</p>
            <?php endif; ?>

            <?php if ($isFull): ?>
              <div class="notice info" style="margin:0;padding:8px 12px;font-size:12.5px">
                This class has reached its seat capacity (<?= $rosterCount ?> / <?= $seatCap ?>). Increase Seat Capacity above to add more students.
              </div>
            <?php elseif (count($availableRosterOpts) > 1): ?>
              <form method="post" class="form-grid" style="grid-template-columns:1fr auto;align-items:end;gap:10px">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_roster_student">
                <input type="hidden" name="course_id" value="<?= (int)$editing['id'] ?>">
                <div class="field">
                  <label for="roster-student">Assign <?= e($editing['program']) ?> Student (Demo Sync)</label>
                  <select id="roster-student" name="student_id" required>
                    <?= select_options($availableRosterOpts, '') ?>
                  </select>
                </div>
                <button class="btn btn-ghost btn-sm" type="submit"><?= icon('plus') ?> Assign</button>
              </form>
            <?php else: ?>
              <p class="muted" style="margin:0;font-size:12.5px">All registered <?= e($editing['program']) ?> students are already on this roster.</p>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>
    </section>
  </div>

  <!-- Compact Official Programs & Blocks Manager -->
  <div class="two-col even" id="programs-blocks" style="margin-top:26px">
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Official Programs (<span class="num"><?= count($programsList) ?></span>)</h2>
          <p>Only programs listed here can be chosen on course offerings.</p>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>Code</th>
              <th>Program Name</th>
              <th class="num">Blocks</th>
              <th class="num">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($programsList as $p): ?>
              <tr>
                <td><span class="course-code"><?= e($p['code']) ?></span></td>
                <td><?= e($p['name']) ?></td>
                <td class="num"><?= (int)$p['block_count'] ?></td>
                <td class="num">
                  <?php if ((int)$p['course_count'] > 0): ?>
                    <span class="muted" style="font-size:12px">In use (<?= (int)$p['course_count'] ?>)</span>
                  <?php else: ?>
                    <form method="post" class="inline"
                          data-confirm-modal="Remove program <?= e($p['code']) ?> and all its blocks?"
                          data-confirm-title="Remove Program"
                          data-confirm-ok="Remove">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete_program">
                      <input type="hidden" name="program_id" value="<?= (int)$p['id'] ?>">
                      <button class="btn btn-danger-ghost btn-sm" type="submit"><?= icon('trash') ?></button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="panel-body" style="border-top:1px solid var(--line)">
        <form method="post" class="form-grid" style="grid-template-columns:130px 1fr auto;align-items:end;gap:10px">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="add_program">
          <div class="field">
            <label for="new-prog-code">Code</label>
            <input id="new-prog-code" name="program_code" type="text" maxlength="10" pattern="[A-Za-z]{2,10}" placeholder="e.g., BSIS" required>
          </div>
          <div class="field">
            <label for="new-prog-name">Program Name</label>
            <input id="new-prog-name" name="program_name" type="text" minlength="5" maxlength="120" data-person-name placeholder="e.g., BS in Information Systems" required>
          </div>
          <button class="btn btn-red btn-sm" type="submit"><?= icon('plus') ?> Add</button>
        </form>
      </div>
    </section>

    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Official Blocks / Sections (<span class="num"><?= count($sectionsList) ?></span>)</h2>
          <p>Format: Year (1–4) + one uppercase letter (e.g., 2A, 3C).</p>
        </div>
      </div>
      <div class="panel-body" style="padding-bottom:12px">
        <form method="post" class="form-grid" style="grid-template-columns:1fr 110px auto;align-items:end;gap:10px">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="add_section">
          <div class="field">
            <label for="new-sec-prog">Program</label>
            <select id="new-sec-prog" name="section_program_id" required>
              <?= select_options($programIdOpts, '') ?>
            </select>
          </div>
          <div class="field">
            <label for="new-sec-code">Block</label>
            <input id="new-sec-code" name="section_code_new" type="text" maxlength="2" pattern="[1-4][A-Za-z]" data-section-code placeholder="e.g., 2D" required>
          </div>
          <button class="btn btn-red btn-sm" type="submit"><?= icon('plus') ?> Add</button>
        </form>
      </div>
      <div class="table-wrap" style="max-height:260px;overflow-y:auto;border-top:1px solid var(--line)">
        <table class="data">
          <thead>
            <tr>
              <th>Program</th>
              <th>Block</th>
              <th class="num">Year</th>
              <th class="num">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($sectionsList as $sc): ?>
              <tr>
                <td><span class="course-code"><?= e($sc['program_code']) ?></span></td>
                <td><b><?= e($sc['code']) ?></b></td>
                <td class="num">Year <?= (int)$sc['year_level'] ?></td>
                <td class="num">
                  <?php if ((int)$sc['course_count'] > 0): ?>
                    <span class="muted" style="font-size:12px">In use</span>
                  <?php else: ?>
                    <form method="post" class="inline"
                          data-confirm-modal="Remove block <?= e($sc['program_code'] . '-' . $sc['code']) ?>?"
                          data-confirm-title="Remove Block"
                          data-confirm-ok="Remove">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete_section">
                      <input type="hidden" name="section_id" value="<?= (int)$sc['id'] ?>">
                      <button class="btn btn-danger-ghost btn-sm" type="submit"><?= icon('trash') ?></button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</div>
<script>
  window.MOD4_SECTIONS_BY_PROGRAM = <?= json_encode($sectionsByProgram, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  window.MOD4_SUBJECTS_BY_PROGRAM = <?= json_encode($subjectsByProgram, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  window.MOD4_FACULTY_BY_PROGRAM = <?= json_encode($facultyByProgram, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  window.MOD4_SUBJECT_YEARS = <?= json_encode($subjectYears, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<?php
page_footer();
