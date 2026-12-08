<?php
// What this file does: Displays the student's unread updates, enrolled current-term courses, and recently added materials.
// Who can use it: Student only.
// What it uses: shared/bootstrap.php, shared/notifications.php, enrollments, courses, syllabi, and resources tables.
require __DIR__ . '/../shared/bootstrap.php';

$student     = require_role('student');
$sid         = (int)$student['id'];
$stuProgId   = (int)($student['program_id'] ?? 0);
$stuProgCode = (string)($student['program_code'] ?? '');
$term        = current_term();
$weekAgo     = date('Y-m-d H:i:s', strtotime('-7 days'));

$allEnrolled = $stuProgId > 0 ? q_all(
    "SELECT c.id, c.section_code, c.term_id,
            s.code AS subject_code, s.title AS subject_title, s.units AS subject_units,
            t.name AS term_name, t.is_current AS term_is_current,
            u.name AS instructor_name,
            COALESCE(sy.status, 'draft') AS syllabus_status,
            CASE WHEN sy.status = 'published'
                 THEN (SELECT COUNT(*) FROM resources r WHERE r.course_id = c.id AND r.status = 'active')
                 ELSE 0 END AS resource_count,
            CASE WHEN sy.status = 'published'
                 THEN (SELECT COUNT(*) FROM resources r WHERE r.course_id = c.id AND r.status = 'active' AND r.uploaded_at >= ?)
                 ELSE 0 END AS new_count
     FROM enrollments e
     JOIN courses c ON c.id = e.course_id
     JOIN subjects s ON s.id = c.subject_id
     JOIN terms t ON t.id = c.term_id
     JOIN users u ON u.id = c.instructor_id
     LEFT JOIN syllabi sy ON sy.course_id = c.id
     WHERE e.student_id = ? AND c.program_id = ?
     ORDER BY t.is_current DESC, t.start_date DESC, s.code ASC",
    [$weekAgo, $sid, $stuProgId]
) : [];

$currentCourses = [];
$pastCourses    = [];
foreach ($allEnrolled as $course) {
    if ($term && (int)$course['term_id'] === (int)$term['id']) {
        $currentCourses[] = $course;
    } else {
        $pastCourses[] = $course;
    }
}

$recentMaterials = $stuProgId > 0 ? q_all(
    "SELECT r.*, s.code AS subject_code, c.section_code, u.name AS uploader_name
     FROM resources r
     JOIN courses c ON c.id = r.course_id
     JOIN subjects s ON s.id = c.subject_id
     JOIN enrollments e ON e.course_id = c.id
     JOIN syllabi sy ON sy.course_id = c.id
     LEFT JOIN users u ON u.id = r.uploaded_by
     WHERE e.student_id = ? AND c.program_id = ? AND r.status = 'active' AND sy.status = 'published'
     ORDER BY r.uploaded_at DESC, r.id DESC
     LIMIT 8",
    [$sid, $stuProgId]
) : [];

$unreadNotifs      = get_visible_notifications($student, 3, true);
$totalUnreadNotifs = unread_notification_count($sid);

$heroActions = '<a class="btn btn-gold" href="' . url('4-resources/index.php') . '">' . icon('search') . ' Browse All Materials</a>';

