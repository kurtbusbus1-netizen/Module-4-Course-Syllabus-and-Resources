<?php
// What this file does: Displays the faculty member's assigned courses, syllabus status/versions, quick links, and most downloaded materials.
// Who can use it: Faculty only.
// What it uses: shared/bootstrap.php, courses, syllabi, units, enrollments, and resources tables.
require __DIR__ . '/../shared/bootstrap.php';

$faculty     = require_role('faculty');
$fid         = (int)$faculty['id'];
$facProgId   = (int)($faculty['program_id'] ?? 0);
$facProgCode = (string)($faculty['program_code'] ?? '');
$term        = current_term();

$myCourses = $facProgId > 0 ? q_all(
    "SELECT c.id, c.section_code,
            s.code AS subject_code, s.title AS subject_title, s.units AS subject_units,
            t.name AS term_name, t.is_current AS term_is_current,
            COALESCE(sy.status, 'draft') AS syllabus_status,
            COALESCE(sy.current_version, 1) AS syllabus_version,
            sy.updated_at AS syllabus_updated,
            (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.id) AS student_count,
            (SELECT COUNT(*) FROM units un JOIN syllabi sy2 ON sy2.id = un.syllabus_id WHERE sy2.course_id = c.id) AS unit_count,
            (SELECT COUNT(*) FROM resources r WHERE r.course_id = c.id AND r.status = 'active') AS active_res,
            (SELECT COUNT(*) FROM resources r WHERE r.course_id = c.id AND r.status = 'archived') AS archived_res,
            (SELECT COALESCE(SUM(r.download_count), 0) FROM resources r WHERE r.course_id = c.id) AS course_downloads
     FROM courses c
     JOIN subjects s ON s.id = c.subject_id
     JOIN terms t ON t.id = c.term_id
     LEFT JOIN syllabi sy ON sy.course_id = c.id
     WHERE c.instructor_id = ? AND c.program_id = ?
     ORDER BY t.is_current DESC, t.start_date DESC, s.code ASC",
    [$fid, $facProgId]
) : [];

$topMaterials = $facProgId > 0 ? q_all(
    "SELECT r.id, r.title, r.type, r.file_name, r.category, r.download_count, r.course_id,
            s.code AS subject_code, c.section_code
     FROM resources r
     JOIN courses c ON c.id = r.course_id
     JOIN subjects s ON s.id = c.subject_id
     WHERE c.instructor_id = ? AND c.program_id = ? AND r.status = 'active'
     ORDER BY r.download_count DESC, r.uploaded_at DESC
     LIMIT 5",
    [$fid, $facProgId]
) : [];

$publishedCount = 0;
$pendingCount   = 0;
$totalResources = 0;
$totalDownloads = 0;
foreach ($myCourses as $mc) {
    if ($mc['syllabus_status'] === 'published') $publishedCount++;
    elseif (in_array($mc['syllabus_status'], ['pending_chair', 'pending_dean'], true)) $pendingCount++;
    $totalResources += (int)$mc['active_res'];
    $totalDownloads += (int)$mc['course_downloads'];
}

$heroActions = '<a class="btn btn-gold" href="' . url('4-resources/upload.php') . '">' . icon('upload') . ' Upload Material</a>'
    . '<a class="btn btn-ghost-light" href="' . url('4-resources/index.php') . '">' . icon('folder') . ' Manage All Materials</a>';

