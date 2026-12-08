<?php
// What this file does: Manages the master subject catalog (code, title, department, credit units, description).
// Who can use it: Admin only.
// What it uses: shared/bootstrap.php, delete_course_files(), validate_subject_code(), validate_int_range(), and subjects table.
require __DIR__ . '/../shared/bootstrap.php';

require_role('admin');
$error  = null;
$editId = parse_positive_id($_GET['edit'] ?? 0);
$editing = $editId > 0 ? q_one("SELECT * FROM subjects WHERE id = ?", [$editId]) : null;

if (is_post()) {
    verify_csrf();
    $action = input('action');

    if ($action === 'save') {
        $id         = parse_positive_id($_POST['id'] ?? 0);
        $codeCheck  = validate_subject_code(input('code'));
        $titleCheck = validate_label_text(input('title'), 'Subject title', 3, 120);
        $department = strtoupper(input('department'));
        $unitsCheck = validate_int_range($_POST['units'] ?? '', 1, 6, 'Units');
        $descCheck  = validate_text(input('description'), 'Description', false, 500);

        if (!$codeCheck['ok']) {
            $error = $codeCheck['error'];
        } elseif (!$titleCheck['ok']) {
            $error = $titleCheck['error'];
        } elseif (!array_key_exists($department, DEPARTMENTS)) {
            $error = 'Please choose a valid department for this subject.';
        } elseif (!$unitsCheck['ok']) {
            $error = $unitsCheck['error'];
        } elseif (!$descCheck['ok']) {
            $error = $descCheck['error'];
        } else {
            $code  = $codeCheck['value'];
            $title = $titleCheck['value'];
            $units = $unitsCheck['value'];
            $desc  = $descCheck['value'];
            try {
                if ($id > 0) {
                    q(
                        "UPDATE subjects SET code = ?, title = ?, department = ?, units = ?, description = ? WHERE id = ?",
                        [$code, $title, $department, $units, $desc, $id]
                    );
                    audit('update_subject', 'subject', $id, ['code' => $code, 'department' => $department]);
                    flash('ok', "Subject $code updated.");
                } else {
                    q(
                        "INSERT INTO subjects (code, title, department, units, description) VALUES (?, ?, ?, ?, ?)",
                        [$code, $title, $department, $units, $desc]
                    );
                    $newId = (int)db()->lastInsertId();
                    audit('create_subject', 'subject', $newId, ['code' => $code, 'department' => $department]);
                    flash('ok', "Subject $code added to catalog.");
                }
                redirect('2-terms-subjects/subjects.php');
            } catch (PDOException $ex) {
                $error = "Subject code $code already exists.";
            }
        }
    } elseif ($action === 'delete') {
        $id  = parse_positive_id($_POST['id'] ?? 0);
        $sub = $id > 0 ? q_one("SELECT code, title FROM subjects WHERE id = ?", [$id]) : null;
        if ($sub) {
            $courseRows = q_all("SELECT id FROM courses WHERE subject_id = ?", [$id]);
            delete_course_files(array_column($courseRows, 'id'));
            q("DELETE FROM subjects WHERE id = ?", [$id]);
            audit('delete_subject', 'subject', $id, ['code' => $sub['code']]);
            flash('ok', 'Subject ' . $sub['code'] . ' deleted.');
        }
        redirect('2-terms-subjects/subjects.php');
    }
}

$deptFilter = strtoupper(input('department'));
$searchQ    = input('search');
$subWhere   = [];
$subParams  = [];
if ($deptFilter !== '' && array_key_exists($deptFilter, DEPARTMENTS)) {
    $subWhere[]  = 'upper(s.department) = ?';
    $subParams[] = $deptFilter;
}
if ($searchQ !== '') {
    $like        = '%' . escape_like(mb_strtolower($searchQ)) . '%';
    $subWhere[]  = "(lower(s.code) LIKE ? ESCAPE '\\' OR lower(s.title) LIKE ? ESCAPE '\\')";
    $subParams[] = $like;
    $subParams[] = $like;
}
$subWhereSql = $subWhere ? ('WHERE ' . implode(' AND ', $subWhere)) : '';

$subjects = q_all(
    "SELECT s.*,
            (SELECT COUNT(*) FROM courses c WHERE c.subject_id = s.id) AS offering_count,
            (SELECT GROUP_CONCAT(p.code, ', ')
             FROM subject_prerequisites sp
             JOIN subjects p ON p.id = sp.prereq_subject_id
             WHERE sp.subject_id = s.id) AS prereq_codes,
            (SELECT GROUP_CONCAT(cu.name || ' (Y' || cs.year_level || ' ' || cs.semester || ')', ' · ')
             FROM curriculum_subjects cs
             JOIN curricula cu ON cu.id = cs.curriculum_id
             WHERE cs.subject_id = s.id) AS curriculum_tags
     FROM subjects s
     $subWhereSql
     ORDER BY s.code ASC",
    $subParams
);

$deptFilterOpts = array_merge(['' => 'All Departments'], DEPARTMENTS);