page_header('Student Portal');
page_hero(
    'Welcome,',
    $student['name'],
    'Open your enrolled courses to read published syllabi, view weekly units, and download learning materials.',
    $heroActions,
    $term ? '<div class="term-pill">' . icon('calendar') . ' Current Term: ' . e($term['name']) . ($stuProgCode !== '' ? ' · Program: ' . e($stuProgCode) : '') . '</div>' : ''
);
?>
<div class="wrap">
  <?php if ($unreadNotifs): ?>
    <section class="panel" style="margin-top:20px">
      <div class="panel-head">
        <div>
          <h2><?= icon('bell') ?> New Updates (<span class="num"><?= $totalUnreadNotifs ?></span>)</h2>
          <p>Recently posted materials and published syllabi in your enrolled classes.</p>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= url('1-accounts/notifications.php') ?>">View All Notifications</a>
      </div>
      <div class="resource-list">
        <?php foreach ($unreadNotifs as $n): ?>
          <div class="notif-row is-unread">
            <div style="display:flex;gap:12px;align-items:flex-start;min-width:0;flex:1">
              <span class="notif-dot" aria-hidden="true"></span>
              <div style="min-width:0;flex:1">
                <b style="color:var(--ink)"><?= e($n['title']) ?></b>
                <p class="res-desc" style="margin-top:2px"><?= e($n['message']) ?></p>
              </div>
            </div>
            <?php if ($n['link'] !== ''): ?>
              <form method="post" action="<?= url('1-accounts/notifications.php') ?>" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="open">
                <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                <button class="btn btn-red btn-sm" type="submit">Open</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>
  <!-- Current Term Enrolled Courses -->
  <section style="margin-top:24px">
    <span class="kicker"><?= e($term ? $term['name'] : 'Enrolled') ?></span>
    <h2 class="section-title">My Courses</h2>

    <?php if (!$currentCourses): ?>
      <div class="panel">
        <div class="panel-body" style="text-align:center;padding:36px">
          <p class="muted" style="margin:0">
            You are not enrolled in any <?= e($stuProgCode !== '' ? $stuProgCode . ' ' : '') ?>courses for the current term yet. Please contact the administrator to be enrolled.
          </p>
        </div>
      </div>
    <?php else: ?>
      <div class="course-grid">
        <?php foreach ($currentCourses as $c): ?>
          <article class="course-card">
            <div class="course-card-top">
              <span class="course-code"><?= e($c['subject_code']) ?> · <?= e($c['section_code']) ?></span>
              <div style="display:flex;gap:6px;align-items:center">
                <?php if ((int)$c['new_count'] > 0): ?>
                  <span class="chip new-badge"><?= (int)$c['new_count'] ?> New</span>
                <?php endif; ?>
                <?php if ($c['syllabus_status'] === 'published'): ?>
                  <span class="chip green">Syllabus Ready</span>
                <?php else: ?>
                  <span class="chip gray">Syllabus Pending</span>
                <?php endif; ?>
              </div>
            </div>

            <div>
              <h3><?= e($c['subject_title']) ?></h3>
              <div class="muted" style="font-size:13px;margin-top:4px"><?= e($c['instructor_name']) ?></div>
            </div>

            <div class="course-meta">
              <span><?= icon('folder') ?> <b class="num"><?= (int)$c['resource_count'] ?></b> material<?= (int)$c['resource_count'] === 1 ? '' : 's' ?></span>
              <span><?= icon('cap') ?> <b class="num"><?= rtrim(rtrim(number_format((float)$c['subject_units'], 1), '0'), '.') ?></b> units</span>
            </div>

            <div class="course-card-foot">
              <a class="btn btn-red btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . (int)$c['id'] . '&tab=syllabus') ?>"><?= icon('book') ?> Syllabus</a>
              <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . (int)$c['id'] . '&tab=resources') ?>"><?= icon('folder') ?> Resources</a>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- Recently Added Materials -->
  <section class="panel" style="margin-top:28px">
    <div class="panel-head">
      <div>
        <h2>Recently Added Materials</h2>
        <p>Latest files and reference links uploaded across your enrolled courses.</p>
      </div>
      <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/index.php') ?>">Search All</a>
    </div>

    <div class="resource-list">
      <?php if (!$recentMaterials): ?>
        <div class="res-empty">No learning materials have been posted yet for your courses.</div>
      <?php else: foreach ($recentMaterials as $r): ?>
        <article class="resource-row">
          <div class="res-main">
            <div class="res-icon-col">
              <?= file_type_badge($r['type'], $r['file_name']) ?>
            </div>
            <div class="res-body">
              <div class="res-head">
                <span class="res-title"><?= e($r['title']) ?></span>
                <?php if (is_new_resource($r['uploaded_at'])): ?>
                  <span class="chip new-badge">New</span>
                <?php endif; ?>
                <span class="chip blue"><?= e($r['category']) ?></span>
              </div>
              <div class="res-meta">
                <a href="<?= url('3-syllabus/view.php?course_id=' . (int)$r['course_id']) ?>"><?= e($r['subject_code']) ?> · <?= e($r['section_code']) ?></a>
                <span class="res-sep">•</span>
                <span><?= e($r['uploader_name'] ?? 'Instructor') ?></span>
                <span class="res-sep">•</span>
                <span class="num"><?= e(fmt_date($r['uploaded_at'])) ?></span>
                <span class="res-sep">•</span>
                <span class="num"><?= $r['type'] === 'link' ? 'External Link' : e(format_bytes((int)$r['file_size'])) ?></span>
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
          </div>
        </article>
      <?php endforeach; endif; ?>
    </div>
  </section>

  <?php if ($pastCourses): ?>
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Previous Terms</h2>
          <p>Read-only archive of courses from earlier semesters.</p>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>Course</th>
              <th>Term</th>
              <th>Instructor</th>
              <th class="num">Materials</th>
              <th class="num">Open</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pastCourses as $pc): ?>
              <tr>
                <td><span class="course-code"><?= e($pc['subject_code']) ?></span> <b><?= e($pc['subject_title']) ?></b></td>
                <td><?= e($pc['term_name']) ?></td>
                <td class="muted"><?= e($pc['instructor_name']) ?></td>
                <td class="num"><?= (int)$pc['resource_count'] ?></td>
                <td class="num">
                  <a class="btn btn-ghost btn-sm" href="<?= url('3-syllabus/view.php?course_id=' . (int)$pc['id']) ?>">View Course</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  <?php endif; ?>
</div>
<?php
page_footer();
