<?php
// What this file does: Lets the assigned faculty member edit a course syllabus, grading weights, weekly units, copy a past term, and submit for Department Chair review.
// Who can use it: Assigned Faculty for this course only (Admins can view syllabi read-only, not edit or submit).
// What it uses: shared/bootstrap.php, shared/uploads.php, shared/notifications.php, syllabi, units, and grading_components tables.
require __DIR__ . '/../shared/bootstrap.php';

$user     = require_role('faculty');
$courseId = parse_positive_id($_GET['course_id'] ?? $_POST['course_id'] ?? 0);
$course   = $courseId > 0 ? fetch_course($courseId) : null;

if (!$course) {
    render_error(404, 'Course not found', 'The requested course offering does not exist.');
}
if (!can_edit_syllabus($user, $courseId)) {
    audit('access_denied', 'syllabus_editor', $courseId, ['role' => $user['role']]);
    render_error(403, 'Access denied', 'Only the faculty instructor assigned to this course can edit or submit its syllabus.');
}

// Ensure a syllabus row exists (one syllabus per course offering)
$syllabus = q_one("SELECT * FROM syllabi WHERE course_id = ?", [$courseId]);
if (!$syllabus) {
    q("INSERT INTO syllabi (course_id, status) VALUES (?, 'draft')", [$courseId]);
    $syllabus = q_one("SELECT * FROM syllabi WHERE course_id = ?", [$courseId]);
}
$syllabusId = (int)$syllabus['id'];
$error      = null;

// ---------- Small Action Handlers (called from the POST switch below) ----------

/** Returns true when a syllabus is locked because Chairperson or Dean is actively reviewing it. */
function syllabus_is_under_review(string $status): bool
{
    return in_array($status, ['pending_chair', 'pending_dean'], true);
}

/** Resets a published syllabus back to Draft, clearing prior approval stamps and hiding student alerts until re-approved. */
function syllabus_revert_published_to_draft(int $syllabusId, int $courseId): void
{
    q(
        "UPDATE syllabi
         SET status = 'draft',
             chair_approved_by = NULL, chair_approved_at = NULL,
             reviewed_by = NULL, reviewed_at = NULL, review_note = '',
             updated_at = ?
         WHERE id = ?",
        [now_sql(), $syllabusId]
    );
    refresh_course_notifications($courseId);
}

/** Saves the new drag-and-drop or up/down order of weekly units. */
function handle_reorder_units(array $syllabus, int $courseId): never
{
    $syllabusId = (int)$syllabus['id'];
    $status     = (string)$syllabus['status'];
    $isAjax     = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

    if (syllabus_is_under_review($status)) {
        audit('syllabus_edit_blocked_under_review', 'syllabus', $syllabusId, ['course_id' => $courseId, 'status' => $status, 'action' => 'reorder_units']);
        $msg = 'Editing is locked while this syllabus is under review. Withdraw your submission first to make changes.';
        if ($isAjax) {
            http_response_code(409);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => $msg]);
            exit;
        }
        flash('error', $msg);
        redirect('3-syllabus/editor.php?course_id=' . $courseId);
    }

    if ($status === 'published') {
        audit('syllabus_reorder_blocked_published', 'syllabus', $syllabusId, ['course_id' => $courseId]);
        $msg = 'This syllabus is Published. Click "Unpublish to Draft" first before reordering weekly units (changes require Chair & Dean re-approval).';
        if ($isAjax) {
            http_response_code(409);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => $msg]);
            exit;
        }
        flash('error', $msg);
        redirect('3-syllabus/editor.php?course_id=' . $courseId);
    }

    $orderRaw = input('order');
    $ids      = array_values(array_filter(array_map('intval', explode(',', $orderRaw)), fn($v) => $v > 0));
    foreach ($ids as $pos => $unitId) {
        q("UPDATE units SET sort_order = ? WHERE id = ? AND syllabus_id = ?", [$pos + 1, $unitId, $syllabusId]);
    }
    q("UPDATE syllabi SET updated_at = ? WHERE id = ?", [now_sql(), $syllabusId]);
    audit('reorder_units', 'syllabus', $syllabusId, ['course_id' => $courseId, 'count' => count($ids)]);

    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
        exit;
    }
    flash('ok', 'Weekly unit order updated.');
    redirect('3-syllabus/editor.php?course_id=' . $courseId);
}

