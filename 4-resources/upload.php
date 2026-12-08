<?php
// What this file does: Uploads a verified learning file (PDF/DOCX/PPTX/XLSX/TXT) or adds an external http/https link.
// Who can use it: Assigned Faculty (for their own courses) and Admin.
// What it uses: shared/bootstrap.php, shared/uploads.php, shared/notifications.php, and resources table.
require __DIR__ . '/../shared/bootstrap.php';

$user    = require_role('faculty', 'admin');
$courses = accessible_courses_for($user);

if (!$courses) {
    page_header('Upload Learning Material');
    page_hero('Upload', 'Learning Material', 'Attach lecture notes, modules, presentations, or reference links to a course offering.');
    echo '<div class="wrap"><section class="panel"><div class="panel-body" style="text-align:center;padding:40px 24px">'
        . '<h2 style="margin:0 0 8px">No courses assigned yet</h2>'
        . '<p class="muted" style="max-width:480px;margin:0 auto 18px">You do not have any course offerings assigned yet. Ask an administrator to assign you to a course before uploading materials.</p>'
        . '<a class="btn btn-red" href="' . url(home_for($user)) . '">Back to Dashboard</a>'
        . '</div></section></div>';
    page_footer();
    exit;
}

// Build map of weekly units per course for the dynamic JS unit selector
$unitsByCourse = [];
foreach ($courses as $c) {
    $cid = (int)$c['id'];
    $unitsByCourse[$cid] = q_all(
        "SELECT u.id, u.week_number, u.title
         FROM units u
         JOIN syllabi sy ON sy.id = u.syllabus_id
         WHERE sy.course_id = ?
         ORDER BY u.sort_order ASC, u.week_number ASC",
        [$cid]
    );
}

$defaultCourseId = parse_positive_id($_GET['course_id'] ?? $_POST['course_id'] ?? $courses[0]['id']) ?: (int)$courses[0]['id'];
$error           = null;

if (is_post()) {
    verify_csrf();

    $courseId   = parse_positive_id($_POST['course_id'] ?? 0);
    $unitId     = parse_positive_id($_POST['unit_id'] ?? 0) ?: null;
    $titleCheck = validate_label_text(input('title'), 'Resource title', 3, 150);
    $descCheck  = validate_text(input('description'), 'Description', false, 1000);
    $category   = input('category', 'Lecture Notes');
    $type       = input('type', 'file') === 'link' ? 'link' : 'file';
    $urlCheck   = validate_http_url(input('url'));

    if ($courseId <= 0 || !can_manage_course($user, $courseId)) {
        audit('access_denied', 'resource_upload', $courseId);
        render_error(403, 'Access denied', 'You can only upload resources to courses assigned to you.');
    }

    // Ensure selected unit actually belongs to this course's syllabus
    if ($unitId !== null) {
        $validUnit = (int)q_val(
            "SELECT COUNT(*) FROM units u JOIN syllabi sy ON sy.id = u.syllabus_id WHERE u.id = ? AND sy.course_id = ?",
            [$unitId, $courseId]
        ) > 0;
        if (!$validUnit) {
            $unitId = null;
        }
    }

    if (!$titleCheck['ok']) {
        $error = $titleCheck['error'];
    } elseif (!$descCheck['ok']) {
        $error = $descCheck['error'];
    } elseif (!in_array($category, $CONFIG['uploads']['categories'], true)) {
        $error = 'Please choose a valid resource category.';
    } elseif ($type === 'link') {
        if (!$urlCheck['ok']) {
            $error = $urlCheck['error'];
        } else {
            $title       = $titleCheck['value'];
            $description = $descCheck['value'];
            $externalUrl = $urlCheck['value'];
            q(
                "INSERT INTO resources (course_id, unit_id, title, description, category, type, url, status, uploaded_by, uploaded_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, 'link', ?, 'active', ?, ?, ?)",
                [$courseId, $unitId, $title, $description, $category, $externalUrl, (int)$user['id'], now_sql(), now_sql()]
            );
            $resId = (int)db()->lastInsertId();
            log_resource_history($resId, 'uploaded', 'Added external link: ' . $externalUrl, (int)$user['id']);
            audit('upload_resource', 'resource', $resId, ['course_id' => $courseId, 'type' => 'link', 'title' => $title]);
            $summary = notify_material_posted($courseId, $resId, $title, $category, $user, 'posted');
            flash('ok', "External reference \"$title\" added. $summary");
            redirect('4-resources/index.php?course_id=' . $courseId);
        }
    } else {
        $upload = handle_secure_upload($_FILES['resource_file'] ?? [], 'resource_types');
        if (!$upload['ok']) {
            $error = $upload['error'];
        } else {
            $title       = $titleCheck['value'];
            $description = $descCheck['value'];
            q(
                "INSERT INTO resources (course_id, unit_id, title, description, category, type, file_name, stored_name, file_size, mime_type, status, uploaded_by, uploaded_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, 'file', ?, ?, ?, ?, 'active', ?, ?, ?)",
                [
                    $courseId,
                    $unitId,
                    $title,
                    $description,
                    $category,
                    $upload['file_name'],
                    $upload['stored_name'],
                    $upload['file_size'],
                    $upload['mime_type'],
                    (int)$user['id'],
                    now_sql(),
                    now_sql(),
                ]
            );
            $resId = (int)db()->lastInsertId();
            log_resource_history($resId, 'uploaded', 'Uploaded file: ' . $upload['file_name'] . ' (' . format_bytes($upload['file_size']) . ')', (int)$user['id']);
            audit('upload_resource', 'resource', $resId, ['course_id' => $courseId, 'type' => 'file', 'file' => $upload['file_name']]);
            $summary = notify_material_posted($courseId, $resId, $title, $category, $user, 'uploaded');
            flash('ok', "Uploaded \"$title\" successfully. $summary");
            redirect('4-resources/index.php?course_id=' . $courseId);
        }
    }
}

