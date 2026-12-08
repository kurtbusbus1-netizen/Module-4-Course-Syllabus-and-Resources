<?php
// What this file does: Handles the two-step syllabus approval queue (Chair endorses to Dean -> Dean gives final approval & publishes).
// Who can use it: Department Chair (own department only) and Dean (all departments). Admins cannot approve or publish.
// What it uses: shared/bootstrap.php, validate_text(), refresh_course_notifications(), and syllabi table.
require __DIR__ . '/../shared/bootstrap.php';

$reviewer      = require_role('chair', 'dean');
$isChair       = ($reviewer['role'] === 'chair');
$isDean        = ($reviewer['role'] === 'dean');
$chairProgId   = (int)($reviewer['program_id'] ?? 0);
$chairProgCode = (string)($reviewer['program_code'] ?? '');

if ($isChair && $chairProgId <= 0) {
    render_error(403, 'Program not assigned', 'Your Department Chair account does not have a Program assigned yet. Ask an administrator to assign your program (e.g., BSCS or BSIT).');
}

if (is_post()) {
    verify_csrf();
    $action     = input('action');
    $syllabusId = parse_positive_id($_POST['syllabus_id'] ?? 0);
    $returnTo   = input('return_to');
    $noteCheck  = validate_text(input('review_note'), 'Review note', $action === 'return', 500);
    $reviewNote = $noteCheck['value'];

    $syl = $syllabusId > 0 ? q_one(
        "SELECT sy.*, c.id AS course_id, c.instructor_id, c.program_id, c.section_code,
                p.code AS program_code,
                s.code AS subject_code, s.title AS subject_title, s.department AS subject_department,
                t.name AS term_name
         FROM syllabi sy
         JOIN courses c ON c.id = sy.course_id
         LEFT JOIN programs p ON p.id = c.program_id
         JOIN subjects s ON s.id = c.subject_id
         JOIN terms t ON t.id = c.term_id
         WHERE sy.id = ?",
        [$syllabusId]
    ) : null;

    if (!$syl) {
        flash('error', 'Syllabus record not found.');
        redirect('3-syllabus/approvals.php');
    }

    $courseId   = (int)$syl['course_id'];
    $redirectTo = $returnTo === 'view' ? '3-syllabus/view.php?course_id=' . $courseId : '3-syllabus/approvals.php';

    // Program boundary check for Chairs: strictly limited to courses in their own program
    if ($isChair && (int)($syl['program_id'] ?? 0) !== $chairProgId) {
        audit('access_denied', 'syllabus_approval_program', $syllabusId, [
            'course_id'    => $courseId,
            'chair_prog'   => $chairProgCode,
            'course_prog'  => $syl['program_code'] ?? '',
        ]);
        render_error(403, 'Access denied', 'You can only review syllabi for courses in your own program (' . $chairProgCode . ').');
    }

    // No self-approval rule at EVERY review step: reviewer cannot be submitter, instructor, or prior step approver
    if (in_array($action, ['approve', 'return'], true)) {
        $reviewerId   = (int)$reviewer['id'];
        $submitterId  = (int)($syl['submitted_by'] ?? 0);
        $instructorId = (int)($syl['instructor_id'] ?? 0);
        $chairAppId   = (int)($syl['chair_approved_by'] ?? 0);

        $isSelf = ($submitterId === $reviewerId)
            || ($instructorId === $reviewerId)
            || ($isDean && $chairAppId === $reviewerId);

        if ($isSelf) {
            audit('self_approval_blocked', 'syllabus', $syllabusId, [
                'course_id' => $courseId,
                'role'      => $reviewer['role'],
                'action'    => $action,
            ]);
            flash('error', 'You cannot approve or return a syllabus that you submitted or previously approved yourself.');
            redirect($redirectTo);
        }
    }

    if (!$noteCheck['ok'] && in_array($action, ['approve', 'return'], true)) {
        flash('error', $noteCheck['error']);
        redirect($redirectTo);
    }

    // ---------- APPROVE ----------
    if ($action === 'approve') {
        $pctSum = (float)q_val("SELECT COALESCE(SUM(percent), 0) FROM grading_components WHERE syllabus_id = ?", [$syllabusId]);
        if (trim((string)$syl['overview']) === '' || abs(round($pctSum, 2) - 100.0) >= 0.01) {
            flash('error', 'Cannot approve: syllabus must have an overview and grading components totaling exactly 100%.');
            redirect($redirectTo);
        }

        if ($isChair) {
            if ($syl['status'] !== 'pending_chair') {
                flash('error', 'Only syllabi waiting for Chair review can be endorsed to the Dean.');
                redirect($redirectTo);
            }
            $note = $reviewNote !== '' ? $reviewNote : 'Endorsed by Department Chair ' . $reviewer['name'] . ' for Dean approval.';
            q(
                "UPDATE syllabi
                 SET status = 'pending_dean', chair_approved_by = ?, chair_approved_at = ?, review_note = ?, updated_at = ?
                 WHERE id = ?",
                [(int)$reviewer['id'], now_sql(), $note, now_sql(), $syllabusId]
            );
            record_syllabus_version(
                $syllabusId,
                'Endorsed by Department Chair ' . $reviewer['name'] . ' — forwarded to Dean' . ($reviewNote !== '' ? ': ' . $reviewNote : ''),
                (int)$reviewer['id']
            );
            audit('chair_approve_syllabus', 'syllabus', $syllabusId, [
                'course_id' => $courseId,
                'program'   => $chairProgCode,
                'note'      => $note,
            ]);

            // Notify assigned Faculty + Dean via central recipient helper (students still do NOT see it until Dean approves!)
            notify_course_event(
                $courseId,
                'syllabus_endorsed_faculty',
                'approval',
                'Chair Endorsed: ' . $syl['subject_code'],
                'Department Chair ' . $reviewer['name'] . ' approved your ' . $syl['subject_code'] . ' syllabus and forwarded it to the Dean for final approval.',
                '3-syllabus/view.php?course_id=' . $courseId,
                null,
                (int)$reviewer['id']
            );
            $deanCount = notify_course_event(
                $courseId,
                'syllabus_pending_dean',
                'approval',
                'Syllabus awaiting Dean approval: ' . $syl['subject_code'],
                'Dept. Chair ' . $reviewer['name'] . ' endorsed ' . $syl['subject_code'] . ' (' . $syl['section_code'] . ') for final publishing.',
                '3-syllabus/approvals.php',
                null,
                (int)$reviewer['id']
            );
            refresh_course_notifications($courseId);

            flash('ok', $syl['subject_code'] . ' endorsed by Chair and forwarded to the Dean for final approval.' . ($deanCount > 0 ? ' Dean notified.' : ''));
            redirect($redirectTo);
        }

        // Dean final approval -> PUBLISHED
        if ($syl['status'] !== 'pending_dean') {
            flash('error', 'Only Chair-endorsed syllabi waiting for Dean approval can be published.');
            redirect($redirectTo);
        }
        $note = $reviewNote !== '' ? $reviewNote : 'Approved and published by Dean ' . $reviewer['name'] . '.';
        q(
            "UPDATE syllabi
             SET status = 'published', reviewed_by = ?, reviewed_at = ?, review_note = ?, updated_at = ?
             WHERE id = ?",
            [(int)$reviewer['id'], now_sql(), $note, now_sql(), $syllabusId]
        );
        record_syllabus_version(
            $syllabusId,
            'Final approval & published by Dean ' . $reviewer['name'] . ($reviewNote !== '' ? ': ' . $reviewNote : ''),
            (int)$reviewer['id']
        );
        audit('dean_approve_syllabus', 'syllabus', $syllabusId, [
            'course_id' => $courseId,
            'program'   => $syl['program_code'] ?? '',
            'note'      => $note,
        ]);

        notify_course_event(
            $courseId,
            'syllabus_published_faculty',
            'syllabus',
            'Syllabus Published: ' . $syl['subject_code'],
            'Dean ' . $reviewer['name'] . ' gave final approval and published your syllabus for ' . $syl['subject_code'] . ' (' . $syl['section_code'] . ').',
            '3-syllabus/view.php?course_id=' . $courseId,
            null,
            (int)$reviewer['id']
        );
        notify_course_event(
            $courseId,
            'syllabus_published_chair',
            'syllabus',
            'Dean Published: ' . $syl['subject_code'],
            'Dean ' . $reviewer['name'] . ' approved and published ' . $syl['subject_code'] . ' (' . $syl['section_code'] . ').',
            '3-syllabus/view.php?course_id=' . $courseId,
            null,
            (int)$reviewer['id']
        );
        $stuCount = notify_course_event(
            $courseId,
            'syllabus_published_students',
            'syllabus',
            'Syllabus Published: ' . $syl['subject_code'],
            'The official syllabus for ' . $syl['subject_code'] . ' — ' . $syl['subject_title'] . ' is now available.',
            '3-syllabus/view.php?course_id=' . $courseId,
            null,
            (int)$reviewer['id']
        );
        refresh_course_notifications($courseId);

        flash('ok', $syl['subject_code'] . ' approved and published! Notified instructor, Chair, and ' . $stuCount . ' enrolled student(s).');
        redirect($redirectTo);
    }

    // ---------- RETURN FOR REVISION ----------
    if ($action === 'return') {
        $expectedStatus = $isChair ? 'pending_chair' : 'pending_dean';
        if ($syl['status'] !== $expectedStatus) {
            flash('error', 'This syllabus is not currently in your review queue.');
            redirect($redirectTo);
        }
        if ($reviewNote === '') {
            flash('error', 'Please include a short revision note explaining what should be updated.');
            redirect($redirectTo);
        }

        $roleTitle = $isDean ? 'Dean' : 'Department Chair';
        q(
            "UPDATE syllabi
             SET status = 'returned', reviewed_by = ?, reviewed_at = ?, review_note = ?, updated_at = ?
             WHERE id = ?",
            [(int)$reviewer['id'], now_sql(), $reviewNote, now_sql(), $syllabusId]
        );
        refresh_course_notifications($courseId);
        record_syllabus_version($syllabusId, 'Returned for revision by ' . $roleTitle . ' ' . $reviewer['name'] . ': ' . $reviewNote, (int)$reviewer['id']);
        audit('return_syllabus', 'syllabus', $syllabusId, [
            'course_id' => $courseId,
            'by_role'   => $reviewer['role'],
            'program'   => $syl['program_code'] ?? '',
            'note'      => $reviewNote,
        ]);

        notify_course_event(
            $courseId,
            'syllabus_returned_faculty',
            'returned',
            'Syllabus Returned: ' . $syl['subject_code'],
            $roleTitle . ' ' . $reviewer['name'] . ' requested revisions for ' . $syl['subject_code'] . ': "' . $reviewNote . '"',
            '3-syllabus/editor.php?course_id=' . $courseId,
            null,
            (int)$reviewer['id']
        );
        if ($isDean) {
            notify_course_event(
                $courseId,
                'syllabus_returned_chair',
                'returned',
                'Dean Returned Syllabus: ' . $syl['subject_code'],
                'Dean ' . $reviewer['name'] . ' returned ' . $syl['subject_code'] . ' to faculty with feedback: "' . $reviewNote . '"',
                '3-syllabus/view.php?course_id=' . $courseId,
                null,
                (int)$reviewer['id']
            );
        }

        flash('ok', $syl['subject_code'] . ' returned to faculty with your revision feedback.');
        redirect($redirectTo);
    }

    // ---------- UNPUBLISH ----------
    if ($action === 'unpublish') {
        if ($syl['status'] !== 'published') {
            flash('error', 'Only a currently Published syllabus can be unpublished back to Draft.');
            redirect($redirectTo);
        }
        $roleTitle = $isDean ? 'Dean' : 'Department Chair';
        q(
            "UPDATE syllabi
             SET status = 'draft',
                 chair_approved_by = NULL, chair_approved_at = NULL,
                 reviewed_by = ?, reviewed_at = ?, review_note = ?, updated_at = ?
             WHERE id = ?",
            [(int)$reviewer['id'], now_sql(), 'Unpublished by ' . $roleTitle . ' ' . $reviewer['name'], now_sql(), $syllabusId]
        );
        refresh_course_notifications($courseId);
        record_syllabus_version($syllabusId, 'Unpublished back to draft by ' . $roleTitle . ' ' . $reviewer['name'], (int)$reviewer['id']);
        audit('unpublish_syllabus', 'syllabus', $syllabusId, [
            'course_id' => $courseId,
            'by_role'   => $reviewer['role'],
            'program'   => $syl['program_code'] ?? '',
        ]);
        flash('ok', $syl['subject_code'] . ' moved back to Draft and hidden from students.');
        redirect($redirectTo);
    }

    redirect('3-syllabus/approvals.php');
}