/** Copies overview, objectives, grading weights, weekly units, and attachment from another term's syllabus into Draft. */
function handle_copy_syllabus(array $user, array $course, array $syllabus): never
{
    $courseId   = (int)$course['id'];
    $syllabusId = (int)$syllabus['id'];
    $status     = (string)$syllabus['status'];

    if (syllabus_is_under_review($status)) {
        audit('syllabus_copy_blocked_under_review', 'syllabus', $syllabusId, ['course_id' => $courseId, 'status' => $status]);
        flash('error', 'Copy from Previous Term is locked while this syllabus is under review. Withdraw your submission first.');
        redirect('3-syllabus/editor.php?course_id=' . $courseId);
    }

    $wasPublished = ($status === 'published');
    if ($wasPublished && input('confirm_unpublish') !== '1') {
        audit('syllabus_copy_blocked_unconfirmed_published', 'syllabus', $syllabusId, ['course_id' => $courseId]);
        flash('error', 'This syllabus is currently Published. Copying from a previous term requires explicit confirmation because it will overwrite the live syllabus and revert it to Draft for re-approval.');
        redirect('3-syllabus/editor.php?course_id=' . $courseId);
    }

    $sourceCourseId = parse_positive_id($_POST['source_course_id'] ?? 0);
    $sourceCourse   = $sourceCourseId > 0 ? fetch_course($sourceCourseId) : null;
    $sourceSyl      = $sourceCourseId > 0 ? q_one("SELECT * FROM syllabi WHERE course_id = ?", [$sourceCourseId]) : null;

    if (!$sourceCourse || !$sourceSyl || $sourceCourseId === $courseId) {
        flash('error', 'Please select a valid previous-term syllabus to copy from.');
        redirect('3-syllabus/editor.php?course_id=' . $courseId);
    }

    $allowedCopy = ((int)$sourceCourse['instructor_id'] === (int)$user['id'])
        || ((int)$sourceCourse['subject_id'] === (int)$course['subject_id'] && $sourceSyl['status'] === 'published');

    if (!$allowedCopy) {
        render_error(403, 'Access denied', 'You cannot copy from that course syllabus.');
    }

    // Replace target attachment cleanly (duplicate source file if present, or clear if source has none)
    $copiedPath = null;
    $copiedName = null;
    $copiedSize = null;
    $copiedMime = null;
    if (!empty($syllabus['file_path'])) {
        delete_stored_file((string)$syllabus['file_path']);
    }
    if (!empty($sourceSyl['file_path'])) {
        $dup = duplicate_stored_file((string)$sourceSyl['file_path']);
        if ($dup) {
            $copiedPath = $dup;
            $copiedName = $sourceSyl['file_name'];
            $copiedSize = $sourceSyl['file_size'];
            $copiedMime = $sourceSyl['mime_type'];
        }
    }

    q(
        "UPDATE syllabi
         SET overview = ?, objectives = ?, grading_policy = ?,
             file_path = ?, file_name = ?, file_size = ?, mime_type = ?,
             status = 'draft',
             chair_approved_by = NULL, chair_approved_at = NULL,
             reviewed_by = NULL, reviewed_at = NULL, review_note = '',
             updated_at = ?
         WHERE id = ?",
        [
            $sourceSyl['overview'],
            $sourceSyl['objectives'],
            $sourceSyl['grading_policy'],
            $copiedPath,
            $copiedName,
            $copiedSize,
            $copiedMime,
            now_sql(),
            $syllabusId,
        ]
    );

    $srcComps = q_all("SELECT name, percent FROM grading_components WHERE syllabus_id = ? ORDER BY sort_order ASC, id ASC", [(int)$sourceSyl['id']]);
    q("DELETE FROM grading_components WHERE syllabus_id = ?", [$syllabusId]);
    foreach ($srcComps as $idx => $sc) {
        q(
            "INSERT INTO grading_components (syllabus_id, name, percent, sort_order) VALUES (?, ?, ?, ?)",
            [$syllabusId, $sc['name'], $sc['percent'], $idx + 1]
        );
    }

    $srcUnits = q_all("SELECT title, week_number FROM units WHERE syllabus_id = ? ORDER BY sort_order ASC, week_number ASC, id ASC", [(int)$sourceSyl['id']]);
    q("DELETE FROM units WHERE syllabus_id = ?", [$syllabusId]);
    foreach ($srcUnits as $idx => $su) {
        q(
            "INSERT INTO units (syllabus_id, title, week_number, sort_order) VALUES (?, ?, ?, ?)",
            [$syllabusId, $su['title'], $su['week_number'], $idx + 1]
        );
    }

    $note = 'Copied syllabus from ' . $sourceCourse['subject_code'] . ' (' . $sourceCourse['term_name'] . ')'
        . ($wasPublished ? ' — unpublished & reverted to Draft for re-approval' : '');
    $ver  = record_syllabus_version($syllabusId, $note, (int)$user['id']);
    refresh_course_notifications($courseId);
    audit('copy_syllabus', 'syllabus', $syllabusId, [
        'from_course_id' => $sourceCourseId,
        'version'        => $ver,
        'was_published'  => $wasPublished,
    ]);
    flash('ok', $note . ' (v' . $ver . ').' . ($wasPublished ? ' Hidden from students until re-approved by Chair and Dean.' : ' Review any updates and submit for Chair approval.'));
    redirect('3-syllabus/editor.php?course_id=' . $courseId);
}

/** Validates and saves the main syllabus form, creating a numbered version snapshot. Returns error string on failure. */
function handle_save_syllabus(array $user, array $course, array $syllabus): ?string
{
    $courseId   = (int)$course['id'];
    $syllabusId = (int)$syllabus['id'];
    $status     = (string)$syllabus['status'];

    if (syllabus_is_under_review($status)) {
        audit('syllabus_edit_blocked_under_review', 'syllabus', $syllabusId, ['course_id' => $courseId, 'status' => $status, 'action' => 'save_syllabus']);
        return 'Editing is locked while this syllabus is under Department Chair or Dean review. Withdraw your submission first to make changes.';
    }

    $wasPublished = ($status === 'published');
    if ($wasPublished && input('confirm_unpublish') !== '1') {
        audit('syllabus_edit_blocked_unconfirmed_published', 'syllabus', $syllabusId, ['course_id' => $courseId, 'action' => 'save_syllabus']);
        return 'This syllabus is currently Published. Confirm that you want to revert it to Draft (hiding unapproved edits from students until Chair & Dean re-approve) before saving.';
    }

    $overviewChk = validate_text(input('overview'), 'Course overview', true, 3000, 10);
    $policyChk   = validate_text(input('grading_policy'), 'Grading policy', false, 2000);
    $noteChk     = validate_text(input('change_note'), 'Change note', false, 200);

    if (!$overviewChk['ok']) return $overviewChk['error'];
    preg_match_all('/\p{L}/u', $overviewChk['value'], $ovLetters);
    if (count($ovLetters[0]) < 5) {
        return 'Course overview must be a real description (at least 5 letters, not numbers or symbols only).';
    }
    if (!$policyChk['ok'])   return $policyChk['error'];
    if (!$noteChk['ok'])     return $noteChk['error'];

    $objectives = [];
    $rawObjs    = $_POST['objectives'] ?? [];
    if (is_array($rawObjs)) {
        foreach ($rawObjs as $item) {
            if (trim((string)$item) === '') {
                continue;
            }
            $objChk = validate_label_text((string)$item, 'Learning objective', 5, 300);
            if (!$objChk['ok']) {
                return $objChk['error'];
            }
            $objectives[] = $objChk['value'];
        }
    }

    if (!$objectives) {
        return 'Please add at least one learning objective before saving your syllabus.';
    }

    $gradeNames    = $_POST['grade_name'] ?? [];
    $gradePercents = $_POST['grade_percent'] ?? [];
    $components    = [];
    $totalPercent  = 0;
    if (is_array($gradeNames) && is_array($gradePercents)) {
        $count = max(count($gradeNames), count($gradePercents));
        for ($i = 0; $i < $count; $i++) {
            $rawName = trim((string)($gradeNames[$i] ?? ''));
            $rawPct  = trim((string)($gradePercents[$i] ?? ''));
            if ($rawName === '' && $rawPct === '') {
                continue;
            }
            $cNameChk = validate_label_text($rawName, 'Grading component name', 2, 80);
            $cPctChk  = validate_int_range($rawPct, 1, 100, 'Grading percentage');
            if (!$cNameChk['ok']) return $cNameChk['error'];
            if (!$cPctChk['ok'])  return $cPctChk['error'];
            $components[]  = [$cNameChk['value'], $cPctChk['value']];
            $totalPercent += $cPctChk['value'];
        }
    }

    if (!$components) {
        return 'Add at least one grading component totaling 100%.';
    }
    if ($totalPercent !== 100) {
        return 'Grading components must total exactly 100% (currently ' . $totalPercent . '%).';
    }

    $hasNewFile = isset($_FILES['syllabus_file']) && (int)$_FILES['syllabus_file']['error'] !== UPLOAD_ERR_NO_FILE;

    // Prevent saving a duplicate version if nothing changed compared to the currently saved syllabus
    $normLine      = fn(string $s): string => str_replace(["\r\n", "\r"], "\n", trim($s));
    $existingObjs  = json_decode((string)$syllabus['objectives'], true) ?: [];
    $existingComps = q_all("SELECT name, percent FROM grading_components WHERE syllabus_id = ? ORDER BY sort_order ASC, id ASC", [$syllabusId]);
    $normExisting  = array_map(fn($c) => [(string)$c['name'], (int)round((float)$c['percent'])], $existingComps);
    $noChanges     = !$hasNewFile
        && !empty($existingComps)
        && $normLine((string)$syllabus['overview']) === $normLine($overviewChk['value'])
        && $normLine((string)$syllabus['grading_policy']) === $normLine($policyChk['value'])
        && $existingObjs === $objectives
        && $normExisting === $components;

    if ($noChanges) {
        return 'No changes were detected. Please review and update your syllabus overview, objectives, grading policy, weights, or attachment before saving.';
    }

    $filePath = $syllabus['file_path'];
    $fileName = $syllabus['file_name'];
    $fileSize = $syllabus['file_size'];
    $mimeType = $syllabus['mime_type'];

    if ($hasNewFile) {
        $uploadRes = handle_secure_upload($_FILES['syllabus_file'], 'syllabus_types');
        if (!$uploadRes['ok']) {
            return $uploadRes['error'];
        }
        if ($filePath) {
            delete_stored_file((string)$filePath);
        }
        $filePath = $uploadRes['stored_name'];
        $fileName = $uploadRes['file_name'];
        $fileSize = $uploadRes['file_size'];
        $mimeType = $uploadRes['mime_type'];
    }

    // Never push unapproved edits live to students: editing a Published (or Returned) syllabus moves it to Draft for re-approval
    $nextStatus = 'draft';
    if ($wasPublished) {
        q(
            "UPDATE syllabi
             SET overview = ?, objectives = ?, grading_policy = ?,
                 file_path = ?, file_name = ?, file_size = ?, mime_type = ?,
                 status = 'draft',
                 chair_approved_by = NULL, chair_approved_at = NULL,
                 reviewed_by = NULL, reviewed_at = NULL, review_note = '',
                 updated_at = ?
             WHERE id = ?",
            [
                $overviewChk['value'],
                json_encode($objectives, JSON_UNESCAPED_UNICODE),
                $policyChk['value'],
                $filePath,
                $fileName,
                $fileSize,
                $mimeType,
                now_sql(),
                $syllabusId,
            ]
        );
    } else {
        q(
            "UPDATE syllabi
             SET overview = ?, objectives = ?, grading_policy = ?,
                 file_path = ?, file_name = ?, file_size = ?, mime_type = ?, status = ?, updated_at = ?
             WHERE id = ?",
            [
                $overviewChk['value'],
                json_encode($objectives, JSON_UNESCAPED_UNICODE),
                $policyChk['value'],
                $filePath,
                $fileName,
                $fileSize,
                $mimeType,
                $nextStatus,
                now_sql(),
                $syllabusId,
            ]
        );
    }

    q("DELETE FROM grading_components WHERE syllabus_id = ?", [$syllabusId]);
    foreach ($components as $idx => [$cName, $cPct]) {
        q(
            "INSERT INTO grading_components (syllabus_id, name, percent, sort_order) VALUES (?, ?, ?, ?)",
            [$syllabusId, $cName, $cPct, $idx + 1]
        );
    }

    if ($wasPublished) {
        refresh_course_notifications($courseId);
    }

    $baseNote = $noteChk['value'] !== '' ? $noteChk['value'] : 'Saved syllabus updates';
    $verNote  = $wasPublished ? ($baseNote . ' (reverted published syllabus to Draft for Chair & Dean re-approval)') : $baseNote;
    $ver      = record_syllabus_version($syllabusId, $verNote, (int)$user['id']);
    audit($wasPublished ? 'update_published_syllabus_reverted_draft' : 'update_syllabus', 'syllabus', $syllabusId, [
        'course_id'     => $courseId,
        'version'       => $ver,
        'was_published' => $wasPublished,
    ]);
    flash('ok', $wasPublished
        ? "Syllabus saved as v$ver and reverted to Draft (hidden from students). Submit for Chair & Dean re-approval before going live again."
        : "Syllabus saved as version v$ver."
    );
    redirect('3-syllabus/editor.php?course_id=' . $courseId);
}

