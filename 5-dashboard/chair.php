<?php
// What this file does: Displays the Department Chair's pending syllabus approval queue, syllabus counts, and top downloaded materials.
// Who can use it: Department Chair only.
// What it uses: shared/bootstrap.php, syllabi, courses, subjects, and resources tables.
require __DIR__ . '/../shared/bootstrap.php';

$chair         = require_role('chair');
$chairProgId   = (int)($chair['program_id'] ?? 0);
$chairProgCode = (string)($chair['program_code'] ?? '');
$term          = current_term();

$progJoin = "FROM syllabi sy JOIN courses c ON c.id = sy.course_id";
$stats = [
    'pending'   => $chairProgId > 0 ? (int)q_val("SELECT COUNT(*) $progJoin WHERE c.program_id = ? AND sy.status = 'pending_chair'", [$chairProgId]) : 0,
    'dean'      => $chairProgId > 0 ? (int)q_val("SELECT COUNT(*) $progJoin WHERE c.program_id = ? AND sy.status = 'pending_dean'", [$chairProgId]) : 0,
    'published' => $chairProgId > 0 ? (int)q_val("SELECT COUNT(*) $progJoin WHERE c.program_id = ? AND sy.status = 'published'", [$chairProgId]) : 0,
    'downloads' => $chairProgId > 0 ? (int)q_val(
        "SELECT COALESCE(SUM(r.download_count), 0)
         FROM resources r
         JOIN courses c ON c.id = r.course_id
         WHERE c.program_id = ?",
        [$chairProgId]
    ) : 0,
];

$pendingList = $chairProgId > 0 ? q_all(
    "SELECT sy.id AS syllabus_id, sy.course_id, sy.current_version, sy.submitted_at, sy.overview,
            c.section_code, s.code AS subject_code, s.title AS subject_title,
            t.name AS term_name, u.name AS instructor_name,
            (SELECT COUNT(*) FROM units un WHERE un.syllabus_id = sy.id) AS unit_count
     FROM syllabi sy
     JOIN courses c ON c.id = sy.course_id
     JOIN subjects s ON s.id = c.subject_id
     JOIN terms t ON t.id = c.term_id
     JOIN users u ON u.id = c.instructor_id
     WHERE c.program_id = ? AND sy.status = 'pending_chair'
     ORDER BY sy.submitted_at ASC, sy.id ASC",
    [$chairProgId]
) : [];

$topDownloads = $chairProgId > 0 ? q_all(
    "SELECT r.id, r.title, r.type, r.file_name, r.download_count, r.course_id,
            s.code AS subject_code, c.section_code
     FROM resources r
     JOIN courses c ON c.id = r.course_id
     JOIN subjects s ON s.id = c.subject_id
     WHERE r.status = 'active' AND c.program_id = ?
     ORDER BY r.download_count DESC, r.uploaded_at DESC
     LIMIT 6",
    [$chairProgId]
) : [];

$heroActions = '<a class="btn btn-gold" href="' . url('3-syllabus/approvals.php') . '">' . icon('check-circle') . ' Open Approval Queue</a>';
$heroPills   = ($term ? '<div class="term-pill">' . icon('calendar') . ' Active Term: ' . e($term['name']) . ' · Program: ' . e($chairProgCode ?: 'Unassigned') . '</div>' : '');

page_header('Department Chair Dashboard · ' . ($chairProgCode ?: 'Chair'));
page_hero(
    'Department Chair',
    'Overview',
    'Review faculty-submitted syllabi for the ' . ($chairProgCode ?: 'assigned') . ' program and endorse them to the Dean for final publishing.',
    $heroActions,
    $heroPills
);
?>
<div class="wrap">
  <section class="stats">
    <div class="stat">
      <small>Awaiting Approval</small>
      <b><?= number_format($stats['pending']) ?></b>
      <span>Submitted by faculty</span>
    </div>
    <div class="stat">
      <small>Forwarded to Dean</small>
      <b><?= number_format($stats['dean']) ?></b>
      <span>Awaiting final Dean approval</span>
    </div>
    <div class="stat">
      <small>Published Syllabi</small>
      <b><?= number_format($stats['published']) ?></b>
      <span>Live for students</span>
    </div>
    <div class="stat">
      <small>Total Resource Downloads</small>
      <b><?= number_format($stats['downloads']) ?></b>
      <span>Files &amp; reference opens</span>
    </div>
  </section>

  <div class="two-col">
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Syllabi Waiting for Your Approval</h2>
          <p>Review content, grading 100% weights, and weekly units before publishing.</p>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/approvals.php') ?>">All Syllabi</a>
      </div>

      <div class="resource-list">
        <?php if (!$pendingList): ?>
          <div class="res-empty">All caught up! No syllabi are currently awaiting approval.</div>
        <?php else: foreach ($pendingList as $p): ?>
          <article class="resource-row">
            <div class="res-main">
              <div class="res-icon-col"><span class="ver-badge">v<?= (int)$p['current_version'] ?></span></div>
              <div class="res-body">
                <div class="res-head">
                  <span class="course-code"><?= e($p['subject_code']) ?> · <?= e($p['section_code']) ?></span>
                  <span class="res-title"><?= e($p['subject_title']) ?></span>
                  <?= status_chip('pending_chair') ?>
                </div>
                <div class="res-meta">
                  <span>Instructor: <b><?= e($p['instructor_name']) ?></b></span>
                  <span class="res-sep">•</span>
                  <span><?= e($p['term_name']) ?></span>
                  <span class="res-sep">•</span>
                  <span><b class="num"><?= (int)$p['unit_count'] ?></b> unit(s)</span>
                </div>
              </div>
            </div>
            <div class="res-actions">
              <a class="btn btn-red btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . (int)$p['course_id']) ?>"><?= icon('eye') ?> Review &amp; Decide</a>
            </div>
          </article>
        <?php endforeach; endif; ?>
      </div>
    </section>

    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Most Used Materials</h2>
          <p>Highest student downloads across courses.</p>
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
                  <span><?= e($td['subject_code']) ?> · <?= e($td['section_code']) ?></span>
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
