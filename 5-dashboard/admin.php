<?php
// What this file does: Shows system-wide Module 4 statistics, course syllabus statuses, and recent audit activity.
// Who can use it: Admin only.
// What it uses: shared/bootstrap.php, subjects, courses, syllabi, resources, and audit_log tables.
require __DIR__ . '/../shared/bootstrap.php';

$admin = require_role('admin');
$term  = current_term();

$weekAgo = date('Y-m-d H:i:s', strtotime('-7 days'));

$stats = [
    'subjects'     => (int)q_val("SELECT COUNT(*) FROM subjects"),
    'courses'      => (int)q_val("SELECT COUNT(*) FROM courses"),
    'published'    => (int)q_val("SELECT COUNT(*) FROM syllabi WHERE status = 'published'"),
    'pending'      => (int)q_val("SELECT COUNT(*) FROM syllabi WHERE status IN ('pending_chair', 'pending_dean')"),
    'drafts'       => (int)q_val("SELECT COUNT(*) FROM syllabi WHERE status IN ('draft', 'returned')"),
    'active_res'   => (int)q_val("SELECT COUNT(*) FROM resources WHERE status = 'active'"),
    'archived_res' => (int)q_val("SELECT COUNT(*) FROM resources WHERE status = 'archived'"),
    'week_uploads' => (int)q_val("SELECT COUNT(*) FROM resources WHERE uploaded_at >= ?", [$weekAgo]),
    'downloads'    => (int)q_val("SELECT COALESCE(SUM(download_count), 0) FROM resources"),
];

$courses = q_all(
    "SELECT c.id, c.section_code, c.room, c.capacity, s.code AS subject_code, s.title AS subject_title,
            t.name AS term_name, u.name AS instructor_name,
            COALESCE(sy.status, 'draft') AS syllabus_status,
            (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.id) AS student_count,
            (SELECT COUNT(*) FROM course_meetings cm WHERE cm.course_id = c.id) AS meeting_count,
            (SELECT COUNT(*) FROM resources r WHERE r.course_id = c.id AND r.status = 'active') AS res_count
     FROM courses c
     JOIN subjects s ON s.id = c.subject_id
     JOIN terms t ON t.id = c.term_id
     JOIN users u ON u.id = c.instructor_id
     LEFT JOIN syllabi sy ON sy.course_id = c.id
     ORDER BY t.is_current DESC, s.code ASC
     LIMIT 10"
);

$recentAudit = q_all("SELECT * FROM audit_log ORDER BY id DESC LIMIT 8");

$heroActions = '<a class="btn btn-gold" href="' . url('2-terms-subjects/courses.php') . '">' . icon('plus') . ' Classes, Schedules &amp; Seats</a>'
    . '<a class="btn btn-ghost-light" href="' . url('2-terms-subjects/subjects.php') . '">' . icon('book') . ' Subjects Catalog</a>';

page_header('Admin Dashboard');
page_hero(
    'Admin',
    'Dashboard',
    'Overview of academic terms, subjects, course syllabi, and learning resources across Module 4.',
    $heroActions,
    $term ? '<div class="term-pill">' . icon('calendar') . ' Active Term: ' . e($term['name']) . '</div>' : ''
);
?>
<div class="wrap">
  <section class="stats six">
    <div class="stat">
      <small>Total Subjects</small>
      <b><?= number_format($stats['subjects']) ?></b>
      <span>In master catalog</span>
    </div>
    <div class="stat">
      <small>Course Offerings</small>
      <b><?= number_format($stats['courses']) ?></b>
      <span>Across all academic terms</span>
    </div>
    <div class="stat">
      <small>Syllabi (Pub / Pend / Draft)</small>
      <b><?= number_format($stats['published']) ?> <span style="font-size:17px;font-weight:700;color:var(--muted)">/ <?= number_format($stats['pending']) ?> / <?= number_format($stats['drafts']) ?></span></b>
      <span>Approved by Dept. Chairs &amp; Dean</span>
    </div>
    <div class="stat">
      <small>Active Resources</small>
      <b><?= number_format($stats['active_res']) ?></b>
      <span><span class="num"><?= number_format($stats['downloads']) ?></span> total student downloads</span>
    </div>
    <div class="stat">
      <small>Archived Resources</small>
      <b><?= number_format($stats['archived_res']) ?></b>
      <span>Preserved for faculty reference</span>
    </div>
    <div class="stat">
      <small>Uploads This Week</small>
      <b><?= number_format($stats['week_uploads']) ?></b>
      <span>Added in the last 7 days</span>
    </div>
  </section>

  <div class="two-col">
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Course Offerings &amp; Syllabus Status</h2>
          <p>Quickly review published vs draft syllabi and linked resources.</p>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= url('2-terms-subjects/courses.php') ?>">View All</a>
      </div>
      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>Course</th>
              <th>Instructor</th>
              <th>Syllabus</th>
              <th class="num">Seats</th>
              <th class="num">Resources</th>
              <th class="num">Manage</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$courses): ?>
              <tr class="empty-row"><td colspan="6">No course offerings created yet. Click "Classes, Schedules &amp; Seats" above to add one.</td></tr>
            <?php else: foreach ($courses as $c): ?>
              <tr>
                <td>
                  <span class="course-code"><?= e($c['subject_code']) ?> · <?= e($c['section_code']) ?></span><br>
                  <b style="color:var(--ink)"><?= e($c['subject_title']) ?></b>
                  <div class="muted" style="font-size:12px">
                    <?= e($c['term_name']) ?>
                    <?php if (!empty($c['room'])): ?> · <?= e($c['room']) ?><?php endif; ?>
                  </div>
                </td>
                <td><?= e($c['instructor_name']) ?></td>
                <td><?= status_chip($c['syllabus_status']) ?></td>
                <td class="num">
                  <?= (int)$c['student_count'] ?> / <?= (int)($c['capacity'] ?? 40) ?>
                  <div class="muted" style="font-size:11px"><?= (int)$c['meeting_count'] ?> slot(s)</div>
                </td>
                <td class="num"><?= (int)$c['res_count'] ?></td>
                <td class="num">
                  <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . (int)$c['id']) ?>">View Syllabus</a>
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
          <h2>Recent Activity</h2>
          <p>Latest system events.</p>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= url('1-accounts/audit.php') ?>">Full Log</a>
      </div>
      <div class="panel-body">
        <?php if (!$recentAudit): ?>
          <p class="muted" style="margin:0">No activity recorded yet.</p>
        <?php else: ?>
          <ul class="timeline">
            <?php foreach ($recentAudit as $ev): ?>
              <li>
                <span class="t-dot"></span>
                <div>
                  <b style="color:var(--ink)"><?= e($ev['user_name']) ?></b>
                  <code><?= e($ev['action']) ?></code>
                  <?php if ($ev['entity']): ?>
                    <span class="muted" style="font-size:12.5px">on <?= e($ev['entity']) ?><?= $ev['entity_id'] ? ' #' . (int)$ev['entity_id'] : '' ?></span>
                  <?php endif; ?>
                  <div class="muted num" style="font-size:11.5px;margin-top:2px"><?= e(fmt_datetime($ev['created_at'])) ?></div>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </section>
  </div>
</div>
<?php
page_footer();