/** Handles Submit for Chair Review and Withdraw/Unpublish back to Draft (Faculty only). */
function handle_approval_action(string $action, array $user, array $course, array $syllabus): never
{
    $courseId   = (int)$course['id'];
    $syllabusId = (int)$syllabus['id'];
    $status     = (string)$syllabus['status'];

    if ($action === 'submit_approval') {
        if (!in_array($status, ['draft', 'returned'], true)) {
            audit('syllabus_submit_blocked_invalid_status', 'syllabus', $syllabusId, ['course_id' => $courseId, 'status' => $status]);
            flash('error', 'Only Draft or Returned syllabi can be submitted for Department Chair review.');
            redirect('3-syllabus/editor.php?course_id=' . $courseId);
        }

        $pctSum    = (float)q_val("SELECT COALESCE(SUM(percent), 0) FROM grading_components WHERE syllabus_id = ?", [$syllabusId]);
        $savedObjs = json_decode((string)$syllabus['objectives'], true) ?: [];
        $unitCount = (int)q_val("SELECT COUNT(*) FROM units WHERE syllabus_id = ?", [$syllabusId]);
        if (trim((string)$syllabus['overview']) === '') {
            flash('error', 'Please write and save a Course Overview before submitting for Department Chair review.');
            redirect('3-syllabus/editor.php?course_id=' . $courseId);
        }
        if (!$savedObjs) {
            flash('error', 'Please add and save at least one Learning Objective before submitting for review.');
            redirect('3-syllabus/editor.php?course_id=' . $courseId);
        }
        if (abs(round($pctSum, 2) - 100.0) >= 0.01) {
            flash('error', 'Grading components must total 100% before submitting (currently ' . round($pctSum, 2) . '%).');
            redirect('3-syllabus/editor.php?course_id=' . $courseId);
        }
        if ($unitCount <= 0) {
            flash('error', 'Please add at least one Weekly Topic Unit before submitting for Department Chair review.');
            redirect('3-syllabus/editor.php?course_id=' . $courseId);
        }

        q(
            "UPDATE syllabi
             SET status = 'pending_chair',
                 submitted_by = ?, submitted_at = ?,
                 chair_approved_by = NULL, chair_approved_at = NULL,
                 reviewed_by = NULL, reviewed_at = NULL, review_note = '',
                 updated_at = ?
             WHERE id = ?",
            [(int)$user['id'], now_sql(), now_sql(), $syllabusId]
        );
        $ver = record_syllabus_version($syllabusId, 'Submitted for Department Chair review', (int)$user['id']);
        audit('submit_syllabus_approval', 'syllabus', $syllabusId, ['course_id' => $courseId, 'version' => $ver]);

        $progCode   = (string)($course['program_code'] ?? $course['program'] ?? '');
        $chairCount = notify_course_event(
            $courseId,
            'syllabus_submitted',
            'approval',
            'Syllabus awaiting Chair review: ' . $course['subject_code'],
            $user['name'] . ' submitted ' . $course['subject_code'] . ' (' . $course['section_code'] . ' · ' . $course['term_name'] . ') for review.',
            '3-syllabus/approvals.php',
            null,
            (int)$user['id']
        );
        flash('ok', 'Syllabus submitted for Department Chair review (v' . $ver . '). Editing is now locked during review. ' . ($chairCount > 0 ? 'Department Chair (' . $progCode . ') notified.' : ''));
        redirect('3-syllabus/editor.php?course_id=' . $courseId);
    }

    if ($action === 'withdraw_submission') {
        if (!syllabus_is_under_review($status)) {
            flash('error', 'Only syllabi currently under Chair or Dean review can be withdrawn.');
            redirect('3-syllabus/editor.php?course_id=' . $courseId);
        }
        q(
            "UPDATE syllabi
             SET status = 'draft', chair_approved_by = NULL, chair_approved_at = NULL, updated_at = ?
             WHERE id = ?",
            [now_sql(), $syllabusId]
        );
        refresh_course_notifications($courseId);
        record_syllabus_version($syllabusId, 'Withdrew submission back to draft', (int)$user['id']);
        audit('withdraw_syllabus', 'syllabus', $syllabusId, ['course_id' => $courseId, 'from_status' => $status]);
        flash('ok', 'Submission withdrawn. Syllabus is unlocked and back in Draft mode.');
        redirect('3-syllabus/editor.php?course_id=' . $courseId);
    }

    if ($action === 'unpublish_syllabus') {
        if ($status !== 'published') {
            flash('error', 'Only a Published syllabus can be unpublished back to Draft.');
            redirect('3-syllabus/editor.php?course_id=' . $courseId);
        }
        syllabus_revert_published_to_draft($syllabusId, $courseId);
        record_syllabus_version($syllabusId, 'Unpublished syllabus back to draft', (int)$user['id']);
        audit('unpublish_syllabus', 'syllabus', $syllabusId, ['course_id' => $courseId]);
        flash('ok', 'Syllabus unpublished and hidden from students. You may now edit and resubmit for Chair & Dean approval.');
        redirect('3-syllabus/editor.php?course_id=' . $courseId);
    }

    flash('error', 'That syllabus action is not allowed.');
    redirect('3-syllabus/editor.php?course_id=' . $courseId);
}