page_header('Faculty Dashboard');
page_hero(
    'My Teaching',
    'Workspace',
    'Manage syllabi, weekly units, and learning resources for your assigned courses.',
    $heroActions,
    $term ? '<div class="term-pill">' . icon('calendar') . ' Current Term: ' . e($term['name']) . ($facProgCode !== '' ? ' · Program: ' . e($facProgCode) : '') . '</div>' : ''
);
?>
<div class="wrap">
  <section class="stats">
    <div class="stat">
      <small>Assigned Courses</small>
      <b><?= count($myCourses) ?></b>
      <span>Across terms</span>
    </div>
    <div class="stat">
      <small>Published Syllabi</small>
      <b><?= $publishedCount ?></b>
      <span>Chair &amp; Dean approved</span>
    </div>
    <div class="stat">
      <small>In Review</small>
      <b><?= $pendingCount ?></b>
      <span>Chair / Dean approval</span>
    </div>
    <div class="stat">
      <small>Material Downloads</small>
      <b><?= number_format($totalDownloads) ?></b>
      <span>Across <span class="num"><?= $totalResources ?></span> active materials</span>
    </div>
  </section>

  <section style="margin-top:26px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px">
      <div>
        <span class="kicker">Assigned Offerings</span>
        <h2 class="section-title">My Courses</h2>
      </div>
    </div>

    <?php if (!$myCourses): ?>
      <div class="panel">
        <div class="panel-body" style="text-align:center;padding:36px">
          <p class="muted" style="margin:0">You have no courses assigned yet. Contact the administrator to be assigned to a course offering.</p>
        </div>
      </div>
    <?php else: ?>
      <div class="course-grid">
        <?php foreach ($myCourses as $c): ?>
          <article class="course-card">
            <div class="course-card-top">
              <span class="course-code"><?= e($c['subject_code']) ?> · <?= e($c['section_code']) ?></span>
              <div style="display:flex;gap:6px;align-items:center">
                <?= status_chip($c['syllabus_status']) ?>
                <?php if ((int)$c['term_is_current'] === 1): ?>
                  <span class="chip blue">Current</span>
                <?php endif; ?>
              </div>
            </div>

            <div>
              <h3><?= e($c['subject_title']) ?></h3>
              <div class="muted" style="font-size:13px;margin-top:3px"><?= e($c['term_name']) ?></div>
            </div>

            <div class="course-meta">
              <span><?= icon('users') ?> <b class="num"><?= (int)$c['student_count'] ?></b> students</span>
              <span><?= icon('layers') ?> <b class="num"><?= (int)$c['unit_count'] ?></b> units</span>
              <span><?= icon('folder') ?> <b class="num"><?= (int)$c['active_res'] ?></b> active</span>
              <span><?= icon('download') ?> <b class="num"><?= number_format((int)$c['course_downloads']) ?></b> downloads</span>
            </div>

            <div class="course-card-foot">
              <a class="btn btn-red btn-sm" href="<?= url('3-syllabus/editor.php?course_id=' . (int)$c['id']) ?>"><?= icon('edit') ?> Syllabus (v<?= (int)$c['syllabus_version'] ?>)</a>
              <a class="btn btn-gold btn-sm" href="<?= url('4-resources/upload.php?course_id=' . (int)$c['id']) ?>"><?= icon('upload') ?> Upload</a>
              <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/versions.php?course_id=' . (int)$c['id']) ?>"><?= icon('history') ?> Versions</a>
              <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . (int)$c['id']) ?>"><?= icon('eye') ?> Preview</a>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <?php if ($topMaterials): ?>
    <section class="panel" style="margin-top:26px">
      <div class="panel-head">
        <div>
          <h2>Most Downloaded Materials</h2>
          <p>See which files and reference links your students use most.</p>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/index.php?sort=most_downloaded') ?>">Full Usage List</a>
      </div>
      <div class="resource-list">
        <?php foreach ($topMaterials as $tm): ?>
          <div class="resource-row">
            <div class="res-main">
              <div class="res-icon-col"><?= file_type_badge($tm['type'], $tm['file_name']) ?></div>
              <div class="res-body">
                <div class="res-head">
                  <span class="res-title"><?= e($tm['title']) ?></span>
                  <span class="chip blue"><?= e($tm['category']) ?></span>
                </div>
                <div class="res-meta">
                  <a href="<?= url('3-syllabus/view.php?course_id=' . (int)$tm['course_id']) ?>"><?= e($tm['subject_code']) ?> · <?= e($tm['section_code']) ?></a>
                </div>
              </div>
            </div>
            <div class="res-actions">
              <span class="dl-stat"><?= icon('download') ?> <span><?= number_format((int)$tm['download_count']) ?> <?= $tm['type'] === 'link' ? 'opens' : 'downloads' ?></span></span>
              <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/edit.php?id=' . (int)$tm['id']) ?>"><?= icon('edit') ?> Edit</a>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>
</div>
<?php
page_footer();
