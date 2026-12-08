<?php
// What this file does: Creates, edits, activates, and deletes academic terms (semesters).
// Who can use it: Admin only.
// What it uses: shared/bootstrap.php, delete_course_files(), validate_text(), validate_date_iso(), and terms table.
require __DIR__ . '/../shared/bootstrap.php';

require_role('admin');
$error  = null;
$editId = parse_positive_id($_GET['edit'] ?? 0);
$editing = $editId > 0 ? q_one("SELECT * FROM terms WHERE id = ?", [$editId]) : null;

if (is_post()) {
    verify_csrf();
    $action = input('action');

    if ($action === 'save') {
        $id        = parse_positive_id($_POST['id'] ?? 0);
        $nameCheck = validate_term_name(input('name'));
        $startChk  = validate_date_iso(input('start_date'), 'Start date');
        $endChk    = validate_date_iso(input('end_date'), 'End date');
        $isCurrent = isset($_POST['is_current']) ? 1 : 0;

        $spanDays = 0;
        if ($startChk['ok'] && $endChk['ok']) {
            $spanDays = (int)((new DateTime($startChk['value']))->diff(new DateTime($endChk['value']))->format('%r%a'));
        }

        if (!$nameCheck['ok']) {
            $error = $nameCheck['error'];
        } elseif (!$startChk['ok']) {
            $error = $startChk['error'];
        } elseif (!$endChk['ok']) {
            $error = $endChk['error'];
        } elseif ($spanDays < 30 || $spanDays > 365) {
            $error = 'Academic term length must be between 30 and 365 days (with end date after start date).';
        } else {
            $name      = $nameCheck['value'];
            $startDate = $startChk['value'];
            $endDate   = $endChk['value'];
            try {
                if ($isCurrent === 1) {
                    q("UPDATE terms SET is_current = 0");
                }
                if ($id > 0) {
                    q(
                        "UPDATE terms SET name = ?, start_date = ?, end_date = ?, is_current = ? WHERE id = ?",
                        [$name, $startDate, $endDate, $isCurrent, $id]
                    );
                    audit('update_term', 'term', $id, ['name' => $name]);
                    flash('ok', "Term \"$name\" updated.");
                } else {
                    q(
                        "INSERT INTO terms (name, start_date, end_date, is_current) VALUES (?, ?, ?, ?)",
                        [$name, $startDate, $endDate, $isCurrent]
                    );
                    $newId = (int)db()->lastInsertId();
                    audit('create_term', 'term', $newId, ['name' => $name]);
                    flash('ok', "Term \"$name\" created.");
                }
                redirect('2-terms-subjects/terms.php');
            } catch (PDOException $ex) {
                $error = 'A term with that name already exists.';
            }
        }
    } elseif ($action === 'set_current') {
        $id = parse_positive_id($_POST['id'] ?? 0);
        $t  = $id > 0 ? q_one("SELECT name FROM terms WHERE id = ?", [$id]) : null;
        if ($t) {
            q("UPDATE terms SET is_current = 0");
            q("UPDATE terms SET is_current = 1 WHERE id = ?", [$id]);
            audit('set_current_term', 'term', $id, ['name' => $t['name']]);
            flash('ok', $t['name'] . ' is now the active current term.');
        }
        redirect('2-terms-subjects/terms.php');
    } elseif ($action === 'delete') {
        $id = parse_positive_id($_POST['id'] ?? 0);
        $t  = $id > 0 ? q_one("SELECT name FROM terms WHERE id = ?", [$id]) : null;
        if ($t) {
            $courseRows = q_all("SELECT id FROM courses WHERE term_id = ?", [$id]);
            delete_course_files(array_column($courseRows, 'id'));
            q("DELETE FROM terms WHERE id = ?", [$id]);
            audit('delete_term', 'term', $id, ['name' => $t['name']]);
            flash('ok', 'Term "' . $t['name'] . '" and its linked course offerings were deleted.');
        }
        redirect('2-terms-subjects/terms.php');
    }
}

