<?php
// What this file does: Displays the unified Course Page with Syllabus (printable) and Learning Resources tabs.
// Who can use it: Enrolled Students, assigned Faculty, Department Chair, and Admin.
// What it uses: shared/bootstrap.php, can_view_course(), syllabi, units, grading_components, and resources tables.
require __DIR__ . '/../shared/bootstrap.php';

$user       = require_login();
$courseId   = parse_positive_id($_GET['course_id'] ?? 0);
$targetRes  = parse_positive_id($_GET['resource_id'] ?? 0);
$tab        = ($_GET['tab'] ?? 'syllabus') === 'resources' ? 'resources' : 'syllabus';
$course     = $courseId > 0 ? fetch_course($courseId) : null;

if (!$course) {
    render_error(404, 'Course not found', 'The course you tried to open does not exist.');
}
if (!can_view_course($user, $courseId)) {
    audit('access_denied', 'course_view', $courseId, ['role' => $user['role']]);
    render_error(403, 'Access denied', 'You are not enrolled in or assigned to this course offering.');
}

$canManage       = can_manage_course($user, $courseId);
$canEditSyllabus = can_edit_syllabus($user, $courseId);
$canApprove      = can_approve_syllabus($user, (int)($course['program_id'] ?? 0));
$canSeeStats     = in_array($user['role'], ['admin', 'dean', 'chair', 'faculty'], true);
$syllabus        = q_one("SELECT * FROM syllabi WHERE course_id = ?", [$courseId]);
$isPublished     = ($syllabus && $syllabus['status'] === 'published');
$canSeeSyllabus  = ($isPublished || $canEditSyllabus || $canApprove || $user['role'] === 'admin');

// If opened via a notification link for a specific resource, verify it is still available for students
if ($targetRes > 0 && $user['role'] === 'student') {
    $checkRes = q_one("SELECT id, status FROM resources WHERE id = ? AND course_id = ?", [$targetRes, $courseId]);
    if (!$checkRes || $checkRes['status'] !== 'active' || !$isPublished) {
        render_unavailable_material();
    }
}
$reviewerRow   = ($syllabus && !empty($syllabus['reviewed_by']))
    ? q_one("SELECT name, role FROM users WHERE id = ?", [(int)$syllabus['reviewed_by']])
    : null;
$reviewerName  = $reviewerRow ? (string)$reviewerRow['name'] : '';
$reviewerRole  = $reviewerRow ? (ROLE_LABELS[$reviewerRow['role']] ?? ucfirst((string)$reviewerRow['role'])) : '';
$chairAppName  = ($syllabus && !empty($syllabus['chair_approved_by']))
    ? (string)q_val("SELECT name FROM users WHERE id = ?", [(int)$syllabus['chair_approved_by']])
    : '';

$objectives = ($syllabus && $canSeeSyllabus) ? (json_decode((string)$syllabus['objectives'], true) ?: []) : [];
$components = ($syllabus && $canSeeSyllabus)
    ? q_all("SELECT * FROM grading_components WHERE syllabus_id = ? ORDER BY sort_order ASC, id ASC", [(int)$syllabus['id']])
    : [];
$units = ($syllabus && $canSeeSyllabus)
    ? q_all("SELECT * FROM units WHERE syllabus_id = ? ORDER BY sort_order ASC, week_number ASC, id ASC", [(int)$syllabus['id']])
    : [];

// Read-only cross-module SIS info: class schedule, prerequisites, and curriculum placement
$meetings = q_all(
    "SELECT day, start_time, end_time, room
     FROM course_meetings
     WHERE course_id = ?
     ORDER BY day ASC, start_time ASC",
    [$courseId]
);
$prereqs = q_all(
    "SELECT s.code, s.title
     FROM subject_prerequisites sp
     JOIN subjects s ON s.id = sp.prereq_subject_id
     WHERE sp.subject_id = ?
     ORDER BY s.code ASC",
    [(int)$course['subject_id']]
);
$curPlacement = q_all(
    "SELECT cu.name AS curriculum_name, cs.year_level, cs.semester
     FROM curriculum_subjects cs
     JOIN curricula cu ON cu.id = cs.curriculum_id
     WHERE cs.subject_id = ? AND (? <= 0 OR cu.program_id = ?)
     ORDER BY cu.effective_year DESC, cu.name ASC",
    [(int)$course['subject_id'], (int)($course['program_id'] ?? 0), (int)($course['program_id'] ?? 0)]
);
$dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