/** Handles adding or deleting a weekly topic unit. Returns error string on invalid input. */
function handle_unit_action(string $action, array $user, array $syllabus, int $courseId): ?string
{
    $syllabusId = (int)$syllabus['id'];
    $status     = (string)$syllabus['status'];

    if (syllabus_is_under_review($status)) {
        audit('syllabus_edit_blocked_under_review', 'syllabus', $syllabusId, ['course_id' => $courseId, 'status' => $status, 'action' => $action]);
        return 'Weekly units are locked while this syllabus is under Department Chair or Dean review. Withdraw your submission first to make changes.';
    }

    $wasPublished = ($status === 'published');
    if ($wasPublished && input('confirm_unpublish') !== '1') {
        audit('syllabus_edit_blocked_unconfirmed_published', 'syllabus', $syllabusId, ['course_id' => $courseId, 'action' => $action]);
        return 'This syllabus is currently Published. Confirm that you want to revert it to Draft (requiring Chair & Dean re-approval) before modifying weekly units.';
    }

    if ($action === 'add_unit') {
        $titleChk = validate_label_text(input('unit_title'), 'Unit title', 3, 160);
        $weekChk  = validate_int_range($_POST['week_number'] ?? '', 1, 20, 'Week number');
        if (!$weekChk['ok'])  return $weekChk['error'];
        if (!$titleChk['ok']) return $titleChk['error'];

        $maxOrder = (int)q_val("SELECT COALESCE(MAX(sort_order), 0) FROM units WHERE syllabus_id = ?", [$syllabusId]);
        q(
            "INSERT INTO units (syllabus_id, title, week_number, sort_order) VALUES (?, ?, ?, ?)",
            [$syllabusId, $titleChk['value'], $weekChk['value'], $maxOrder + 1]
        );
        if ($wasPublished) {
            syllabus_revert_published_to_draft($syllabusId, $courseId);
            record_syllabus_version($syllabusId, 'Added Week ' . $weekChk['value'] . ': ' . $titleChk['value'] . ' (reverted published syllabus to Draft for re-approval)', (int)$user['id']);
        } else {
            q("UPDATE syllabi SET updated_at = ? WHERE id = ?", [now_sql(), $syllabusId]);
        }
        audit('add_unit', 'syllabus', $syllabusId, ['week' => $weekChk['value'], 'title' => $titleChk['value'], 'was_published' => $wasPublished]);
        flash('ok', 'Added Week ' . $weekChk['value'] . ': ' . $titleChk['value'] . '.'
            . ($wasPublished ? ' Syllabus reverted to Draft (hidden from students) — resubmit for Chair & Dean re-approval.' : ''));
        redirect('3-syllabus/editor.php?course_id=' . $courseId . '#units-panel');
    }

    $unitId = parse_positive_id($_POST['unit_id'] ?? 0);
    if ($unitId > 0) {
        $unitRow = q_one("SELECT week_number, title FROM units WHERE id = ? AND syllabus_id = ?", [$unitId, $syllabusId]);
        q("DELETE FROM units WHERE id = ? AND syllabus_id = ?", [$unitId, $syllabusId]);
        if ($wasPublished) {
            syllabus_revert_published_to_draft($syllabusId, $courseId);
            $uLabel = $unitRow ? ('Week ' . (int)$unitRow['week_number'] . ': ' . $unitRow['title']) : ('unit #' . $unitId);
            record_syllabus_version($syllabusId, 'Deleted ' . $uLabel . ' (reverted published syllabus to Draft for re-approval)', (int)$user['id']);
        } else {
            q("UPDATE syllabi SET updated_at = ? WHERE id = ?", [now_sql(), $syllabusId]);
        }
        audit('delete_unit', 'unit', $unitId, ['syllabus_id' => $syllabusId, 'was_published' => $wasPublished]);
        flash('ok', 'Weekly unit deleted. Any attached materials remain safely under this course.'
            . ($wasPublished ? ' Syllabus reverted to Draft (hidden from students) — resubmit for Chair & Dean re-approval.' : ''));
    }
    redirect('3-syllabus/editor.php?course_id=' . $courseId . '#units-panel');
}