// ---------- Queue Listing ----------
$allowedTabs = $isChair ? ['pending', 'awaiting_dean', 'published', 'returned', 'all'] : ['pending', 'published', 'returned', 'all'];
$tab         = input('tab', 'pending');
if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'pending';
}

$deptJoin    = "FROM syllabi sy JOIN courses c ON c.id = sy.course_id";
$scopeWhere  = $isChair ? "WHERE c.program_id = ?" : "WHERE 1 = 1";
$scopeParams = $isChair ? [$chairProgId] : [];
$myPending   = $isChair ? 'pending_chair' : 'pending_dean';

$counts = [
    'pending'       => (int)q_val("SELECT COUNT(*) $deptJoin $scopeWhere AND sy.status = ?", array_merge($scopeParams, [$myPending])),
    'awaiting_dean' => $isChair ? (int)q_val("SELECT COUNT(*) $deptJoin $scopeWhere AND sy.status = 'pending_dean'", $scopeParams) : 0,
    'published'     => (int)q_val("SELECT COUNT(*) $deptJoin $scopeWhere AND sy.status = 'published'", $scopeParams),
    'returned'      => (int)q_val("SELECT COUNT(*) $deptJoin $scopeWhere AND sy.status = 'returned'", $scopeParams),
    'all'           => (int)q_val("SELECT COUNT(*) $deptJoin $scopeWhere", $scopeParams),
];

