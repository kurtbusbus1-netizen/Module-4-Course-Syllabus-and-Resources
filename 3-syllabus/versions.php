<?php
// What this file does: Shows older saved snapshots of a syllabus (v1, v2, ...) and lets the assigned faculty restore one to Draft.
// Who can use it: Assigned Faculty (can restore), Department Chair of that department (read-only), Dean (read-only), and Admin (read-only).
// What it uses: shared/bootstrap.php, record_syllabus_version(), refresh_course_notifications(), and syllabus_versions table.
require __DIR__ . '/../shared/bootstrap.php';

$user     = require_role('faculty', 'chair', 'dean', 'admin');
$courseId = parse_positive_id($_GET['course_id'] ?? $_POST['course_id'] ?? 0);
$course   = $courseId > 0 ? fetch_course($courseId) : null;

if (!$course) {
    render_error(404, 'Course not found', 'The requested course offering does not exist.');
}
if (!can_view_course($user, $courseId)) {
    render_error(403, 'Access denied', 'You do not have permission to view version history for this course.');
}

$canEditSyllabus = can_edit_syllabus($user, $courseId);
$syllabus        = q_one("SELECT * FROM syllabi WHERE course_id = ?", [$courseId]);
if (!$syllabus) {
    render_error(404, 'No syllabus yet', 'Create and save a syllabus first to view version history.');
}
$syllabusId     = (int)$syllabus['id'];
$currentStatus  = (string)$syllabus['status'];
$isLockedReview = in_array($currentStatus, ['pending_chair', 'pending_dean'], true);
$isPublished    = ($currentStatus === 'published');

// Handle restoring an older version into Draft (assigned Faculty only)
if (is_post()) {
    verify_csrf();
    if (!$canEditSyllabus) {
        render_error(403, 'Access denied', 'Only the assigned faculty instructor can restore a syllabus version.');
    }
    if ($isLockedReview) {
        audit('syllabus_restore_blocked_under_review', 'syllabus', $syllabusId, ['course_id' => $courseId, 'status' => $currentStatus]);
        flash('error', 'Restoring an older version is locked while this syllabus is under Department Chair or Dean review. Withdraw your submission first.');
        redirect('3-syllabus/versions.php?course_id=' . $courseId);
    }
    if ($isPublished && input('confirm_unpublish') !== '1') {
        audit('syllabus_restore_blocked_unconfirmed_published', 'syllabus', $syllabusId, ['course_id' => $courseId]);
        flash('error', 'This syllabus is currently Published. Restoring an older version requires explicit confirmation because it will overwrite the live syllabus and revert it to Draft for Chair & Dean re-approval.');
        redirect('3-syllabus/versions.php?course_id=' . $courseId);
    }
    $versionId = parse_positive_id($_POST['version_id'] ?? 0);
    $snap      = q_one("SELECT * FROM syllabus_versions WHERE id = ? AND syllabus_id = ?", [$versionId, $syllabusId]);
    if (!$snap) {
        flash('error', 'Selected syllabus version was not found.');
        redirect('3-syllabus/versions.php?course_id=' . $courseId);
    }

    // Restore overview, objectives, grading policy, grading components, and weekly units into Draft
    q(
        "UPDATE syllabi
         SET overview = ?, objectives = ?, grading_policy = ?,
             status = 'draft',
             chair_approved_by = NULL, chair_approved_at = NULL,
             reviewed_by = NULL, reviewed_at = NULL, review_note = '',
             updated_at = ?
         WHERE id = ?",
        [$snap['overview'], $snap['objectives'], $snap['grading_policy'], now_sql(), $syllabusId]
    );

    $restoredComps = json_decode((string)$snap['grading_components'], true) ?: [];
    q("DELETE FROM grading_components WHERE syllabus_id = ?", [$syllabusId]);
    foreach ($restoredComps as $idx => $c) {
        q(
            "INSERT INTO grading_components (syllabus_id, name, percent, sort_order) VALUES (?, ?, ?, ?)",
            [$syllabusId, (string)($c['name'] ?? 'Component'), (float)($c['percent'] ?? 0), $idx + 1]
        );
    }

    $restoredUnits = json_decode((string)$snap['units_snapshot'], true) ?: [];
    q("DELETE FROM units WHERE syllabus_id = ?", [$syllabusId]);
    foreach ($restoredUnits as $idx => $u) {
        q(
            "INSERT INTO units (syllabus_id, title, week_number, sort_order) VALUES (?, ?, ?, ?)",
            [$syllabusId, (string)($u['title'] ?? 'Unit'), (int)($u['week_number'] ?? ($idx + 1)), $idx + 1]
        );
    }

    $verMsg = 'Restored from v' . (int)$snap['version_number']
        . ($isPublished ? ' (unpublished & reverted to Draft for Chair & Dean re-approval)' : ' (set to Draft for review)');
    $newVer = record_syllabus_version($syllabusId, $verMsg, (int)$user['id']);
    refresh_course_notifications($courseId);
    audit('restore_syllabus_version', 'syllabus', $syllabusId, [
        'from_version'  => (int)$snap['version_number'],
        'new_version'   => $newVer,
        'was_published' => $isPublished,
    ]);
    flash('ok', 'Restored v' . (int)$snap['version_number'] . ' as Draft (saved as v' . $newVer . ').'
        . ($isPublished ? ' Syllabus is now unpublished and hidden from students until re-approved by Chair and Dean.' : ' Review and submit for Chair approval when ready.'));
    redirect('3-syllabus/editor.php?course_id=' . $courseId);
}