// ---------- Dispatch POST Action ----------
$postedAction = '';
if (is_post()) {
    verify_csrf();
    $postedAction = input('action');

    switch ($postedAction) {
        case 'reorder_units':
            handle_reorder_units($syllabus, $courseId);
        case 'copy_syllabus':
            handle_copy_syllabus($user, $course, $syllabus);
        case 'save_syllabus':
            $error = handle_save_syllabus($user, $course, $syllabus);
            break;
        case 'remove_file':
            if (syllabus_is_under_review((string)$syllabus['status'])) {
                audit('syllabus_edit_blocked_under_review', 'syllabus', $syllabusId, ['course_id' => $courseId, 'status' => $syllabus['status'], 'action' => 'remove_file']);
                flash('error', 'Cannot remove the syllabus file while this syllabus is under review. Withdraw your submission first.');
                redirect('3-syllabus/editor.php?course_id=' . $courseId);
            }
            $wasPublished = ((string)$syllabus['status'] === 'published');
            if ($wasPublished && input('confirm_unpublish') !== '1') {
                audit('syllabus_edit_blocked_unconfirmed_published', 'syllabus', $syllabusId, ['course_id' => $courseId, 'action' => 'remove_file']);
                flash('error', 'This syllabus is Published. Please confirm reverting to Draft before removing its attached file.');
                redirect('3-syllabus/editor.php?course_id=' . $courseId);
            }
            if ($syllabus['file_path']) {
                delete_stored_file((string)$syllabus['file_path']);
                q("UPDATE syllabi SET file_path = NULL, file_name = NULL, file_size = NULL, mime_type = NULL, updated_at = ? WHERE id = ?", [now_sql(), $syllabusId]);
                if ($wasPublished) {
                    syllabus_revert_published_to_draft($syllabusId, $courseId);
                }
                record_syllabus_version(
                    $syllabusId,
                    'Removed syllabus document attachment' . ($wasPublished ? ' (reverted published syllabus to Draft for re-approval)' : ''),
                    (int)$user['id']
                );
                audit('remove_syllabus_file', 'syllabus', $syllabusId, ['course_id' => $courseId, 'was_published' => $wasPublished]);
                flash('ok', 'Syllabus attachment removed.' . ($wasPublished ? ' Syllabus reverted to Draft (hidden from students) — resubmit for Chair & Dean re-approval.' : ''));
            }
            redirect('3-syllabus/editor.php?course_id=' . $courseId);
        case 'submit_approval':
        case 'withdraw_submission':
        case 'unpublish_syllabus':
            handle_approval_action($postedAction, $user, $course, $syllabus);
        case 'add_unit':
        case 'delete_unit':
            $error = handle_unit_action($postedAction, $user, $syllabus, $courseId);
            break;
    }
}

// ---------- Prepare Form Values (preserve unsaved edits if save_syllabus failed validation) ----------
$formOverview   = ($postedAction === 'save_syllabus' && $error !== null) ? (string)($_POST['overview'] ?? '') : (string)$syllabus['overview'];
$formPolicy     = ($postedAction === 'save_syllabus' && $error !== null) ? (string)($_POST['grading_policy'] ?? '') : (string)$syllabus['grading_policy'];
$formChangeNote = ($postedAction === 'save_syllabus' && $error !== null) ? (string)($_POST['change_note'] ?? '') : '';

if ($postedAction === 'save_syllabus' && $error !== null && is_array($_POST['objectives'] ?? null)) {
    $objectives = array_values(array_map('strval', $_POST['objectives']));
    if (!$objectives) $objectives = [''];
} else {
    $objectives = json_decode((string)$syllabus['objectives'], true);
    if (!is_array($objectives) || !$objectives) {
        $objectives = [''];
    }
}

if ($postedAction === 'save_syllabus' && $error !== null && is_array($_POST['grade_name'] ?? null)) {
    $components = [];
    $gNames     = $_POST['grade_name'] ?? [];
    $gPcts      = $_POST['grade_percent'] ?? [];
    $cnt        = max(count($gNames), count($gPcts));
    for ($i = 0; $i < $cnt; $i++) {
        $components[] = [
            'name'    => (string)($gNames[$i] ?? ''),
            'percent' => (string)($gPcts[$i] ?? ''),
        ];
    }
} else {
    $components = q_all("SELECT * FROM grading_components WHERE syllabus_id = ? ORDER BY sort_order ASC, id ASC", [$syllabusId]);
    if (!$components) {
        $components = [
            ['name' => 'Quizzes & Classwork', 'percent' => 30],
            ['name' => 'Laboratory / Projects', 'percent' => 30],
            ['name' => 'Major Examinations', 'percent' => 40],
        ];
    }
}

$units = q_all(
    "SELECT u.*, (SELECT COUNT(*) FROM resources r WHERE r.unit_id = u.id AND r.status = 'active') AS resource_count
     FROM units u
     WHERE u.syllabus_id = ?
     ORDER BY u.sort_order ASC, u.week_number ASC, u.id ASC",
    [$syllabusId]
);
$nextWeek     = count($units) > 0 ? ((int)max(array_column($units, 'week_number')) + 1) : 1;
$versionCount = (int)q_val("SELECT COUNT(*) FROM syllabus_versions WHERE syllabus_id = ?", [$syllabusId]);
$reviewerRow  = !empty($syllabus['reviewed_by']) ? q_one("SELECT name, role FROM users WHERE id = ?", [(int)$syllabus['reviewed_by']]) : null;
$reviewerName = $reviewerRow ? (string)$reviewerRow['name'] : '';
$reviewerRole = $reviewerRow ? (ROLE_LABELS[$reviewerRow['role']] ?? ucfirst((string)$reviewerRow['role'])) : 'Reviewer';
$chairName    = !empty($syllabus['chair_approved_by']) ? (string)q_val("SELECT name FROM users WHERE id = ?", [(int)$syllabus['chair_approved_by']]) : '';

// Candidate syllabi from previous / other terms for "Copy from Previous Term"
$copySources = q_all(
    "SELECT c.id, c.section_code, s.code AS subject_code, s.title AS subject_title, t.name AS term_name,
            sy.status, (c.subject_id = ?) AS same_subject
     FROM courses c
     JOIN syllabi sy ON sy.course_id = c.id
     JOIN subjects s ON s.id = c.subject_id
     JOIN terms t ON t.id = c.term_id
     WHERE c.id <> ? AND trim(sy.overview) <> ''
       AND (c.instructor_id = ? OR (c.subject_id = ? AND sy.status = 'published'))
     ORDER BY same_subject DESC, t.start_date DESC, s.code ASC",
    [(int)$course['subject_id'], $courseId, (int)$user['id'], (int)$course['subject_id']]
);

$copyOpts = ['' => 'Select a previous-term syllabus to copy...'];
foreach ($copySources as $cs) {
    $prefix = (int)$cs['same_subject'] === 1 ? '★ Same Subject · ' : '';
    $copyOpts[$cs['id']] = $prefix . "{$cs['subject_code']} ({$cs['section_code']}) — {$cs['term_name']} [" . ucfirst(str_replace('_', ' ', (string)$cs['status'])) . "]";
}

$status         = (string)$syllabus['status'];
$isLockedReview = syllabus_is_under_review($status);
$isPublished    = ($status === 'published');
$pillText       = match ($status) {
    'published'     => 'Published — Approved by Chair & Dean · Visible to Students (v' . (int)$syllabus['current_version'] . ')',
    'pending_dean'  => 'Locked for Dean Final Approval · Hidden from Students',
    'pending_chair' => 'Locked for Department Chair Review · Hidden from Students',
    'returned'      => 'Returned for Revision — Hidden from Students',
    default         => 'Draft — Hidden from Students until Chair & Dean Approval',
};