// Active resources for this course (students ONLY see active resources in published courses)
$showArchived = ($canManage && ($_GET['status'] ?? 'active') === 'archived');
$resStatus    = $showArchived ? 'archived' : 'active';

$resources = ($user['role'] === 'student' && !$isPublished) ? [] : q_all(
    "SELECT r.*, u.name AS uploader_name, un.title AS unit_title, un.week_number AS unit_week
     FROM resources r
     LEFT JOIN users u ON u.id = r.uploaded_by
     LEFT JOIN units un ON un.id = r.unit_id
     WHERE r.course_id = ? AND r.status = ?
     ORDER BY r.uploaded_at DESC, r.id DESC",
    [$courseId, $resStatus]
);

$activeCount   = ($user['role'] === 'student' && !$isPublished)
    ? 0
    : (int)q_val("SELECT COUNT(*) FROM resources WHERE course_id = ? AND status = 'active'", [$courseId]);
$archivedCount = $canManage ? (int)q_val("SELECT COUNT(*) FROM resources WHERE course_id = ? AND status = 'archived'", [$courseId]) : 0;

// Map active resources by unit_id so they appear cleanly under each weekly unit on the Syllabus tab
$activeByUnit = [];
if ($canSeeSyllabus) {
    $allActive = $showArchived
        ? q_all("SELECT * FROM resources WHERE course_id = ? AND status = 'active' ORDER BY uploaded_at DESC", [$courseId])
        : $resources;
    foreach ($allActive as $r) {
        if (!empty($r['unit_id'])) {
            $activeByUnit[(int)$r['unit_id']][] = $r;
        }
    }
}

$heroActions = '';
if ($tab === 'syllabus' && $canSeeSyllabus) {
    $heroActions .= '<button class="btn btn-gold" type="button" data-print>' . icon('print') . ' Print / Save as PDF</button>';
}
if ($canSeeStats) {
    $heroActions .= '<a class="btn btn-ghost-light" href="' . url('3-syllabus/versions.php?course_id=' . $courseId) . '">' . icon('history') . ' Versions</a>';
}
if ($canEditSyllabus) {
    $heroActions .= '<a class="btn btn-ghost-light" href="' . url('3-syllabus/editor.php?course_id=' . $courseId) . '">' . icon('edit') . ' Edit Syllabus</a>';
}
if ($canManage) {
    $heroActions .= '<a class="btn btn-ghost-light" href="' . url('4-resources/upload.php?course_id=' . $courseId) . '">' . icon('upload') . ' Upload Material</a>';
}