$terms = q_all(
    "SELECT t.*, (SELECT COUNT(*) FROM courses c WHERE c.term_id = t.id) AS course_count
     FROM terms t
     ORDER BY t.is_current DESC, t.start_date DESC, t.id DESC"
);

page_header('Academic Terms');
page_hero('Academic', 'Terms', 'Manage semesters and set the active term shown on student dashboards.');
?>
<div class="wrap">
  <?php if ($error): ?>
    <div class="notice bad" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <div class="two-col">
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Terms List (<?= count($terms) ?>)</h2>
          <p>Only one term is active as the current semester at a time.</p>
        </div>
      </div>

      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>Term Name</th>
              <th>Dates</th>
              <th class="num">Offerings</th>
              <th>Status</th>
              <th class="num">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$terms): ?>
              <tr class="empty-row"><td colspan="5">No terms created yet. Add one on the right.</td></tr>
            <?php else: foreach ($terms as $t): ?>
              <tr>
                <td><b style="color:var(--ink)"><?= e($t['name']) ?></b></td>
                <td class="num muted"><?= e(fmt_date($t['start_date'])) ?> – <?= e(fmt_date($t['end_date'])) ?></td>
                <td class="num"><?= (int)$t['course_count'] ?></td>
                <td>
                  <?php if ((int)$t['is_current'] === 1): ?>
                    <?= status_chip('current') ?>
                  <?php else: ?>
                    <span class="chip gray">Past / Inactive</span>
                  <?php endif; ?>
                </td>
                <td>
                  <div class="row-actions">
                    <?php if ((int)$t['is_current'] !== 1): ?>
                      <form method="post" class="inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="set_current">
                        <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                        <button class="btn btn-ghost btn-sm" type="submit">Set Current</button>
                      </form>
                    <?php endif; ?>
                    <a class="btn btn-ghost btn-sm" href="<?= url('2-terms-subjects/terms.php?edit=' . (int)$t['id']) ?>"><?= icon('edit') ?> Edit</a>
                    <form method="post" class="inline"
                          data-confirm-modal="Delete term '<?= e($t['name']) ?>'? All <?= (int)$t['course_count'] ?> linked course offerings, syllabi, and resources in this term will also be removed."
                          data-confirm-title="Delete Academic Term"
                          data-confirm-ok="Delete Term">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                      <button class="btn btn-danger-ghost btn-sm" type="submit"><?= icon('trash') ?></button>
                    </form>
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
          <h2><?= $editing ? 'Edit Term' : 'Add New Term' ?></h2>
          <p>Example: 1st Semester 2026-2027</p>
        </div>
        <?php if ($editing): ?>
          <a class="btn btn-ghost btn-sm" href="<?= url('2-terms-subjects/terms.php') ?>">Cancel</a>
        <?php endif; ?>
      </div>
      <div class="panel-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">

          <div class="field">
            <label for="term-name">Term Name</label>
            <input id="term-name" name="name" type="text" minlength="6" maxlength="60" value="<?= e($editing['name'] ?? old('name')) ?>" placeholder="e.g., 2nd Semester 2026-2027" required>
            <span class="hint">Must include a valid school year (e.g., 1st Semester 2026-2027 or Summer 2026).</span>
          </div>
          <div class="form-grid" style="margin-top:14px">
            <div class="field">
              <label for="start_date">Start Date</label>
              <input id="start_date" name="start_date" type="date" value="<?= e($editing['start_date'] ?? old('start_date')) ?>" required>
            </div>
            <div class="field">
              <label for="end_date">End Date</label>
              <input id="end_date" name="end_date" type="date" value="<?= e($editing['end_date'] ?? old('end_date')) ?>" required>
            </div>
          </div>

          <label class="check" style="margin-top:16px">
            <input type="checkbox" name="is_current" value="1" <?= !empty($editing['is_current']) ? 'checked' : '' ?>>
            Set as active current term
          </label>

          <div class="form-actions">
            <button class="btn btn-red" type="submit"><?= $editing ? 'Save Term' : 'Add Term' ?></button>
          </div>
        </form>
      </div>
    </section>
  </div>
</div>
<?php
page_footer();