$statusClause = match ($tab) {
    'pending'       => "AND sy.status = '$myPending'",
    'awaiting_dean' => "AND sy.status = 'pending_dean'",
    'published'     => "AND sy.status = 'published'",
    'returned'      => "AND sy.status = 'returned'",
    default         => '',
};

$items = q_all(
    "SELECT sy.*, c.id AS course_id, c.instructor_id, c.section_code,
            p.code AS program_code,
            s.code AS subject_code, s.title AS subject_title, s.department AS subject_department,
            t.name AS term_name, u.name AS instructor_name,
            ch.name AS chair_name,
            rv.name AS reviewer_name,
            (SELECT COALESCE(SUM(percent), 0) FROM grading_components gc WHERE gc.syllabus_id = sy.id) AS grade_sum,
            (SELECT COUNT(*) FROM units un WHERE un.syllabus_id = sy.id) AS unit_count,
            (SELECT COUNT(*) FROM syllabus_versions sv WHERE sv.syllabus_id = sy.id) AS version_count
     FROM syllabi sy
     JOIN courses c ON c.id = sy.course_id
     LEFT JOIN programs p ON p.id = c.program_id
     JOIN subjects s ON s.id = c.subject_id
     JOIN terms t ON t.id = c.term_id
     JOIN users u ON u.id = c.instructor_id
     LEFT JOIN users ch ON ch.id = sy.chair_approved_by
     LEFT JOIN users rv ON rv.id = sy.reviewed_by
     $scopeWhere $statusClause
     ORDER BY CASE sy.status WHEN 'pending_dean' THEN 1 WHEN 'pending_chair' THEN 2 WHEN 'returned' THEN 3 WHEN 'draft' THEN 4 ELSE 5 END, sy.updated_at DESC",
    $scopeParams
);

