<?php
// What this file does: Creates, edits, searches, resets passwords for, and deletes user accounts with Program assignment.
// Who can use it: Admin only.
// What it uses: shared/bootstrap.php, validate_person_name(), validate_password(), escape_like(), users, and programs tables.
require __DIR__ . '/../shared/bootstrap.php';

$admin   = require_role('admin');
$error   = null;
$editId  = parse_positive_id($_GET['edit'] ?? 0);
$editing = $editId > 0 ? q_one("SELECT id, name, email, role, program_id, department FROM users WHERE id = ?", [$editId]) : null;

$programsList = q_all("SELECT id, code, name FROM programs ORDER BY code ASC");
$programById  = [];
$programOpts  = ['' => '— None (Admin / Dean only) —'];
foreach ($programsList as $p) {
    $programById[(int)$p['id']] = $p;
    $programOpts[(int)$p['id']] = $p['code'] . ' — ' . $p['name'];
}

if (is_post()) {
    verify_csrf();
    $action = input('action');

    if ($action === 'save') {
        $id         = parse_positive_id($_POST['id'] ?? 0);
        $nameCheck  = validate_person_name(input('name'));
        $emailCheck = validate_email_address(input('email'));
        $email      = $emailCheck['value'];
        $role       = input('role');
        $progId     = parse_positive_id($_POST['program_id'] ?? 0);
        $password   = (string)($_POST['password'] ?? '');

        $needsProgram = in_array($role, ['student', 'faculty', 'chair'], true);
        if (!$needsProgram) {
            $progId = 0;
        }
        $selectedProg = $progId > 0 ? ($programById[$progId] ?? null) : null;
        $department   = $selectedProg ? program_to_department((string)$selectedProg['code']) : '';

        $passCheck = ($id === 0 || $password !== '')
            ? validate_password($password, $id === 0 ? 'Password' : 'Replacement password')
            : ['ok' => true, 'error' => ''];

        if (!$nameCheck['ok']) {
            $error = $nameCheck['error'];
        } elseif (!$emailCheck['ok']) {
            $error = $emailCheck['error'];
        } elseif (!in_array($role, ['admin', 'dean', 'chair', 'faculty', 'student'], true)) {
            $error = 'Please select a valid user role.';
        } elseif ($needsProgram && !$selectedProg) {
            $error = 'Please assign a valid Program (e.g., BSCS or BSIT) for Student, Faculty, and Department Chair accounts.';
        } elseif (!$passCheck['ok']) {
            $error = $passCheck['error'];
        } else {
            $name      = $nameCheck['value'];
            $progParam = $selectedProg ? (int)$selectedProg['id'] : null;

            // If editing an existing user and changing their program, ensure they have no conflicting courses/enrollments
            if ($id > 0 && $progParam !== null) {
                $existingUser = q_one("SELECT role, program_id FROM users WHERE id = ?", [$id]);
                if ($existingUser && (int)($existingUser['program_id'] ?? 0) !== $progParam) {
                    $conflictCourses = (int)q_val(
                        "SELECT COUNT(*) FROM courses WHERE instructor_id = ? AND program_id IS NOT NULL AND program_id <> ?",
                        [$id, $progParam]
                    );
                    $conflictEnrolls = (int)q_val(
                        "SELECT COUNT(*) FROM enrollments e JOIN courses c ON c.id = e.course_id WHERE e.student_id = ? AND c.program_id IS NOT NULL AND c.program_id <> ?",
                        [$id, $progParam]
                    );
                    if ($conflictCourses > 0) {
                        $error = 'Cannot change this faculty member\'s program while they are still assigned to ' . $conflictCourses . ' course(s) in another program. Reassign those courses first.';
                    } elseif ($conflictEnrolls > 0) {
                        $error = 'Cannot change this student\'s program while they are still enrolled in ' . $conflictEnrolls . ' course(s) from another program. Remove those enrollments first.';
                    }
                }
            }

            if ($error === null) {
                try {
                    if ($id > 0) {
                        if ($id === (int)$admin['id'] && $role !== 'admin') {
                            $error = 'You cannot remove your own Administrator role.';
                        } else {
                            q(
                                "UPDATE users SET name = ?, email = ?, role = ?, program_id = ?, department = ? WHERE id = ?",
                                [$name, $email, $role, $progParam, $department, $id]
                            );
                            if ($password !== '') {
                                q("UPDATE users SET password_hash = ? WHERE id = ?", [password_hash($password, PASSWORD_DEFAULT), $id]);
                            }
                            audit('update_user', 'user', $id, [
                                'email'   => $email,
                                'role'    => $role,
                                'program' => $selectedProg ? $selectedProg['code'] : null,
                            ]);
                            flash('ok', "Account updated for $name.");
                            redirect('1-accounts/users.php');
                        }
                    } else {
                        q(
                            "INSERT INTO users (name, email, password_hash, role, program_id, department) VALUES (?, ?, ?, ?, ?, ?)",
                            [$name, $email, password_hash($password, PASSWORD_DEFAULT), $role, $progParam, $department]
                        );
                        $newId = (int)db()->lastInsertId();
                        audit('create_user', 'user', $newId, [
                            'email'   => $email,
                            'role'    => $role,
                            'program' => $selectedProg ? $selectedProg['code'] : null,
                        ]);
                        flash('ok', "Account created for $name.");
                        redirect('1-accounts/users.php');
                    }
                } catch (PDOException $ex) {
                    $error = 'That email address is already registered to another user.';
                }
            }
        }
    } elseif ($action === 'delete') {
        $id = parse_positive_id($_POST['id'] ?? 0);
        if ($id === (int)$admin['id']) {
            flash('error', 'You cannot delete your own account while signed in.');
        } else {
            $assignedCourses = (int)q_val("SELECT COUNT(*) FROM courses WHERE instructor_id = ?", [$id]);
            if ($assignedCourses > 0) {
                flash('error', 'Cannot delete this faculty account because they are still assigned to ' . $assignedCourses . ' course offering(s). Reassign those courses first.');
            } else {
                $target = q_one("SELECT name, email FROM users WHERE id = ?", [$id]);
                if ($target) {
                    q("DELETE FROM users WHERE id = ?", [$id]);
                    audit('delete_user', 'user', $id, ['email' => $target['email']]);
                    flash('ok', 'Account removed for ' . $target['name'] . '.');
                }
            }
        }
        redirect('1-accounts/users.php');
    }
}

