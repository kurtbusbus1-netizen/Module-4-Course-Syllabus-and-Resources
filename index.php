<?php
// What this file does: Public landing page displaying live Module 4 counts and role overview with a Sign-in button.
// Who can use it: Public (anyone visiting http://localhost:8080/).
// What it uses: shared/bootstrap.php, current_term(), sis_logo(), and summary counts from subjects/courses/syllabi/resources.
require __DIR__ . '/shared/bootstrap.php';

$user = current_user();
$term = current_term();

$stats = [
    'subjects'  => (int)q_val("SELECT COUNT(*) FROM subjects"),
    'courses'   => (int)q_val("SELECT COUNT(*) FROM courses"),
    'published' => (int)q_val("SELECT COUNT(*) FROM syllabi WHERE status = 'published'"),
    'resources' => (int)q_val("SELECT COUNT(*) FROM resources WHERE status = 'active'"),
];

page_header('Home', 'public');
?>
<section class="lp-hero">
  <div class="wrap lp-hero-grid">
    <div>
      <span class="term-pill" style="margin-top:0">
        <?= sis_logo(24) ?>
        <span><?= e(school_name()) ?><?= $term ? ' · ' . e($term['name']) : '' ?></span>
      </span>
      <h1><span class="gold">Course Syllabus</span> &amp; Resource Management</h1>
      <p class="lp-lead">
        Module 4 of the Student Information System. Structure courses into ordered weekly units, manage grading breakdowns, publish syllabi, and distribute verified learning materials securely.
      </p>
      <div class="hero-actions">
        <?php if ($user): ?>
          <a class="btn btn-gold btn-lg" href="<?= url(home_for($user)) ?>">Open My Dashboard <?= icon('arrow') ?></a>
          <a class="btn btn-outline-light btn-lg" href="<?= url('4-resources/index.php') ?>"><?= icon('folder') ?> Learning Materials</a>
        <?php else: ?>
          <a class="btn btn-gold btn-lg" href="<?= url('1-accounts/login.php') ?>"><?= icon('login') ?> Sign in to Portal</a>
        <?php endif; ?>
      </div>
    </div>

    <div class="lp-emblem" aria-hidden="true">
      <?= sis_logo(220) ?>
    </div>
  </div>
</section>

<section class="lp-stats-wrap">
  <div class="wrap">
    <div class="lp-stats">
      <div><b><?= number_format($stats['subjects']) ?></b><span>Subjects</span></div>
      <div><b><?= number_format($stats['courses']) ?></b><span>Course Offerings</span></div>
      <div><b><?= number_format($stats['published']) ?></b><span>Published Syllabi</span></div>
      <div><b><?= number_format($stats['resources']) ?></b><span>Active Materials</span></div>
    </div>
  </div>
</section>

<section class="lp-section">
  <div class="wrap">
    <span class="kicker">Role-Based Academic Workflow</span>
    <h2 class="section-title" style="margin-top:4px">Built for Admins, Faculty, Chairs, the Dean, and Students</h2>
    <div class="lp-grid four">
      <div class="lp-card">
        <span class="chip red">Administrator</span>
        <h3>System &amp; Class Setup</h3>
        <p>Manage user accounts, academic terms, subjects with prerequisites, class offerings, schedules, seat limits, and the security audit log.</p>
      </div>
      <div class="lp-card">
        <span class="chip amber">Chair &amp; Dean</span>
        <h3>Two-Step Syllabus Approval</h3>
        <p>Department Chairs review syllabi in their department and forward them to the Dean for final approval and publishing—with self-approval blocked.</p>
      </div>
      <div class="lp-card">
        <span class="chip blue">Faculty</span>
        <h3>Syllabus &amp; Material Authoring</h3>
        <p>Draft syllabi or copy from a past semester, build 100%-validated grading tables, reorder weekly units, submit for review, and upload or archive materials.</p>
      </div>
      <div class="lp-card">
        <span class="chip green">Student</span>
        <h3>Unified Course View</h3>
        <p>Browse enrolled courses, receive live update alerts, print official syllabi with the SIS crest, view PDFs in-browser, and search materials by course, program, or section.</p>
      </div>
    </div>
  </div>
</section>
<?php
page_footer();
