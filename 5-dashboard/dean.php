<?php
// What this file does: Displays the Dean's final syllabus approval queue (pending_dean), college-wide syllabus stats, and most used materials.
// Who can use it: Dean only.
// What it uses: shared/bootstrap.php, syllabi, courses, subjects, users, and resources tables.
require __DIR__ . '/../shared/bootstrap.php';

$dean = require_role('dean');
$term = current_term();

$stats = [
    'pending_dean'  => (int)q_val("SELECT COUNT(*) FROM syllabi WHERE status = 'pending_dean'"),
    'pending_chair' => (int)q_val("SELECT COUNT(*) FROM syllabi WHERE status = 'pending_chair'"),
    'published'     => (int)q_val("SELECT COUNT(*) FROM syllabi WHERE status = 'published'"),
    'downloads'     => (int)q_val("SELECT COALESCE(SUM(download_count), 0) FROM resources"),
];

$pendingList = q_all(
    "SELECT sy.id AS syllabus_id, sy.course_id, sy.current_version, sy.chair_approved_at, sy.overview,
            c.section_code, s.code AS subject_code, s.title AS subject_title, s.department AS subject_department,
            t.name AS term_name, u.name AS instructor_name,
            ch.name AS chair_name,
            (SELECT COUNT(*) FROM units un WHERE un.syllabus_id = sy.id) AS unit_count
     FROM syllabi sy
     JOIN courses c ON c.id = sy.course_id
     JOIN subjects s ON s.id = c.subject_id
     JOIN terms t ON t.id = c.term_id
     JOIN users u ON u.id = c.instructor_id
     LEFT JOIN users ch ON ch.id = sy.chair_approved_by
     WHERE sy.status = 'pending_dean'
     ORDER BY sy.chair_approved_at ASC, sy.id ASC"
);

$topDownloads = q_all(
    "SELECT r.id, r.title, r.type, r.file_name, r.download_count, r.course_id,
            s.code AS subject_code, s.department AS subject_department, c.section_code
     FROM resources r
     JOIN courses c ON c.id = r.course_id
     JOIN subjects s ON s.id = c.subject_id
     WHERE r.status = 'active'
     ORDER BY r.download_count DESC, r.uploaded_at DESC
     LIMIT 6"
);

$heroActions = '<a class="btn btn-gold" href="' . url('3-syllabus/approvals.php') . '">' . icon('check-circle') . ' Open Final Approval Queue</a>';

page_header('Dean Dashboard');
page_hero(
    "Dean's",
    'Overview',
    'Give final approval to Chair-endorsed syllabi across all departments before publishing them to students.',
    $heroActions,
    $term ? '<div class="term-pill">' . icon('calendar') . ' Active Term: ' . e($term['name']) . ' · Final Approver</div>' : ''
);
?>
<div class="wrap">
  <section class="stats">
    <div class="stat">
      <small>Awaiting Dean Approval</small>
      <b><?= number_format($stats['pending_dean']) ?></b>
      <span>Endorsed by Dept. Chairs</span>
    </div>
    <div class="stat">
      <small>At Chair Review</small>
      <b><?= number_format($stats['pending_chair']) ?></b>
      <span>In first-stage review</span>
    </div>
    <div class="stat">
      <small>Published Syllabi</small>
      <b><?= number_format($stats['published']) ?></b>
      <span>Live for students</span>
    </div>
    <div class="stat">
      <small>Total Material Downloads</small>
      <b><?= number_format($stats['downloads']) ?></b>
      <span>Across all departments</span>
    </div>
  </section>

  <div class="two-col">
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Syllabi Waiting for Final Dean Approval</h2>
          <p>Already reviewed by Department Chairs. Approving here publishes the syllabus to students.</p>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/approvals.php') ?>">All Syllabi</a>
      </div>

      <div class="resource-list">
        <?php if (!$pendingList): ?>
          <div class="res-empty">All caught up! No syllabi are currently awaiting Dean approval.</div>
        <?php else: foreach ($pendingList as $p): ?>
          <article class="resource-row">
            <div class="res-main">
              <div class="res-icon-col"><span class="ver-badge">v<?= (int)$p['current_version'] ?></span></div>
              <div class="res-body">
                <div class="res-head">
                  <span class="course-code"><?= e($p['subject_code']) ?> · <?= e($p['section_code']) ?></span>
                  <span class="res-title"><?= e($p['subject_title']) ?></span>
                  <span class="chip gray"><?= e($p['subject_department']) ?></span>
                  <?= status_chip('pending_dean') ?>
                </div>
                <div class="res-meta">
                  <span>Instructor: <b><?= e($p['instructor_name']) ?></b></span>
                  <?php if (!empty($p['chair_name'])): ?>
                    <span class="res-sep">•</span>
                    <span>Chair Endorsed: <b><?= e($p['chair_name']) ?></b></span>
                  <?php endif; ?>
                  <span class="res-sep">•</span>
                  <span><?= e($p['term_name']) ?></span>
                  <span class="res-sep">•</span>
                  <span><b class="num"><?= (int)$p['unit_count'] ?></b> unit(s)</span>
                </div>
              </div>
            </div>
            <div class="res-actions">
              <a class="btn btn-red btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . (int)$p['course_id']) ?>"><?= icon('eye') ?> Review &amp; Publish</a>
            </div>
          </article>
        <?php endforeach; endif; ?>
      </div>
    </section>

    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Most Used Materials</h2>
          <p>Highest student downloads across all departments.</p>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/index.php?sort=most_downloaded') ?>">View All</a>
      </div>
      <div class="resource-list">
        <?php if (!$topDownloads): ?>
          <div class="res-empty">No downloads recorded yet.</div>
        <?php else: foreach ($topDownloads as $td): ?>
          <div class="resource-row" style="padding:12px 18px">
            <div class="res-main" style="gap:10px">
              <div class="res-icon-col"><?= file_type_badge($td['type'], $td['file_name']) ?></div>
              <div class="res-body">
                <span class="res-title" style="font-size:13.5px"><?= e($td['title']) ?></span>
                <div class="res-meta">
                  <span><?= e($td['subject_code']) ?> · <?= e($td['section_code']) ?> (<?= e($td['subject_department']) ?>)</span>
                </div>
              </div>
            </div>
            <span class="dl-stat"><?= icon('download') ?> <span><?= number_format((int)$td['download_count']) ?></span></span>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </section>
  </div>
</div>
<?php
page_footer();