page_header('Subjects');
page_hero('Subject', 'Catalog', 'Maintain course codes, official titles, and credit units linked to course offerings.');
?>
<div class="wrap">
  <?php if ($error): ?>
    <div class="notice bad" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <div class="two-col">
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Subjects (<?= count($subjects) ?>)</h2>
          <p>Reusable master catalog with prerequisites &amp; curriculum links.</p>
        </div>
        <form method="get" class="panel-tools" data-auto-filter>
          <label class="sr-only" for="sub-search">Search subjects</label>
          <input id="sub-search" name="search" type="search" placeholder="Search code or title..." value="<?= e($searchQ) ?>" style="height:36px;border:1px solid var(--line-strong);border-radius:10px;padding:0 12px;background:var(--surface)">
          <label class="sr-only" for="sub-dept-filter">Filter department</label>
          <select id="sub-dept-filter" name="department" style="height:36px;border:1px solid var(--line-strong);border-radius:10px;padding:0 10px;background:var(--surface)">
            <?= select_options($deptFilterOpts, $deptFilter) ?>
          </select>
        </form>
      </div>

      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>Code</th>
              <th>Title &amp; Description</th>
              <th class="num">Units</th>
              <th class="num">Offerings</th>
              <th class="num">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$subjects): ?>
              <tr class="empty-row"><td colspan="5">No subjects yet. Create your first subject on the right.</td></tr>
            <?php else: foreach ($subjects as $s): ?>
              <tr>
                <td>
                  <span class="course-code"><?= e($s['code']) ?></span>
                  <?php if (!empty($s['department'])): ?>
                    <br><span class="chip gray" style="margin-top:4px"><?= e($s['department']) ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <b style="color:var(--ink)"><?= e($s['title']) ?></b>
                  <?php if ($s['description'] !== ''): ?>
                    <br><span class="muted" style="font-size:12.5px"><?= e($s['description']) ?></span>
                  <?php endif; ?>
                  <?php if (!empty($s['prereq_codes'])): ?>
                    <div style="margin-top:4px"><span class="chip amber">Prereq: <?= e($s['prereq_codes']) ?></span></div>
                  <?php endif; ?>
                  <?php if (!empty($s['curriculum_tags'])): ?>
                    <div class="muted" style="font-size:11.5px;margin-top:3px"><?= e($s['curriculum_tags']) ?></div>
                  <?php endif; ?>
                </td>
                <td class="num"><?= rtrim(rtrim(number_format((float)$s['units'], 1), '0'), '.') ?></td>
                <td class="num"><?= (int)$s['offering_count'] ?></td>
                <td>
                  <div class="row-actions">
                    <a class="btn btn-ghost btn-sm" href="<?= url('2-terms-subjects/subjects.php?edit=' . (int)$s['id']) ?>"><?= icon('edit') ?> Edit</a>
                    <form method="post" class="inline"
                          data-confirm-modal="Delete subject <?= e($s['code']) ?>? All linked course offerings (<?= (int)$s['offering_count'] ?>) will also be deleted."
                          data-confirm-title="Delete Subject"
                          data-confirm-ok="Delete Subject">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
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
          <h2><?= $editing ? 'Edit Subject' : 'Add Subject' ?></h2>
          <p>Define code, title, and credit units.</p>
        </div>
        <?php if ($editing): ?>
          <a class="btn btn-ghost btn-sm" href="<?= url('2-terms-subjects/subjects.php') ?>">Cancel</a>
        <?php endif; ?>
      </div>
      <div class="panel-body">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">

          <div class="form-grid">
            <div class="field">
              <label for="sub-code">Subject Code</label>
              <input id="sub-code" name="code" type="text" maxlength="7" pattern="[A-Za-z]{2,4}[1-4][0-9]{2}" data-subject-code value="<?= e($editing['code'] ?? old('code')) ?>" placeholder="e.g., IT301" required>
              <span class="hint">2–4 letters + 3 digits starting with year 1–4 (e.g., CS201, IT301, CSP212).</span>
            </div>
            <div class="field">
              <label for="sub-units">Units (1–6)</label>
              <input id="sub-units" name="units" type="number" inputmode="numeric" data-digits-only step="1" min="1" max="6" maxlength="1" value="<?= e((string)(int)($editing['units'] ?? old('units', '3'))) ?>" required>
            </div>
            <div class="field full">
              <label for="sub-dept">Department</label>
              <select id="sub-dept" name="department" required>
                <?= select_options(DEPARTMENTS, $editing['department'] ?? old('department', 'IT')) ?>
              </select>
            </div>
            <div class="field full">
              <label for="sub-title">Subject Title</label>
              <input id="sub-title" name="title" type="text" minlength="3" maxlength="120" value="<?= e($editing['title'] ?? old('title')) ?>" placeholder="e.g., Information Assurance and Security" required>
              <span class="hint">3–120 characters; must be a descriptive title (not numbers only).</span>
            </div>
            <div class="field full">
              <label for="sub-desc">Short Description</label>
              <textarea id="sub-desc" name="description" placeholder="Brief summary of the subject..."><?= e($editing['description'] ?? old('description')) ?></textarea>
            </div>
          </div>

          <div class="form-actions">
            <button class="btn btn-red" type="submit"><?= $editing ? 'Save Subject' : 'Add Subject' ?></button>
          </div>
        </form>
      </div>
    </section>
  </div>
</div>
<?php
page_footer();