$courseOptions = [];
foreach ($courses as $c) {
    $courseOptions[$c['id']] = "{$c['subject_code']} ({$c['section_code']}) — {$c['subject_title']} · {$c['term_name']}";
}
$categoryOptions = array_combine($CONFIG['uploads']['categories'], $CONFIG['uploads']['categories']);

page_header('Upload Learning Resource');
page_hero('Upload', 'Learning Material', 'Attach lecture notes, modules, presentations, or reference links to a course offering and weekly unit.');
?>
<div class="wrap">
  <?php if ($error): ?>
    <div class="notice bad" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <section class="panel" style="max-width:860px;margin-left:auto;margin-right:auto">
    <div class="panel-head">
      <div>
        <h2>Material Details</h2>
        <p>Allowed files: PDF, DOCX, PPTX, XLSX, TXT (up to 20 MB), or an external web reference link.</p>
      </div>
      <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/index.php') ?>">Back to Resources</a>
    </div>
    <div class="panel-body">
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>

        <div class="form-grid">
          <div class="field full">
            <label for="resource-course-select">Course Offering</label>
            <select id="resource-course-select" name="course_id" required>
              <?= select_options($courseOptions, $defaultCourseId) ?>
            </select>
          </div>

          <div class="field full">
            <label for="resource-unit-select">Weekly Unit (Optional)</label>
            <select id="resource-unit-select" name="unit_id" data-selected="<?= e((string)($_POST['unit_id'] ?? '')) ?>">
              <option value="">— General / Not linked to a specific unit —</option>
            </select>
          </div>

          <div class="field">
            <label for="title">Resource Title</label>
            <input id="title" name="title" type="text" minlength="3" maxlength="150" value="<?= old('title') ?>" placeholder="e.g., Week 4 Lecture Notes: SQL Joins" required>
          </div>

          <div class="field">
            <label for="category">Category</label>
            <select id="category" name="category" required>
              <?= select_options($categoryOptions, old('category', 'Lecture Notes')) ?>
            </select>
          </div>

          <div class="field full">
            <label for="description">Description</label>
            <textarea id="description" name="description" placeholder="Summarize what students will learn or find in this material..."><?= old('description') ?></textarea>
          </div>

          <div class="field full">
            <label>Resource Type</label>
            <div style="display:flex;gap:18px;flex-wrap:wrap;padding:6px 0">
              <label class="check">
                <input type="radio" name="type" value="file" <?= old('type', 'file') !== 'link' ? 'checked' : '' ?>>
                Upload File (PDF, DOCX, PPTX, XLSX, TXT)
              </label>
              <label class="check">
                <input type="radio" name="type" value="link" <?= old('type', 'file') === 'link' ? 'checked' : '' ?>>
                External Reference Link (URL)
              </label>
            </div>
          </div>

          <div class="field full" id="upload-file-group">
            <label for="resource_file">Select File (Max 20 MB)</label>
            <input id="resource_file" name="resource_file" type="file" accept=".pdf,.docx,.pptx,.xlsx,.txt">
            <span class="hint">Both file extension and actual MIME content are verified automatically.</span>
          </div>

          <div class="field full" id="upload-link-group" hidden>
            <label for="url">External Reference URL</label>
            <input id="url" name="url" type="url" value="<?= old('url') ?>" placeholder="https://example.edu/article-or-documentation">
          </div>
        </div>

        <div class="form-actions">
          <a class="btn btn-ghost" href="<?= url('4-resources/index.php') ?>">Cancel</a>
          <button class="btn btn-red" type="submit"><?= icon('upload') ?> Save Resource</button>
        </div>
      </form>
    </div>
  </section>
</div>
<script>
  window.MOD4_UNITS_BY_COURSE = <?= json_encode($unitsByCourse, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<?php
page_footer();