$roleFilter = input('role');
$progFilter = parse_positive_id($_GET['program_id'] ?? 0);
$search     = input('search');
$where      = [];
$params     = [];

if (in_array($roleFilter, ['admin', 'dean', 'chair', 'faculty', 'student'], true)) {
    $where[]  = 'u.role = ?';
    $params[] = $roleFilter;
}
if ($progFilter > 0) {
    $where[]  = 'u.program_id = ?';
    $params[] = $progFilter;
}
if ($search !== '') {
    $like     = '%' . escape_like(mb_strtolower($search)) . '%';
    $where[]  = "(lower(u.name) LIKE ? ESCAPE '\\' OR lower(u.email) LIKE ? ESCAPE '\\' OR lower(COALESCE(p.code, '')) LIKE ? ESCAPE '\\')";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$users = q_all(
    "SELECT u.*, p.code AS program_code, p.name AS program_name,
            (SELECT COUNT(*) FROM courses c WHERE c.instructor_id = u.id) AS taught_count,
            (SELECT COUNT(*) FROM enrollments e WHERE e.student_id = u.id) AS enrolled_count
     FROM users u
     LEFT JOIN programs p ON p.id = u.program_id
     $whereSql
     ORDER BY CASE u.role WHEN 'admin' THEN 1 WHEN 'dean' THEN 2 WHEN 'chair' THEN 3 WHEN 'faculty' THEN 4 ELSE 5 END, p.code ASC, u.name ASC",
    $params
);

$progFilterOpts = ['0' => 'All Programs'];
foreach ($programsList as $p) {
    $progFilterOpts[(int)$p['id']] = $p['code'];
}

$formRole = (string)($editing['role'] ?? old('role', 'student'));
$formProg = (string)($editing['program_id'] ?? ($_POST['program_id'] ?? ''));

page_header('User Accounts');
page_hero('User', 'Accounts', 'Create and manage Administrator, Dean, Department Chair, Faculty, and Student accounts. Students, Faculty, and Chairs are assigned to a program (e.g., BSCS or BSIT).');
?>
<div class="wrap">
  <?php if ($error): ?>
    <div class="notice bad" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <div class="two-col">
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>All Users (<?= count($users) ?>)</h2>
          <p>Filter by role or program, or search by name, email, and program code.</p>
        </div>
        <form method="get" class="panel-tools" data-auto-filter>
          <label class="sr-only" for="u-search">Search users</label>
          <input id="u-search" name="search" type="search" placeholder="Search name, email, program..." value="<?= e($search) ?>" style="height:36px;border:1px solid var(--line-strong);border-radius:10px;padding:0 12px;background:var(--surface)">
          <label class="sr-only" for="u-role">Filter role</label>
          <select id="u-role" name="role" style="height:36px;border:1px solid var(--line-strong);border-radius:10px;padding:0 10px;background:var(--surface)">
            <?= select_options(['' => 'All Roles', 'admin' => 'Admin', 'dean' => 'Dean', 'chair' => 'Dept. Chair', 'faculty' => 'Faculty', 'student' => 'Student'], $roleFilter) ?>
          </select>
          <label class="sr-only" for="u-prog">Filter program</label>
          <select id="u-prog" name="program_id" style="height:36px;border:1px solid var(--line-strong);border-radius:10px;padding:0 10px;background:var(--surface)">
            <?= select_options($progFilterOpts, $progFilter) ?>
          </select>
        </form>
      </div>

      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>User</th>
              <th>Role &amp; Program</th>
              <th>Activity</th>
              <th class="num">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$users): ?>
              <tr class="empty-row"><td colspan="4">No user accounts match your filter.</td></tr>
            <?php else: foreach ($users as $row): ?>
              <tr>
                <td>
                  <b style="color:var(--ink)"><?= e($row['name']) ?></b><br>
                  <span class="muted" style="font-size:12.5px"><?= e($row['email']) ?></span>
                </td>
                <td>
                  <?= status_chip($row['role']) ?>
                  <?php if (!empty($row['program_code'])): ?>
                    <span class="chip blue"><?= e($row['program_code']) ?></span>
                  <?php else: ?>
                    <span class="chip gray">All / System</span>
                  <?php endif; ?>
                </td>
                <td class="muted">
                  <?php if ($row['role'] === 'faculty'): ?>
                    <span class="num"><?= (int)$row['taught_count'] ?></span> course(s) assigned
                  <?php elseif ($row['role'] === 'student'): ?>
                    <?php if ((int)$row['enrolled_count'] > 0): ?>
                      <span class="num"><?= (int)$row['enrolled_count'] ?></span> course(s) enrolled
                    <?php else: ?>
                      Not enrolled in any course
                    <?php endif; ?>
                  <?php elseif ($row['role'] === 'chair'): ?>
                    <?= e($row['program_code'] ?: 'Unassigned') ?> Chair (First Reviewer)
                  <?php elseif ($row['role'] === 'dean'): ?>
                    Dean (Final Syllabus Approver)
                  <?php else: ?>
                    System Administrator (read-only on syllabi)
                  <?php endif; ?>
                </td>
                <td>
                  <div class="row-actions">
                    <a class="btn btn-ghost btn-sm" href="<?= url('1-accounts/users.php?edit=' . (int)$row['id']) ?>"><?= icon('edit') ?> Edit</a>
                    <?php if ((int)$row['id'] !== (int)$admin['id']): ?>
                      <form method="post" class="inline"
                            data-confirm-modal="Permanently delete account for <?= e($row['name']) ?>? Their enrollments will also be removed."
                            data-confirm-title="Delete User Account"
                            data-confirm-ok="Delete Account">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                        <button class="btn btn-danger-ghost btn-sm" type="submit"><?= icon('trash') ?></button>
                      </form>
                    <?php endif; ?>
                  </div>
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
          <h2><?= $editing ? 'Edit Account' : 'Add New Account' ?></h2>
          <p><?= $editing ? 'Update details or leave password blank to keep current one.' : 'Passwords are securely hashed with bcrypt.' ?></p>
        </div>
        <?php if ($editing): ?>
          <a class="btn btn-ghost btn-sm" href="<?= url('1-accounts/users.php') ?>">Cancel</a>
        <?php endif; ?>
      </div>
      <div class="panel-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">

          <div class="field">
            <label for="name">Full Name</label>
            <input id="name" name="name" type="text" minlength="2" maxlength="60" data-person-name value="<?= e($editing['name'] ?? old('name')) ?>" placeholder="e.g., Prof. Juan Santos" required>
            <span class="hint">2–60 characters; letters, spaces, apostrophes, periods, and hyphens only (no numbers).</span>
          </div>
          <div class="field" style="margin-top:14px">
            <label for="email">Email Address</label>
            <input id="email" name="email" type="email" maxlength="120" value="<?= e($editing['email'] ?? old('email')) ?>" placeholder="name@sis.demo" required>
          </div>
          <div class="field" style="margin-top:14px">
            <label for="user-role">Role</label>
            <select id="user-role" name="role" required>
              <?= select_options(['student' => 'Student (Read-Only)', 'faculty' => 'Faculty (Instructor)', 'chair' => 'Department Chair (First Reviewer)', 'dean' => 'Dean (Final Approver)', 'admin' => 'Administrator (System Manager)'], $formRole) ?>
            </select>
          </div>
          <div class="field" style="margin-top:14px" id="user-program-group">
            <label for="user-program">Program (Required for Student, Faculty &amp; Chair)</label>
            <select id="user-program" name="program_id">
              <?= select_options($programOpts, $formProg) ?>
            </select>
            <span class="hint">Students, Faculty, and Chairs only access and receive notifications for their assigned program. Admin and Dean have no program.</span>
          </div>
          <div class="field" style="margin-top:14px">
            <label for="password"><?= $editing ? 'New Password (optional)' : 'Password' ?></label>
            <input id="password" name="password" type="password" minlength="8" placeholder="<?= $editing ? 'Leave blank to keep existing' : 'Minimum 8 characters' ?>" <?= $editing ? '' : 'required' ?>>
          </div>

          <div class="form-actions">
            <button class="btn btn-red" type="submit"><?= $editing ? 'Save Changes' : 'Create Account' ?></button>
          </div>
        </form>
      </div>
    </section>
  </div>
</div>
<?php
page_footer();