$heroActions = '<a class="btn btn-ghost-light" href="' . url('3-syllabus/versions.php?course_id=' . $courseId) . '">' . icon('history') . ' Versions (' . $versionCount . ')</a>'
    . '<a class="btn btn-ghost-light" href="' . url('3-syllabus/view.php?course_id=' . $courseId) . '">' . icon('eye') . ' Preview</a>'
    . '<a class="btn btn-gold" href="' . url('4-resources/upload.php?course_id=' . $courseId) . '">' . icon('upload') . ' Upload Material</a>';

page_header('Syllabus Editor · ' . $course['subject_code']);
page_hero(
    $course['subject_code'],
    $course['subject_title'],
    $course['term_name'] . ' · Section ' . $course['section_code'] . ' · Instructor: ' . $course['instructor_name'],
    $heroActions,
    '<div class="term-pill">' . e($pillText) . '</div>'
);
?>
<div class="wrap">
  <?php if ($error): ?>
    <div class="notice bad" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <?php if ($status === 'returned' && $syllabus['review_note'] !== ''): ?>
    <div class="notice bad" role="alert">
      <strong>Returned by <?= e($reviewerRole) ?><?= $reviewerName ? ' (' . e($reviewerName) . ')' : '' ?>:</strong>
      <?= e($syllabus['review_note']) ?>
    </div>
  <?php elseif ($status === 'pending_chair'): ?>
    <div class="notice info" role="status">
      <strong>Editing Locked — Under Department Chair Review:</strong> You cannot modify content, weekly units, files, or copy from a previous term while the Chairperson is reviewing this syllabus. To make changes, click <b>Withdraw Submission</b> below first.
    </div>
  <?php elseif ($status === 'pending_dean'): ?>
    <div class="notice info" role="status">
      <strong>Editing Locked — Under Dean Final Review<?= $chairName !== '' ? ' (Endorsed by Chair ' . e($chairName) . ')' : '' ?>:</strong> You cannot edit or copy this syllabus while it awaits final Dean approval. To revise it, click <b>Withdraw Submission</b> below (it will return to Draft and require re-review).
    </div>
  <?php elseif ($isPublished): ?>
    <?php if ($reviewerName !== ''): ?>
      <div class="notice ok">
        <strong>Approved &amp; Published</strong> by <?= e($reviewerRole . ' ' . $reviewerName) ?><?= $chairName !== '' ? ' (endorsed by Chair ' . e($chairName) . ')' : '' ?> on <span class="num"><?= e(fmt_datetime($syllabus['reviewed_at'])) ?></span><?= $syllabus['review_note'] !== '' ? ' — "' . e($syllabus['review_note']) . '"' : '' ?>.
      </div>
    <?php endif; ?>
    <div class="notice info" role="status">
      <strong>Published Protection Active:</strong> Students currently see this approved syllabus. Saving edits, adding/deleting units, removing the attached file, or copying from a previous term will <b>unpublish it back to Draft</b> (hiding unapproved changes from students) and require <b>Chairperson &amp; Dean re-approval</b> before going live again.
    </div>
  <?php endif; ?>

  <!-- Approval Workflow & Copy-from-Last-Semester Bar -->
  <section class="panel">
    <div class="panel-head">
      <div>
        <h2>Approval Status &amp; Publishing Workflow</h2>
        <p>Current version <b class="num">v<?= (int)$syllabus['current_version'] ?></b> · Updated <span class="num"><?= e(fmt_datetime($syllabus['updated_at'])) ?></span>. Flow: <b>Draft &rarr; Dept. Chair Review &rarr; Dean Final Approval &rarr; Published</b>.</p>
      </div>
      <div class="panel-tools">
        <?= status_chip($status) ?>

        <?php if ($status === 'draft' || $status === 'returned'): ?>
          <form method="post" class="inline"
                data-confirm-modal="Submit this syllabus to your Department Chair (<?= e($course['program_code'] ?: $course['program']) ?>) for review? After Chair approval it goes to the Dean for final publishing."
                data-confirm-title="Submit for Chair Review"
                data-confirm-ok="Submit for Review">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="submit_approval">
            <input type="hidden" name="course_id" value="<?= $courseId ?>">
            <button class="btn btn-red" type="submit"><?= icon('check-circle') ?> Submit for Chair Review</button>
          </form>
        <?php elseif ($status === 'pending_chair' || $status === 'pending_dean'): ?>
          <form method="post" class="inline"
                data-confirm-modal="Withdraw your submission back to Draft so you can revise it? It will need to be reviewed again after resubmitting."
                data-confirm-title="Withdraw Submission"
                data-confirm-ok="Withdraw to Draft">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="withdraw_submission">
            <input type="hidden" name="course_id" value="<?= $courseId ?>">
            <button class="btn btn-ghost" type="submit">Withdraw Submission</button>
          </form>
        <?php elseif ($status === 'published'): ?>
          <form method="post" class="inline"
                data-confirm-modal="Unpublish this syllabus back to Draft? Students will not see the syllabus or its notifications until approved again by Chair and Dean."
                data-confirm-title="Unpublish Syllabus"
                data-confirm-ok="Unpublish to Draft">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="unpublish_syllabus">
            <input type="hidden" name="course_id" value="<?= $courseId ?>">
            <button class="btn btn-ghost" type="submit">Unpublish to Draft</button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($copySources): ?>
      <div class="panel-body" style="padding-top:14px;padding-bottom:14px;background:var(--surface-2)">
        <?php if ($isLockedReview): ?>
          <p class="muted" style="margin:0;font-size:13px">
            <?= icon('copy') ?> <b>Copy from Previous Term</b> is locked while this syllabus is under <?= $status === 'pending_dean' ? 'Dean' : 'Department Chair' ?> review. Withdraw your submission first if you want to replace its contents.
          </p>
        <?php else: ?>
          <?php
            $copyModalMsg = $isPublished
                ? 'WARNING: This syllabus is currently PUBLISHED and visible to students. Copying from a previous term will OVERWRITE the current live syllabus, unpublish it (hiding it and its course alerts from students), and revert its status to Draft — requiring Chairperson and Dean re-approval before students can see it again. Continue?'
                : 'Copy the overview, learning objectives, grading breakdown, and weekly units from the selected previous-term syllabus? Your current draft will be replaced (older copies stay saved in Version History).';
            $copyModalTitle = $isPublished ? 'Overwrite Published Syllabus & Revert to Draft?' : "Copy Previous Semester's Syllabus";
            $copyModalOk    = $isPublished ? 'Overwrite & Revert to Draft' : 'Copy Syllabus';
          ?>
          <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center"
                data-confirm-modal="<?= e($copyModalMsg) ?>"
                data-confirm-title="<?= e($copyModalTitle) ?>"
                data-confirm-ok="<?= e($copyModalOk) ?>"<?= $isPublished ? ' data-confirm-field="confirm_unpublish"' : '' ?>>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="copy_syllabus">
            <input type="hidden" name="course_id" value="<?= $courseId ?>">
            <?php if ($isPublished): ?>
              <input type="hidden" name="confirm_unpublish" value="0">
            <?php endif; ?>
            <label for="source_course_id" style="font-size:13px;font-weight:700;display:inline-flex;align-items:center;gap:6px;white-space:nowrap">
              <?= icon('copy') ?> Copy from Previous Term:
            </label>
            <select id="source_course_id" name="source_course_id" required style="flex:1 1 280px;height:38px;border:1px solid var(--line-strong);border-radius:12px;padding:0 12px;background:var(--surface)">
              <?= select_options($copyOpts, '') ?>
            </select>
            <button class="btn <?= $isPublished ? 'btn-danger-ghost' : 'btn-gold' ?> btn-sm" type="submit">
              <?= icon('copy') ?> <?= $isPublished ? 'Copy & Revert to Draft' : 'Copy Into Draft' ?>
            </button>
          </form>
          <?php if ($isPublished): ?>
            <p class="muted" style="margin:8px 0 0;font-size:12px">
              Copying over a Published syllabus requires confirmation and reverts it to Draft for Chairperson &amp; Dean re-approval.
            </p>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </section>

  <div class="two-col">
    <!-- Left Column: Main Syllabus Form -->
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Syllabus Details &amp; Grading Breakdown</h2>
          <p>
            <?php if ($isLockedReview): ?>
              Read-only while awaiting <?= $status === 'pending_dean' ? 'Dean' : 'Department Chair' ?> review.
            <?php elseif ($isPublished): ?>
              Saving edits creates a new version and reverts status to Draft for Chair &amp; Dean re-approval.
            <?php else: ?>
              Every save creates a numbered version snapshot you can view or restore later.
            <?php endif; ?>
          </p>
        </div>
      </div>
      <div class="panel-body">
        <form method="post" enctype="multipart/form-data" id="syllabus-main-form"<?php if ($isPublished): ?>
              data-confirm-modal="This syllabus is currently PUBLISHED and visible to students. Saving changes will unpublish it, revert its status to Draft (hiding unapproved edits from students), and require Chairperson and Dean re-approval before going live again. Continue?"
              data-confirm-title="Save Changes & Revert to Draft?"
              data-confirm-ok="Save & Revert to Draft"
              data-confirm-field="confirm_unpublish"<?php endif; ?>>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save_syllabus">
          <input type="hidden" name="course_id" value="<?= $courseId ?>">
          <?php if ($isPublished): ?>
            <input type="hidden" name="confirm_unpublish" value="0">
          <?php endif; ?>

          <fieldset<?= $isLockedReview ? ' disabled' : '' ?> style="border:0;padding:0;margin:0<?= $isLockedReview ? ';opacity:.78' : '' ?>">
          <div class="field">
            <label for="overview">Course Overview</label>
            <textarea id="overview" name="overview" rows="4" placeholder="Describe the course scope, focus, and expectations..." required><?= e($formOverview) ?></textarea>
          </div>

          <div class="field" style="margin-top:18px">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <label>Learning Objectives</label>
              <?php if (!$isLockedReview): ?>
                <button type="button" class="btn btn-ghost btn-sm" id="add-objective-btn"><?= icon('plus') ?> Add Objective</button>
              <?php endif; ?>
            </div>
            <div class="dyn-list" id="objectives-list">
              <?php foreach ($objectives as $idx => $objText): ?>
                <div class="dyn-row">
                  <input type="text" name="objectives[]" value="<?= e($objText) ?>" placeholder="Learning outcome #<?= $idx + 1 ?>" aria-label="Learning objective">
                  <?php if (!$isLockedReview): ?>
                    <button type="button" class="btn btn-ghost btn-sm" data-remove-row>Remove</button>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="field" style="margin-top:18px">
            <label for="grading_policy">Grading Policy Notes</label>
            <textarea id="grading_policy" name="grading_policy" rows="3" placeholder="Explain passing marks, late submission rules, makeup exam rules, etc."><?= e($formPolicy) ?></textarea>
          </div>

          <div class="field" style="margin-top:18px">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <label>Grading Components (Must Total 100%)</label>
              <?php if (!$isLockedReview): ?>
                <button type="button" class="btn btn-ghost btn-sm" id="add-grade-btn"><?= icon('plus') ?> Add Component</button>
              <?php endif; ?>
            </div>
            <div class="dyn-list" id="grading-list">
              <?php foreach ($components as $comp): ?>
                <div class="dyn-row">
                  <input type="text" name="grade_name[]" minlength="2" maxlength="80" value="<?= e($comp['name']) ?>" placeholder="Component name" aria-label="Grading component name" required>
                  <input type="number" name="grade_percent[]" class="pct-input" inputmode="numeric" data-digits-only value="<?= e((string)(is_numeric($comp['percent']) ? (int)$comp['percent'] : $comp['percent'])) ?>" min="1" max="100" maxlength="3" step="1" placeholder="%" aria-label="Percentage" required>
                  <?php if (!$isLockedReview): ?>
                    <button type="button" class="btn btn-ghost btn-sm" data-remove-row>Remove</button>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>

            <div class="total-meter" id="grading-total-meter">
              <span>Total Weight</span>
              <span class="num" id="grading-total-val">100%</span>
            </div>
            <div class="bar" style="margin-top:8px"><i id="grading-total-bar" style="width:100%"></i></div>
          </div>

          <div class="field" style="margin-top:20px">
            <label for="syllabus_file">Syllabus Document Attachment (Optional · PDF or DOCX, max 20 MB)</label>
            <?php if (!$isLockedReview): ?>
              <input id="syllabus_file" name="syllabus_file" type="file" accept=".pdf,.docx">
            <?php endif; ?>
            <?php if (!empty($syllabus['file_path'])): ?>
              <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-top:8px;padding:10px 12px;border-radius:12px;background:var(--surface-2);border:1px solid var(--line)">
                <div style="display:flex;align-items:center;gap:8px">
                  <?= file_type_badge('file', $syllabus['file_name']) ?>
                  <span style="font-weight:700"><?= e($syllabus['file_name']) ?></span>
                  <span class="muted num">(<?= e(format_bytes((int)$syllabus['file_size'])) ?>)</span>
                </div>
                <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/download.php?course_id=' . $courseId) ?>"><?= icon('download') ?> Download</a>
              </div>
            <?php elseif ($isLockedReview): ?>
              <p class="muted" style="margin:6px 0 0;font-size:12.5px">No attachment uploaded.</p>
            <?php endif; ?>
          </div>

          <?php if (!$isLockedReview): ?>
            <div class="field" style="margin-top:16px">
              <label for="change_note">Version Change Note (Optional)</label>
              <input id="change_note" name="change_note" type="text" value="<?= e($formChangeNote) ?>" placeholder="e.g., Updated lab weights and added Week 5 transaction topics">
            </div>

            <div class="form-actions">
              <button class="btn btn-red" type="submit"><?= icon('check') ?> <?= $isPublished ? 'Save & Revert to Draft' : 'Save New Version' ?></button>
            </div>
          <?php endif; ?>
          </fieldset>
        </form>

        <?php if (!empty($syllabus['file_path']) && !$isLockedReview): ?>
          <form method="post" style="margin-top:10px;text-align:right"
                data-confirm-modal="<?= e($isPublished
                    ? "Remove the attached syllabus document '" . $syllabus['file_name'] . "'? Because this syllabus is currently Published, removing the file will also revert it to Draft (hiding it from students) until Chairperson and Dean re-approve."
                    : "Remove the attached syllabus document '" . $syllabus['file_name'] . "'?") ?>"
                data-confirm-title="<?= $isPublished ? 'Remove File & Revert to Draft?' : 'Remove Syllabus File' ?>"
                data-confirm-ok="<?= $isPublished ? 'Remove & Revert to Draft' : 'Remove File' ?>"<?= $isPublished ? ' data-confirm-field="confirm_unpublish"' : '' ?>>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="remove_file">
            <input type="hidden" name="course_id" value="<?= $courseId ?>">
            <?php if ($isPublished): ?>
              <input type="hidden" name="confirm_unpublish" value="0">
            <?php endif; ?>
            <button class="btn btn-danger-ghost btn-sm" type="submit"><?= icon('trash') ?> Remove Attached File</button>
          </form>
        <?php endif; ?>
      </div>
    </section>

    <!-- Right Column: Weekly Units -->
    <section class="panel" id="units-panel">
      <div class="panel-head">
        <div>
          <h2>Weekly Units (<span class="num"><?= count($units) ?></span>)</h2>
          <p>
            <?php if ($isLockedReview): ?>
              Locked while this syllabus is under <?= $status === 'pending_dean' ? 'Dean' : 'Department Chair' ?> review.
            <?php elseif ($isPublished): ?>
              Adding or deleting units reverts to Draft for re-approval. Click <b>Unpublish to Draft</b> above to drag-reorder.
            <?php else: ?>
              Drag rows or use arrows to reorder; order saves automatically.
            <?php endif; ?>
          </p>
        </div>
      </div>
      <div class="panel-body">
        <?php $canLiveReorder = (!$isLockedReview && !$isPublished); ?>
        <?php if (!$units): ?>
          <p class="muted" style="margin:0 0 16px">No weekly units yet.<?= $isLockedReview ? '' : ' Add Week 1 below.' ?></p>
        <?php else: ?>
          <ul class="unit-list" id="sortable-units"<?php if ($canLiveReorder): ?>
              data-reorder-url="<?= e(url('3-syllabus/editor.php?course_id=' . $courseId)) ?>"
              data-csrf="<?= e(csrf_token()) ?>"<?php endif; ?>>
            <?php foreach ($units as $u): ?>
              <li class="unit-item" draggable="<?= $canLiveReorder ? 'true' : 'false' ?>" data-unit-id="<?= (int)$u['id'] ?>">
                <?php if ($canLiveReorder): ?>
                  <span class="drag-handle" title="Drag to reorder"><?= icon('grip') ?></span>
                <?php endif; ?>
                <span class="week-pill">Wk <?= (int)$u['week_number'] ?></span>
                <div class="unit-info">
                  <b><?= e($u['title']) ?></b>
                  <small><?= (int)$u['resource_count'] ?> linked material(s)</small>
                </div>
                <?php if (!$isLockedReview): ?>
                  <div style="display:flex;gap:4px">
                    <?php if ($canLiveReorder): ?>
                      <button type="button" class="icon-btn" data-move-up title="Move up" aria-label="Move unit up"><?= icon('up') ?></button>
                      <button type="button" class="icon-btn" data-move-down title="Move down" aria-label="Move unit down"><?= icon('down') ?></button>
                    <?php endif; ?>
                    <form method="post" class="inline"
                          data-confirm-modal="<?= e($isPublished
                              ? 'Delete Week ' . (int)$u['week_number'] . ': ' . $u['title'] . '? Because this syllabus is currently Published, deleting a unit will revert it to Draft (hiding it from students) until Chairperson and Dean re-approve. Linked learning resources remain safely under this course.'
                              : 'Delete Week ' . (int)$u['week_number'] . ': ' . $u['title'] . '? Linked learning resources will remain in the course as general materials.') ?>"
                          data-confirm-title="<?= $isPublished ? 'Delete Unit & Revert to Draft?' : 'Delete Weekly Unit' ?>"
                          data-confirm-ok="<?= $isPublished ? 'Delete & Revert to Draft' : 'Delete Unit' ?>"<?= $isPublished ? ' data-confirm-field="confirm_unpublish"' : '' ?>>
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete_unit">
                      <input type="hidden" name="course_id" value="<?= $courseId ?>">
                      <input type="hidden" name="unit_id" value="<?= (int)$u['id'] ?>">
                      <?php if ($isPublished): ?>
                        <input type="hidden" name="confirm_unpublish" value="0">
                      <?php endif; ?>
                      <button type="submit" class="icon-btn" title="Delete unit" aria-label="Delete unit"><?= icon('trash') ?></button>
                    </form>
                  </div>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>

        <?php if (!$isLockedReview): ?>
          <hr style="border:0;border-top:1px solid var(--line);margin:20px 0">

          <h3 style="margin:0 0 12px;font-size:15px">Add Weekly Unit</h3>
          <form method="post"<?php if ($isPublished): ?>
                data-confirm-modal="This syllabus is currently PUBLISHED. Adding a weekly unit will unpublish it and revert its status to Draft (hiding unapproved edits from students) until Chairperson and Dean re-approve. Continue?"
                data-confirm-title="Add Unit & Revert to Draft?"
                data-confirm-ok="Add & Revert to Draft"
                data-confirm-field="confirm_unpublish"<?php endif; ?>>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_unit">
            <input type="hidden" name="course_id" value="<?= $courseId ?>">
            <?php if ($isPublished): ?>
              <input type="hidden" name="confirm_unpublish" value="0">
            <?php endif; ?>

            <div class="form-grid" style="grid-template-columns:100px 1fr">
              <div class="field">
                <label for="week_number">Week # (1–20)</label>
                <input id="week_number" name="week_number" type="number" inputmode="numeric" data-digits-only min="1" max="20" step="1" value="<?= min(20, $nextWeek) ?>" required>
              </div>
              <div class="field">
                <label for="unit_title">Unit Title</label>
                <input id="unit_title" name="unit_title" type="text" placeholder="e.g., Indexing & Query Optimization" required>
              </div>
            </div>
            <div class="form-actions">
              <button class="btn btn-red btn-sm" type="submit"><?= icon('plus') ?> <?= $isPublished ? 'Add Unit & Revert to Draft' : 'Add Unit' ?></button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    </section>
  </div>
</div>
<?php
page_footer();
