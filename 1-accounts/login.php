<?php
// What this file does: Signs users into Module 4 with email/password verification and demo quick-fill buttons.
// Who can use it: Public (redirects already signed-in users to their dashboard).
// What it uses: shared/bootstrap.php, attempt_login(), verify_csrf(), and sis_logo().
require __DIR__ . '/../shared/bootstrap.php';

if ($user = current_user()) {
    redirect(home_for($user));
}

$error = null;
if (is_post()) {
    verify_csrf();
    $error = attempt_login(input('email'), (string)($_POST['password'] ?? ''));
    if ($error === null) {
        flash('ok', 'Welcome back, ' . current_user()['name'] . '!');
        redirect(home_for(current_user()));
    }
}

page_header('Log in', 'public');
?>
<section class="auth">
  <?= wave_bg() ?>
  <div class="wrap">
    <div class="auth-shell">
      <div class="auth-copy">
        <?= sis_logo(88) ?>
        <h1><span class="gold">Course Syllabus</span> &amp; Resource Hub</h1>
        <p>Student Information System — Module 4. Organize academic courses, structured weekly units, and verified learning materials in one place.</p>
        <ul class="auth-points">
          <li><?= icon('check') ?> Draft &amp; published syllabus visibility controls</li>
          <li><?= icon('check') ?> Drag-and-drop weekly topic unit ordering</li>
          <li><?= icon('check') ?> Secure PDF, DOCX, PPTX &amp; reference management</li>
        </ul>
      </div>

      <div class="auth-card">
        <h2>Sign in</h2>
        <p class="muted" style="margin:0 0 8px">Log in using your Student Information System account.</p>

        <?php if ($error): ?>
          <div class="notice bad" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" novalidate>
          <?= csrf_field() ?>
          <div class="field">
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" value="<?= old('email') ?>" placeholder="name@sis.demo" autocomplete="username" required autofocus>
          </div>
          <div class="field">
            <label for="password">Password</label>
            <input id="password" name="password" type="password" placeholder="Enter your password" autocomplete="current-password" required>
          </div>
          <button class="btn btn-red btn-lg" type="submit">Log in <?= icon('arrow') ?></button>
        </form>

        <div class="demo-box">
          <b>Demo Accounts (Click to Fill)</b>
          <div class="demo-pills">
            <button type="button" class="demo-pill" data-fill-email="admin@sis.demo" data-fill-pass="Admin123">Admin</button>
            <button type="button" class="demo-pill" data-fill-email="dean@sis.demo" data-fill-pass="Dean123">Dean</button>
            <button type="button" class="demo-pill" data-fill-email="chair.cs@sis.demo" data-fill-pass="Chair123">Chair (CS)</button>
            <button type="button" class="demo-pill" data-fill-email="chair@sis.demo" data-fill-pass="Chair123">Chair (IT)</button>
            <button type="button" class="demo-pill" data-fill-email="elena.lim@sis.demo" data-fill-pass="Faculty123">Faculty (CS)</button>
            <button type="button" class="demo-pill" data-fill-email="marco.cruz@sis.demo" data-fill-pass="Faculty123">Faculty (IT)</button>
            <button type="button" class="demo-pill" data-fill-email="maria.santos@student.demo" data-fill-pass="Student123">Student (CS)</button>
            <button type="button" class="demo-pill" data-fill-email="john.delacruz@student.demo" data-fill-pass="Student123">Student (IT)</button>
            <button type="button" class="demo-pill" data-fill-email="paolo.garcia@student.demo" data-fill-pass="Student123">Student (not enrolled)</button>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>
<?php
page_footer();