page_header($course['subject_code'] . ' · ' . ($tab === 'resources' ? 'Resources' : 'Syllabus'));
page_hero(
    $course['subject_code'],
    $course['subject_title'],
    $course['term_name'] . ' · Section ' . $course['section_code'] . ' · Instructor: ' . $course['instructor_name'],
    $heroActions,
    '<div class="term-pill">' . rtrim(rtrim(number_format((float)$course['subject_units'], 1), '0'), '.') . ' Units · ' . $activeCount . ' Active Resource' . ($activeCount === 1 ? '' : 's') . '</div>'
);
?>
<div class="wrap">
  <section class="panel no-print">
    <nav class="tabs" aria-label="Course Sections">
      <a class="tab<?= $tab === 'syllabus' ? ' active" aria-current="page' : '' ?>" href="<?= url('3-syllabus/view.php?course_id=' . $courseId . '&tab=syllabus') ?>">
        <?= icon('book') ?> Syllabus
      </a>
      <a class="tab<?= $tab === 'resources' ? ' active" aria-current="page' : '' ?>" href="<?= url('3-syllabus/view.php?course_id=' . $courseId . '&tab=resources') ?>">
        <?= icon('folder') ?> Learning Resources (<?= $activeCount ?>)
      </a>
    </nav>
  </section>

  <?php if ($tab === 'syllabus'): ?>
    <?php if (!$canSeeSyllabus): ?>
      <section class="panel">
        <div class="panel-body" style="text-align:center;padding:42px 24px">
          <span class="chip amber" style="margin-bottom:10px">Syllabus Pending</span>
          <h2 style="margin:6px 0 8px">This syllabus is not published yet</h2>
          <p class="muted" style="max-width:520px;margin:0 auto">
            Your instructor (<b><?= e($course['instructor_name']) ?></b>) is still preparing the course syllabus.
            Once it is approved by the Department Chair and Dean, both the syllabus and class materials will appear here.
          </p>
        </div>
      </section>
    <?php else: ?>
      <?php
        $showChairBar = ($user['role'] === 'chair' && $canApprove && $syllabus && $syllabus['status'] === 'pending_chair');
        $showDeanBar  = ($user['role'] === 'dean'  && $canApprove && $syllabus && $syllabus['status'] === 'pending_dean');
      ?>
      <?php if ($showChairBar || $showDeanBar):
        $uidNow          = (int)$user['id'];
        $isSelfSubmitted = ((int)($syllabus['submitted_by'] ?? 0) === $uidNow)
            || ((int)$course['instructor_id'] === $uidNow)
            || ($showDeanBar && (int)($syllabus['chair_approved_by'] ?? 0) === $uidNow);
      ?>
        <section class="panel no-print">
          <div class="panel-head">
            <div>
              <h2><?= $showDeanBar ? 'Dean Final Approval Required' : 'Department Chair Review Required' ?></h2>
              <p>
                <?= $showDeanBar
                    ? 'Endorsed by Department Chair' . ($chairAppName !== '' ? ' (' . e($chairAppName) . ')' : '') . '. Approve to publish to students, or Return with revision notes.'
                    : 'First-stage review: Approve to forward to the Dean for final publishing, or Return with revision notes.' ?>
              </p>
            </div>
            <?= status_chip($syllabus['status']) ?>
          </div>
          <div class="panel-body">
            <?php if ($isSelfSubmitted): ?>
              <div class="notice info" style="margin:0">You submitted or previously approved this syllabus, so another reviewer must complete this step.</div>
            <?php else: ?>
              <form method="post" action="<?= url('3-syllabus/approvals.php') ?>" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
                <?= csrf_field() ?>
                <input type="hidden" name="syllabus_id" value="<?= (int)$syllabus['id'] ?>">
                <input type="hidden" name="return_to" value="view">
                <label class="sr-only" for="chair-note">Review note</label>
                <input id="chair-note" name="review_note" type="text" placeholder="Optional approval note or required revision feedback..." style="flex:1 1 260px;height:40px;border:1px solid var(--line-strong);border-radius:12px;padding:0 14px;background:var(--surface)">
                <button class="btn btn-red" type="submit" name="action" value="approve"><?= icon('check') ?> <?= $showDeanBar ? 'Approve &amp; Publish' : 'Approve &amp; Forward to Dean' ?></button>
                <button class="btn btn-danger-ghost" type="submit" name="action" value="return">Return for Revision</button>
              </form>
            <?php endif; ?>
          </div>
        </section>
      <?php elseif (!$isPublished && ($canEditSyllabus || $canApprove || $user['role'] === 'admin')): ?>
        <div class="notice info no-print">
          <strong>Unpublished Preview (<?= e(ucfirst(str_replace('_', ' ', (string)$syllabus['status']))) ?>):</strong> Enrolled students cannot see this syllabus until it is approved by both the Department Chair and the Dean.
        </div>
      <?php endif; ?>

      <article class="syllabus-sheet">
        <!-- Official Printable Header with SIS Logo -->
        <header class="print-header">
          <?= sis_logo(58) ?>
          <div class="ph-meta">
            <span><?= e(school_name()) ?> · Student Information System</span>
            <b><?= e($course['subject_code']) ?> — <?= e($course['subject_title']) ?></b>
            <small class="muted">
              <?= e($course['term_name']) ?> · Section <?= e($course['section_code']) ?> ·
              Instructor: <?= e($course['instructor_name']) ?> (<?= e($course['instructor_email']) ?>) ·
              <span class="num"><?= rtrim(rtrim(number_format((float)$course['subject_units'], 1), '0'), '.') ?></span> Units
            </small>
          </div>
          <div style="margin-left:auto" class="no-print">
            <?= status_chip($syllabus['status']) ?>
          </div>
        </header>

        <section class="syllabus-section" style="margin-top:0">
          <h3>Course Overview</h3>
          <p style="margin:0;white-space:pre-line"><?= e($syllabus['overview'] ?: 'No course overview provided yet.') ?></p>
        </section>

        <?php if ($meetings || $prereqs || $curPlacement || !empty($course['capacity'])): ?>
          <section class="syllabus-section">
            <h3>Class Schedule, Seats, Prerequisites &amp; Curriculum</h3>
            <div style="display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(220px,1fr))">
              <?php if (!empty($course['capacity']) || !empty($course['room'])): ?>
                <div>
                  <strong style="font-size:12.5px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)">Seats &amp; Room</strong>
                  <div style="margin-top:6px;display:flex;flex-wrap:wrap;gap:6px">
                    <span class="chip green"><?= (int)($course['capacity'] ?? 40) ?> Seats</span>
                    <?php if (!empty($course['room'])): ?>
                      <span class="chip gray"><?= e($course['room']) ?></span>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endif; ?>
              <?php if ($meetings): ?>
                <div>
                  <strong style="font-size:12.5px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)">Class Schedule</strong>
                  <div style="margin-top:6px;display:flex;flex-wrap:wrap;gap:6px">
                    <?php foreach ($meetings as $mt): ?>
                      <span class="chip blue">
                        <?= e(($dayNames[(int)$mt['day']] ?? 'Day ' . $mt['day']) . ' ' . $mt['start_time'] . '–' . $mt['end_time'] . ($mt['room'] !== '' ? ' · ' . $mt['room'] : '')) ?>
                      </span>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endif; ?>
              <?php if ($prereqs): ?>
                <div>
                  <strong style="font-size:12.5px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)">Prerequisites</strong>
                  <div style="margin-top:6px;display:flex;flex-wrap:wrap;gap:6px">
                    <?php foreach ($prereqs as $pr): ?>
                      <span class="chip amber"><?= e($pr['code'] . ' — ' . $pr['title']) ?></span>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endif; ?>
              <?php if ($curPlacement): ?>
                <div>
                  <strong style="font-size:12.5px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)">Curriculum Placement</strong>
                  <div style="margin-top:6px;display:flex;flex-wrap:wrap;gap:6px">
                    <?php foreach ($curPlacement as $cp): ?>
                      <span class="chip gray"><?= e($cp['curriculum_name'] . ' · Year ' . $cp['year_level'] . ', ' . $cp['semester'] . ' Sem') ?></span>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endif; ?>
            </div>
          </section>
        <?php endif; ?>

        <?php if ($objectives): ?>
          <section class="syllabus-section">
            <h3>Learning Objectives</h3>
            <ol class="obj-list">
              <?php foreach ($objectives as $obj): ?>
                <li><?= e($obj) ?></li>
              <?php endforeach; ?>
            </ol>
          </section>
        <?php endif; ?>

        <section class="syllabus-section">
          <h3>Grading Policy &amp; Breakdown</h3>
          <?php if (trim((string)$syllabus['grading_policy']) !== ''): ?>
            <p style="margin:0 0 14px;white-space:pre-line"><?= e($syllabus['grading_policy']) ?></p>
          <?php endif; ?>

          <?php if ($components): ?>
            <div class="table-wrap">
              <table class="data">
                <thead>
                  <tr>
                    <th>Component</th>
                    <th style="width:40%">Weight Visual</th>
                    <th class="num">Percentage</th>
                  </tr>
                </thead>
                <tbody>
                  <?php $sum = 0; foreach ($components as $comp): $sum += (float)$comp['percent']; ?>
                    <tr>
                      <td><b><?= e($comp['name']) ?></b></td>
                      <td><div class="bar"><i style="width:<?= min(100, max(0, (float)$comp['percent'])) ?>%"></i></div></td>
                      <td class="num"><b><?= rtrim(rtrim(number_format((float)$comp['percent'], 1), '0'), '.') ?>%</b></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
                <tfoot>
                  <tr>
                    <td colspan="2" style="padding:12px 18px;font-weight:800">Total</td>
                    <td class="num" style="padding:12px 18px;font-weight:800"><?= rtrim(rtrim(number_format($sum, 1), '0'), '.') ?>%</td>
                  </tr>
                </tfoot>
              </table>
            </div>
          <?php endif; ?>
        </section>

        <?php if (!empty($syllabus['file_path'])): ?>
          <section class="syllabus-section no-print">
            <h3>Official Syllabus Document</h3>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:14px 16px;border-radius:14px;background:var(--surface-2);border:1px solid var(--line)">
              <div style="display:flex;align-items:center;gap:10px">
                <?= file_type_badge('file', $syllabus['file_name']) ?>
                <div>
                  <b style="display:block;color:var(--ink)"><?= e($syllabus['file_name']) ?></b>
                  <small class="muted num"><?= e(format_bytes((int)$syllabus['file_size'])) ?></small>
                </div>
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap">
                <?php if (file_ext($syllabus['file_name']) === 'pdf'): ?>
                  <a class="btn btn-ghost btn-sm" target="_blank" rel="noopener" href="<?= url('3-syllabus/download.php?course_id=' . $courseId . '&inline=1') ?>"><?= icon('eye') ?> Open PDF</a>
                <?php endif; ?>
                <a class="btn btn-red btn-sm" href="<?= url('3-syllabus/download.php?course_id=' . $courseId) ?>"><?= icon('download') ?> Download Syllabus</a>
              </div>
            </div>
          </section>
        <?php endif; ?>

        <section class="syllabus-section">
          <h3>Weekly Topic Units</h3>
          <?php if (!$units): ?>
            <p class="muted">No weekly units have been added yet.</p>
          <?php else: foreach ($units as $u): $uRes = $activeByUnit[(int)$u['id']] ?? []; ?>
            <div class="unit-card">
              <div class="unit-card-head">
                <span class="week-pill">Week <?= (int)$u['week_number'] ?></span>
                <h4><?= e($u['title']) ?></h4>
              </div>
              <?php if ($uRes): ?>
                <ul class="unit-res-list">
                  <?php foreach ($uRes as $r): ?>
                    <li>
                      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <?= file_type_badge($r['type'], $r['file_name']) ?>
                        <b><?= e($r['title']) ?></b>
                        <span class="chip blue"><?= e($r['category']) ?></span>
                        <?php if (is_new_resource($r['uploaded_at'])): ?>
                          <span class="chip new-badge">New</span>
                        <?php endif; ?>
                      </div>
                      <div class="no-print" style="display:flex;gap:6px">
                        <?php if ($r['type'] === 'link'): ?>
                          <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/open.php?id=' . (int)$r['id']) ?>" target="_blank" rel="noopener noreferrer"><?= icon('external') ?> Open Link</a>
                        <?php else: ?>
                          <?php if (file_ext($r['file_name']) === 'pdf'): ?>
                            <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/download.php?id=' . (int)$r['id'] . '&inline=1') ?>" target="_blank" rel="noopener"><?= icon('eye') ?> Open PDF</a>
                          <?php endif; ?>
                          <a class="btn btn-red btn-sm" href="<?= url('4-resources/download.php?id=' . (int)$r['id']) ?>"><?= icon('download') ?> Download</a>
                        <?php endif; ?>
                      </div>
                    </li>
                  <?php endforeach; ?>
                </ul>
              <?php endif; ?>
            </div>
          <?php endforeach; endif; ?>
        </section>

        <footer style="margin-top:28px;padding-top:14px;border-top:1px solid var(--line);display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;font-size:12px;color:var(--muted)">
          <span>
            Version <b class="num">v<?= (int)($syllabus['current_version'] ?? 1) ?></b> ·
            Updated: <span class="num"><?= e(fmt_datetime($syllabus['updated_at'])) ?></span>
            <?php if ($isPublished && $reviewerName !== ''): ?>
              · Approved by <b><?= e(($reviewerRole ? $reviewerRole . ' ' : '') . $reviewerName) ?></b><?= $chairAppName !== '' ? ' (Chair: ' . e($chairAppName) . ')' : '' ?>
            <?php endif; ?>
          </span>
          <span>SIS Module 4 · <?= e(school_name()) ?></span>
        </footer>
      </article>
    <?php endif; ?>

  <?php else: ?>
    <!-- Resources Tab -->
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2><?= $showArchived ? 'Archived Materials' : 'Active Learning Materials' ?> (<span class="num"><?= count($resources) ?></span>)</h2>
          <p>Download course files, open PDFs directly in your browser, or visit external reference links.</p>
        </div>
        <div class="panel-tools">
          <?php if ($canManage): ?>
            <a class="btn <?= !$showArchived ? 'btn-red' : 'btn-ghost' ?> btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . $courseId . '&tab=resources&status=active') ?>">Active (<?= $activeCount ?>)</a>
            <a class="btn <?= $showArchived ? 'btn-red' : 'btn-ghost' ?> btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . $courseId . '&tab=resources&status=archived') ?>">Archived (<?= $archivedCount ?>)</a>
            <a class="btn btn-gold btn-sm" href="<?= url('4-resources/upload.php?course_id=' . $courseId) ?>"><?= icon('plus') ?> Upload</a>
          <?php endif; ?>
          <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/index.php?course_id=' . $courseId) ?>"><?= icon('filter') ?> Search &amp; Filter All</a>
        </div>
      </div>

      <div class="resource-list">
        <?php if (!$resources): ?>
          <div class="res-empty">No <?= $showArchived ? 'archived' : 'active' ?> materials found for this course.</div>
        <?php else: foreach ($resources as $r): ?>
          <article class="resource-row">
            <div class="res-main">
              <div class="res-icon-col">
                <?= file_type_badge($r['type'], $r['file_name']) ?>
              </div>
              <div class="res-body">
                <div class="res-head">
                  <span class="res-title"><?= e($r['title']) ?></span>
                  <?php if (is_new_resource($r['uploaded_at']) && $r['status'] === 'active'): ?>
                    <span class="chip new-badge">New</span>
                  <?php endif; ?>
                  <span class="chip blue"><?= e($r['category']) ?></span>
                </div>
                <?php if ($r['description'] !== ''): ?>
                  <p class="res-desc"><?= e($r['description']) ?></p>
                <?php endif; ?>
                <div class="res-meta">
                  <span><?= e($r['uploader_name'] ?? 'Faculty') ?></span>
                  <span class="res-sep">•</span>
                  <span class="num"><?= e(fmt_date($r['uploaded_at'])) ?></span>
                  <span class="res-sep">•</span>
                  <span class="num"><?= $r['type'] === 'link' ? 'External Link' : e(format_bytes((int)$r['file_size'])) ?></span>
                  <?php if ($canSeeStats): ?>
                    <span class="dl-stat"><?= icon('download') ?> <span><?= number_format((int)($r['download_count'] ?? 0)) ?> <?= $r['type'] === 'link' ? 'opens' : 'downloads' ?></span></span>
                  <?php endif; ?>
                  <?php if (!empty($r['unit_title'])): ?>
                    <span class="chip gray chip-wrap">Week <?= (int)$r['unit_week'] ?>: <?= e($r['unit_title']) ?></span>
                  <?php endif; ?>
                </div>
              </div>
            </div>

            <div class="res-actions">
              <?php if ($r['type'] === 'link'): ?>
                <a class="btn btn-red btn-sm" href="<?= url('4-resources/open.php?id=' . (int)$r['id']) ?>" target="_blank" rel="noopener noreferrer"><?= icon('external') ?> Open Link</a>
              <?php else: ?>
                <?php if (file_ext($r['file_name']) === 'pdf'): ?>
                  <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/download.php?id=' . (int)$r['id'] . '&inline=1') ?>" target="_blank" rel="noopener"><?= icon('eye') ?> View PDF</a>
                <?php endif; ?>
                <a class="btn btn-red btn-sm" href="<?= url('4-resources/download.php?id=' . (int)$r['id']) ?>"><?= icon('download') ?> Download</a>
              <?php endif; ?>

              <?php if ($canManage): ?>
                <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/edit.php?id=' . (int)$r['id']) ?>"><?= icon('edit') ?> Edit</a>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; endif; ?>
      </div>
    </section>
  <?php endif; ?>
</div>
<?php
page_footer();