page_header($isDean ? 'Dean Syllabus Approvals' : 'Chair Syllabus Approvals · ' . $chairProgCode);
page_hero(
    'Syllabus',
    'Approvals',
    $isDean
        ? 'Give final Dean approval to Chair-endorsed syllabi across all programs so they go live for students.'
        : 'First-stage review for your program (' . $chairProgCode . '): endorse syllabi to the Dean for final publishing or return with revision notes.',
    '',
    '<div class="term-pill">' . ($isDean ? 'Role: Dean · Final Approver (All Programs)' : 'Program: ' . e(user_program_label($reviewer)) . ' · First Reviewer') . '</div>'
);
?>
<div class="wrap">
  <section class="panel">
    <nav class="tabs" aria-label="Approval Queue Filter">
      <a class="tab<?= $tab === 'pending' ? ' active" aria-current="page' : '' ?>" href="<?= url('3-syllabus/approvals.php?tab=pending') ?>">
        <?= $isDean ? 'Pending Dean Approval' : 'Pending Chair Review' ?> (<span class="num"><?= $counts['pending'] ?></span>)
      </a>
      <?php if ($isChair): ?>
        <a class="tab<?= $tab === 'awaiting_dean' ? ' active" aria-current="page' : '' ?>" href="<?= url('3-syllabus/approvals.php?tab=awaiting_dean') ?>">
          Forwarded to Dean (<span class="num"><?= $counts['awaiting_dean'] ?></span>)
        </a>
      <?php endif; ?>
      <a class="tab<?= $tab === 'returned' ? ' active" aria-current="page' : '' ?>" href="<?= url('3-syllabus/approvals.php?tab=returned') ?>">
        Needs Revision (<span class="num"><?= $counts['returned'] ?></span>)
      </a>
      <a class="tab<?= $tab === 'published' ? ' active" aria-current="page' : '' ?>" href="<?= url('3-syllabus/approvals.php?tab=published') ?>">
        Published (<span class="num"><?= $counts['published'] ?></span>)
      </a>
      <a class="tab<?= $tab === 'all' ? ' active" aria-current="page' : '' ?>" href="<?= url('3-syllabus/approvals.php?tab=all') ?>">
        <?= $isChair ? 'All ' . e($chairProgCode) . ' Syllabi' : 'All Syllabi' ?> (<span class="num"><?= $counts['all'] ?></span>)
      </a>
    </nav>

    <div class="resource-list">
      <?php if (!$items): ?>
        <div class="res-empty">No syllabi in this queue right now.</div>
      <?php else: foreach ($items as $item):
        $canActHere = ($item['status'] === $myPending);
        $reviewerId = (int)$reviewer['id'];
        $isSelf     = ((int)($item['submitted_by'] ?? 0) === $reviewerId)
            || ((int)$item['instructor_id'] === $reviewerId)
            || ($isDean && (int)($item['chair_approved_by'] ?? 0) === $reviewerId);
      ?>
        <article class="resource-row" style="align-items:flex-start">
          <div class="res-main">
            <div class="res-icon-col">
              <span class="ver-badge">v<?= (int)$item['current_version'] ?></span>
            </div>
            <div class="res-body">
              <div class="res-head">
                <span class="course-code"><?= e($item['subject_code']) ?> · <?= e($item['section_code']) ?></span>
                <span class="res-title"><?= e($item['subject_title']) ?></span>
                <span class="chip blue"><?= e($item['program_code'] ?: $item['subject_department']) ?></span>
                <?= status_chip($item['status']) ?>
              </div>

              <div class="res-meta">
                <span><?= e($item['term_name']) ?></span>
                <span class="res-sep">•</span>
                <span>Instructor: <b><?= e($item['instructor_name']) ?></b></span>
                <?php if (!empty($item['chair_name']) && in_array($item['status'], ['pending_dean', 'published'], true)): ?>
                  <span class="res-sep">•</span>
                  <span>Chair Endorsed: <b><?= e($item['chair_name']) ?></b></span>
                <?php endif; ?>
                <span class="res-sep">•</span>
                <span><b class="num"><?= (int)$item['unit_count'] ?></b> unit(s)</span>
                <span class="res-sep">•</span>
                <span>Grading: <b class="num"><?= rtrim(rtrim(number_format((float)$item['grade_sum'], 1), '0'), '.') ?>%</b></span>
                <span class="res-sep">•</span>
                <span><b class="num"><?= (int)$item['version_count'] ?></b> version(s)</span>
              </div>

              <?php if ($item['overview'] !== ''): ?>
                <p class="res-desc" style="margin-top:4px"><?= e(mb_strimwidth($item['overview'], 0, 200, '...')) ?></p>
              <?php endif; ?>

              <?php if ($item['review_note'] !== ''): ?>
                <div class="muted" style="font-size:12.5px;margin-top:4px">
                  <b>Last Review Note<?= $item['reviewer_name'] ? ' (' . e($item['reviewer_name']) . ')' : '' ?>:</b>
                  <?= e($item['review_note']) ?>
                </div>
              <?php endif; ?>

              <?php if ($canActHere): ?>
                <?php if ($isSelf): ?>
                  <div class="notice info" style="margin-top:10px;padding:8px 12px">
                    You submitted or previously approved this syllabus, so another reviewer must complete this step.
                  </div>
                <?php else: ?>
                  <form method="post" style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                    <?= csrf_field() ?>
                    <input type="hidden" name="syllabus_id" value="<?= (int)$item['id'] ?>">
                    <label class="sr-only" for="note-<?= (int)$item['id'] ?>">Review note</label>
                    <input id="note-<?= (int)$item['id'] ?>" name="review_note" type="text" placeholder="Optional approval note or required revision feedback..." style="flex:1 1 240px;height:34px;border:1px solid var(--line-strong);border-radius:10px;padding:0 12px;background:var(--surface)">
                    <button class="btn btn-red btn-sm" type="submit" name="action" value="approve">
                      <?= icon('check') ?> <?= $isDean ? 'Approve &amp; Publish' : 'Approve &amp; Forward to Dean' ?>
                    </button>
                    <button class="btn btn-danger-ghost btn-sm" type="submit" name="action" value="return">Return for Revision</button>
                  </form>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>

          <div class="res-actions">
            <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . (int)$item['course_id']) ?>"><?= icon('eye') ?> Review Full</a>
            <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/versions.php?course_id=' . (int)$item['course_id']) ?>"><?= icon('history') ?> Versions</a>
            <?php if ($item['status'] === 'published'): ?>
              <form method="post" class="inline"
                    data-confirm-modal="Unpublish <?= e($item['subject_code']) ?> back to Draft? Students will no longer see it until approved again."
                    data-confirm-title="Unpublish Syllabus"
                    data-confirm-ok="Unpublish">
                <?= csrf_field() ?>
                <input type="hidden" name="syllabus_id" value="<?= (int)$item['id'] ?>">
                <input type="hidden" name="action" value="unpublish">
                <button class="btn btn-ghost btn-sm" type="submit">Unpublish</button>
              </form>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; endif; ?>
    </div>
  </section>
</div>
<?php
page_footer();