$versions = q_all(
    "SELECT sv.*, u.name AS author_name
     FROM syllabus_versions sv
     LEFT JOIN users u ON u.id = sv.created_by
     WHERE sv.syllabus_id = ?
     ORDER BY sv.version_number DESC, sv.id DESC",
    [$syllabusId]
);

$selectedId = parse_positive_id($_GET['v'] ?? ($versions[0]['id'] ?? 0));
$selected   = null;
foreach ($versions as $ver) {
    if ((int)$ver['id'] === $selectedId) {
        $selected = $ver;
        break;
    }
}
if (!$selected && $versions) {
    $selected = $versions[0];
}

$heroActions = '<a class="btn btn-ghost-light" href="' . url('3-syllabus/view.php?course_id=' . $courseId) . '">' . icon('eye') . ' Current View</a>';
if ($canEditSyllabus) {
    $heroActions .= '<a class="btn btn-gold" href="' . url('3-syllabus/editor.php?course_id=' . $courseId) . '">' . icon('edit') . ' Back to Editor</a>';
}

page_header('Syllabus Versions · ' . $course['subject_code']);
page_hero(
    $course['subject_code'],
    'Syllabus Versions',
    $course['subject_title'] . ' · ' . $course['term_name'] . ' — Browse older snapshots and restore any previous copy if needed.',
    $heroActions
);
?>
<div class="wrap">
  <?php if (!$versions): ?>
    <section class="panel">
      <div class="res-empty">No version snapshots have been recorded yet. Save the syllabus once to create v1.</div>
    </section>
  <?php else: ?>
    <div class="two-col versions-layout">
      <!-- Version List -->
      <section class="panel">
        <div class="panel-head">
          <div>
            <h2>Saved Copies (<span class="num"><?= count($versions) ?></span>)</h2>
            <p>Click a version to inspect its contents.</p>
          </div>
        </div>
        <div>
          <?php foreach ($versions as $ver):
            $isActive = ($selected && (int)$selected['id'] === (int)$ver['id']);
          ?>
            <a class="ver-item<?= $isActive ? ' active' : '' ?>" href="<?= url('3-syllabus/versions.php?course_id=' . $courseId . '&v=' . (int)$ver['id']) ?>">
              <div style="min-width:0;flex:1">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                  <span class="ver-badge">v<?= (int)$ver['version_number'] ?></span>
                  <?= status_chip($ver['status_snapshot']) ?>
                </div>
                <div style="font-size:12.5px;margin-top:5px;font-weight:600;color:var(--ink)">
                  <?= e($ver['change_note'] ?: 'Saved snapshot') ?>
                </div>
                <div class="muted" style="font-size:11.5px;margin-top:2px">
                  <?= e($ver['author_name'] ?? 'System') ?> · <span class="num"><?= e(fmt_datetime($ver['created_at'])) ?></span>
                </div>
              </div>
            </a>
          <?php endforeach; ?>
        </div>
      </section>

      <!-- Selected Snapshot Preview -->
      <?php if ($selected):
        $snapObjectives = json_decode((string)$selected['objectives'], true) ?: [];
        $snapComponents = json_decode((string)$selected['grading_components'], true) ?: [];
        $snapUnits      = json_decode((string)$selected['units_snapshot'], true) ?: [];
      ?>
        <section class="panel">
          <div class="panel-head">
            <div>
              <h2>Snapshot v<?= (int)$selected['version_number'] ?></h2>
              <p>Saved by <?= e($selected['author_name'] ?? 'System') ?> on <span class="num"><?= e(fmt_datetime($selected['created_at'])) ?></span></p>
            </div>
            <div class="panel-tools">
              <?= status_chip($selected['status_snapshot']) ?>
              <?php if ($canEditSyllabus && (int)$selected['version_number'] !== (int)$syllabus['current_version']): ?>
                <?php if ($isLockedReview): ?>
                  <span class="chip amber">Locked Under Review</span>
                <?php else: ?>
                  <form method="post" class="inline"
                        data-confirm-modal="<?= e($isPublished
                            ? 'WARNING: This syllabus is currently PUBLISHED and visible to students. Restoring v' . (int)$selected['version_number'] . ' will overwrite the live syllabus, unpublish it (hiding it from students), and revert its status to Draft — requiring Chairperson and Dean re-approval before going live again. Continue?'
                            : 'Restore v' . (int)$selected['version_number'] . ' into your active editor as a Draft? Your current copy will remain preserved in version history.') ?>"
                        data-confirm-title="<?= $isPublished ? 'Overwrite Published Syllabus & Restore?' : 'Restore Older Version' ?>"
                        data-confirm-ok="<?= $isPublished ? 'Restore & Revert to Draft' : 'Restore to Draft' ?>"<?= $isPublished ? ' data-confirm-field="confirm_unpublish"' : '' ?>>
                    <?= csrf_field() ?>
                    <input type="hidden" name="course_id" value="<?= $courseId ?>">
                    <input type="hidden" name="version_id" value="<?= (int)$selected['id'] ?>">
                    <?php if ($isPublished): ?>
                      <input type="hidden" name="confirm_unpublish" value="0">
                    <?php endif; ?>
                    <button class="btn btn-red btn-sm" type="submit"><?= icon('restore') ?> <?= $isPublished ? 'Restore & Revert to Draft' : 'Restore This Version' ?></button>
                  </form>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>

          <div class="panel-body">
            <?php if ($selected['change_note'] !== ''): ?>
              <div class="notice info" style="margin-top:0;margin-bottom:18px">
                <b>Change Note:</b> <?= e($selected['change_note']) ?>
              </div>
            <?php endif; ?>

            <div class="syllabus-section" style="margin-top:0">
              <h3>Course Overview</h3>
              <p style="margin:0;white-space:pre-line"><?= e($selected['overview'] ?: 'Empty') ?></p>
            </div>

            <?php if ($snapObjectives): ?>
              <div class="syllabus-section">
                <h3>Learning Objectives</h3>
                <ol class="obj-list">
                  <?php foreach ($snapObjectives as $obj): ?>
                    <li><?= e($obj) ?></li>
                  <?php endforeach; ?>
                </ol>
              </div>
            <?php endif; ?>

            <div class="syllabus-section">
              <h3>Grading Policy &amp; Components</h3>
              <?php if ($selected['grading_policy'] !== ''): ?>
                <p style="margin:0 0 12px;white-space:pre-line"><?= e($selected['grading_policy']) ?></p>
              <?php endif; ?>
              <?php if ($snapComponents): ?>
                <div class="table-wrap">
                  <table class="data">
                    <thead><tr><th>Component</th><th class="num">Percent</th></tr></thead>
                    <tbody>
                      <?php foreach ($snapComponents as $sc): ?>
                        <tr>
                          <td><b><?= e($sc['name'] ?? '') ?></b></td>
                          <td class="num"><?= rtrim(rtrim(number_format((float)($sc['percent'] ?? 0), 1), '0'), '.') ?>%</td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </div>

            <div class="syllabus-section">
              <h3>Weekly Units (<span class="num"><?= count($snapUnits) ?></span>)</h3>
              <?php if (!$snapUnits): ?>
                <p class="muted">No weekly units in this snapshot.</p>
              <?php else: foreach ($snapUnits as $su): ?>
                <div class="unit-card">
                  <div class="unit-card-head">
                    <span class="week-pill">Week <?= (int)($su['week_number'] ?? 1) ?></span>
                    <h4><?= e($su['title'] ?? '') ?></h4>
                  </div>
                </div>
              <?php endforeach; endif; ?>
            </div>

            <?php if (!empty($selected['file_name'])): ?>
              <div class="syllabus-section">
                <h3>Attached File at This Version</h3>
                <p class="mono muted" style="margin:0"><?= e($selected['file_name']) ?></p>
              </div>
            <?php endif; ?>
          </div>
        </section>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>
<?php
page_footer();
