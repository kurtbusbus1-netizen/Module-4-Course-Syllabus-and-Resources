<?php
// What this file does: Lets any signed-in user update their display name or change their password.
// Who can use it: All signed-in roles (Admin, Department Chair, Faculty, Student).
// What it uses: shared/bootstrap.php, validate_person_name(), validate_password(), and users table.
require __DIR__ . '/../shared/bootstrap.php';

$user = require_login();
$error = null;

if (is_post()) {
    verify_csrf();
    $action = input('action');

    if ($action === 'profile') {
        $nameCheck = validate_person_name(input('name'));
        if (!$nameCheck['ok']) {
            $error = $nameCheck['error'];
        } else {
            $newName = $nameCheck['value'];
            q("UPDATE users SET name = ? WHERE id = ?", [$newName, (int)$user['id']]);
            audit('update_profile', 'user', (int)$user['id'], ['name' => $newName]);
            flash('ok', 'Your profile name was updated.');
            redirect('1-accounts/account.php');
        }
    } elseif ($action === 'password') {
        $currentPass = (string)($_POST['current_password'] ?? '');
        $newPass     = (string)($_POST['new_password'] ?? '');
        $confirmPass = (string)($_POST['confirm_password'] ?? '');

        $row       = q_one("SELECT password_hash FROM users WHERE id = ?", [(int)$user['id']]);
        $passCheck = validate_password($newPass, 'New password');
        if (!$row || !password_verify($currentPass, $row['password_hash'])) {
            $error = 'Your current password is incorrect.';
        } elseif (!$passCheck['ok']) {
            $error = $passCheck['error'];
        } elseif ($newPass !== $confirmPass) {
            $error = 'New password and confirmation do not match.';
        } else {
            q("UPDATE users SET password_hash = ? WHERE id = ?", [password_hash($newPass, PASSWORD_DEFAULT), (int)$user['id']]);
            audit('change_password', 'user', (int)$user['id']);
            flash('ok', 'Your password has been changed.');
            redirect('1-accounts/account.php');
        }
    }
}

page_header('My Account');
page_hero('My', 'Account', 'Manage your profile details and password. Sessions automatically sign out after 30 minutes of inactivity.');
?>
<div class="wrap">
  <?php if ($error): ?>
    <div class="notice bad" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <div class="two-col even">
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Profile Information</h2>
          <p>Your account identity across Module 4.</p>
        </div>
        <?= status_chip($user['role']) ?>
      </div>
      <div class="panel-body">
        <div style="display:flex;align-items:center;gap:16px;margin-bottom:20px">
          <span class="avatar"><?= e(user_initials($user['name'])) ?></span>
          <div>
            <b style="font-size:18px;display:block;color:var(--ink)"><?= e($user['name']) ?></b>
            <span class="muted"><?= e($user['email']) ?></span>
            <?php if (!empty($user['program_code'])): ?>
              <div style="margin-top:6px"><span class="chip blue"><?= e(user_program_label($user)) ?></span></div>
            <?php endif; ?>
          </div>
        </div>

        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="profile">
          <div class="field">
            <label for="name">Full Name</label>
            <input id="name" name="name" type="text" minlength="2" maxlength="60" data-person-name value="<?= old('name', $user['name']) ?>" required>
            <span class="hint">2–60 characters; letters, spaces, apostrophes, periods, and hyphens only (no numbers).</span>
          </div>
          <div class="field" style="margin-top:14px">
            <label for="email-readonly">Email Address</label>
            <input id="email-readonly" type="email" value="<?= e($user['email']) ?>" disabled>
            <span class="hint">Contact an administrator to change your email, role, or program.</span>
          </div>
          <div class="field" style="margin-top:14px">
            <label for="program-readonly">Assigned Program</label>
            <input id="program-readonly" type="text" value="<?= e(!empty($user['program_code']) ? user_program_label($user) : 'None (System / College-wide role)') ?>" disabled>
          </div>
          <div class="form-actions">
            <button class="btn btn-red" type="submit">Save Profile</button>
          </div>
        </form>
      </div>
    </section>

    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Change Password</h2>
          <p>Use at least 8 characters with letters and numbers.</p>
        </div>
      </div>
      <div class="panel-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="password">
          <div class="field">
            <label for="current_password">Current Password</label>
            <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
          </div>
          <div class="field" style="margin-top:14px">
            <label for="new_password">New Password</label>
            <input id="new_password" name="new_password" type="password" autocomplete="new-password" minlength="8" required>
          </div>
          <div class="field" style="margin-top:14px">
            <label for="confirm_password">Confirm New Password</label>
            <input id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" required>
          </div>
          <div class="form-actions">
            <button class="btn btn-red" type="submit">Update Password</button>
          </div>
        </form>
      </div>
    </section>
  </div>
</div>
<?php
page_footer();
