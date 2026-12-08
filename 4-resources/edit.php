<?php
// What this file does: Edits a learning material's metadata, replaces its file or URL, and displays its update history.
// Who can use it: Assigned Faculty (for their own courses) and Admin.
// What it uses: shared/bootstrap.php, shared/uploads.php, shared/notifications.php, and resources/resource_history tables.
require __DIR__ . '/../shared/bootstrap.php';

$user       = require_role('faculty', 'admin');
$resourceId = parse_positive_id($_GET['id'] ?? $_POST['id'] ?? 0);
$resource   = $resourceId > 0 ? q_one("SELECT * FROM resources WHERE id = ?", [$resourceId]) : null;

if (!$resource) {
    render_error(404, 'Resource not found', 'The learning resource you tried to edit does not exist.');
}
if (!can_manage_course($user, (int)$resource['course_id'])) {
    audit('access_denied', 'resource_edit', $resourceId);
    render_error(403, 'Access denied', 'You can only edit resources belonging to courses assigned to you.');
}

$courses = accessible_courses_for($user);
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

$error = null;
if (is_post()) {
    verify_csrf();

    $newCourseId = parse_positive_id($_POST['course_id'] ?? $resource['course_id']);
    $unitId      = parse_positive_id($_POST['unit_id'] ?? 0) ?: null;
    $titleCheck  = validate_label_text(input('title'), 'Resource title', 3, 150);
    $descCheck   = validate_text(input('description'), 'Description', false, 1000);
    $category    = input('category', $resource['category']);
    $urlCheck    = validate_http_url(input('url'));

    if ($newCourseId <= 0 || !can_manage_course($user, $newCourseId)) {
        render_error(403, 'Access denied', 'You cannot move a resource into a course you do not manage.');
    }

    if ($unitId !== null) {
        $validUnit = (int)q_val(
            "SELECT COUNT(*) FROM units u JOIN syllabi sy ON sy.id = u.syllabus_id WHERE u.id = ? AND sy.course_id = ?",
            [$unitId, $newCourseId]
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
        $error = 'Invalid category selected.';
    } elseif ($resource['type'] === 'link') {
        if (!$urlCheck['ok']) {
            $error = $urlCheck['error'];
        } else {
            $title       = $titleCheck['value'];
            $description = $descCheck['value'];
            $externalUrl = $urlCheck['value'];
            q(
                "UPDATE resources SET course_id = ?, unit_id = ?, title = ?, description = ?, category = ?, url = ?, updated_at = ? WHERE id = ?",
                [$newCourseId, $unitId, $title, $description, $category, $externalUrl, now_sql(), $resourceId]
            );
            refresh_resource_notifications($resourceId);
            log_resource_history($resourceId, 'edited', 'Updated link details/metadata', (int)$user['id']);
            audit('edit_resource', 'resource', $resourceId, ['title' => $title]);
            flash('ok', "Saved changes to \"$title\".");
            redirect('4-resources/edit.php?id=' . $resourceId);
        }
    } else {
        $title       = $titleCheck['value'];
        $description = $descCheck['value'];
        $fileName   = $resource['file_name'];
        $storedName = $resource['stored_name'];
        $fileSize   = $resource['file_size'];
        $mimeType   = $resource['mime_type'];
        $changeNote = 'Updated metadata (title/category/unit)';

        if (isset($_FILES['resource_file']) && (int)$_FILES['resource_file']['error'] !== UPLOAD_ERR_NO_FILE) {
            $upload = handle_secure_upload($_FILES['resource_file'], 'resource_types');
            if (!$upload['ok']) {
                $error = $upload['error'];
            } else {
                if ($storedName) {
                    delete_stored_file((string)$storedName);
                }
                $fileName   = $upload['file_name'];
                $storedName = $upload['stored_name'];
                $fileSize   = $upload['file_size'];
                $mimeType   = $upload['mime_type'];
                $changeNote = 'Replaced file with ' . $fileName . ' (' . format_bytes($fileSize) . ')';
            }
        }

        if ($error === null) {
            q(
                "UPDATE resources
                 SET course_id = ?, unit_id = ?, title = ?, description = ?, category = ?,
                     file_name = ?, stored_name = ?, file_size = ?, mime_type = ?, updated_at = ?
                 WHERE id = ?",
                [$newCourseId, $unitId, $title, $description, $category, $fileName, $storedName, $fileSize, $mimeType, now_sql(), $resourceId]
            );
            refresh_resource_notifications($resourceId);
            log_resource_history($resourceId, 'edited', $changeNote, (int)$user['id']);
            audit('edit_resource', 'resource', $resourceId, ['title' => $title, 'note' => $changeNote]);
            flash('ok', "Saved changes to \"$title\".");
            redirect('4-resources/edit.php?id=' . $resourceId);
        }
    }
}

$history = q_all(
    "SELECT h.*, u.name AS actor_name
     FROM resource_history h
     LEFT JOIN users u ON u.id = h.user_id
     WHERE h.resource_id = ?
     ORDER BY h.id DESC",
    [$resourceId]
);

$courseOptions = [];
foreach ($courses as $c) {
    $courseOptions[$c['id']] = "{$c['subject_code']} ({$c['section_code']}) — {$c['subject_title']} · {$c['term_name']}";
}
$categoryOptions = array_combine($CONFIG['uploads']['categories'], $CONFIG['uploads']['categories']);

page_header('Edit Resource · ' . $resource['title']);
page_hero(
    'Edit',
    'Learning Resource',
    'Update title, description, category, unit assignment, or replace the file while keeping update history.',
    '<a class="btn btn-ghost-light" href="' . url('4-resources/index.php') . '">' . icon('left') . ' Back to Resources</a>'
);
?>
<div class="wrap">
  <?php if ($error): ?>
    <div class="notice bad" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <div class="two-col">
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Resource Details</h2>
          <p>Uploaded <span class="num"><?= e(fmt_datetime($resource['uploaded_at'])) ?></span> · <b class="num"><?= number_format((int)($resource['download_count'] ?? 0)) ?></b> <?= $resource['type'] === 'link' ? 'opens' : 'downloads' ?></p>
        </div>
        <?= status_chip($resource['status']) ?>
      </div>
      <div class="panel-body">
        <form method="post" enctype="multipart/form-data">
          <?= csrf_field() ?>
          <input type="hidden" name="id" value="<?= $resourceId ?>">

          <div class="form-grid">
            <div class="field full">
              <label for="resource-course-select">Course Offering</label>
              <select id="resource-course-select" name="course_id" required>
                <?= select_options($courseOptions, $resource['course_id']) ?>
              </select>
            </div>

            <div class="field full">
              <label for="resource-unit-select">Weekly Unit (Optional)</label>
              <select id="resource-unit-select" name="unit_id" data-selected="<?= e((string)($resource['unit_id'] ?? '')) ?>">
                <option value="">— General / Not linked to a specific unit —</option>
              </select>
            </div>

            <div class="field">
              <label for="title">Resource Title</label>
              <input id="title" name="title" type="text" minlength="3" maxlength="150" value="<?= e($resource['title']) ?>" required>
            </div>

            <div class="field">
              <label for="category">Category</label>
              <select id="category" name="category" required>
                <?= select_options($categoryOptions, $resource['category']) ?>
              </select>
            </div>

            <div class="field full">
              <label for="description">Description</label>
              <textarea id="description" name="description"><?= e($resource['description']) ?></textarea>
            </div>

            <?php if ($resource['type'] === 'link'): ?>
              <div class="field full">
                <label for="url">External URL</label>
                <input id="url" name="url" type="url" value="<?= e($resource['url']) ?>" required>
              </div>
            <?php else: ?>
              <div class="field full">
                <label>Current File</label>
                <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:12px 14px;border-radius:14px;background:var(--surface-2);border:1px solid var(--line)">
                  <div style="display:flex;align-items:center;gap:10px">
                    <?= file_type_badge('file', $resource['file_name']) ?>
                    <div>
                      <b style="display:block;color:var(--ink)"><?= e($resource['file_name']) ?></b>
                      <small class="muted num"><?= e(format_bytes((int)$resource['file_size'])) ?></small>
                    </div>
                  </div>
                  <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/download.php?id=' . $resourceId) ?>"><?= icon('download') ?> Download</a>
                </div>
              </div>

              <div class="field full">
                <label for="resource_file">Replace File (Optional · PDF, DOCX, PPTX, XLSX, TXT, max 20 MB)</label>
                <input id="resource_file" name="resource_file" type="file" accept=".pdf,.docx,.pptx,.xlsx,.txt">
                <span class="hint">Leave empty to keep the current file.</span>
              </div>
            <?php endif; ?>
          </div>

          <div class="form-actions">
            <button class="btn btn-red" type="submit"><?= icon('check') ?> Save Changes</button>
          </div>
        </form>
      </div>
    </section>

    <div style="display:grid;gap:20px">
      <!-- Lifecycle Actions (Archive Recommended over Delete) -->
      <section class="panel">
        <div class="panel-head">
          <div>
            <h2>Archive or Delete</h2>
            <p>Archiving hides this item from students without losing history.</p>
          </div>
        </div>
        <div class="panel-body" style="display:grid;gap:10px">
          <?php if ($resource['status'] === 'active'): ?>
            <form method="post" action="<?= url('4-resources/action.php') ?>"
                  data-confirm-modal="Archive '<?= e($resource['title']) ?>'? Students will no longer see it, and you can restore it anytime from the Archived tab."
                  data-confirm-title="Archive Material"
                  data-confirm-ok="Archive Material">
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= $resourceId ?>">
              <input type="hidden" name="action" value="archive">
              <button class="btn btn-gold" style="width:100%" type="submit"><?= icon('archive') ?> Archive Material (Recommended)</button>
            </form>
          <?php else: ?>
            <form method="post" action="<?= url('4-resources/action.php') ?>">
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= $resourceId ?>">
              <input type="hidden" name="action" value="restore">
              <button class="btn btn-gold" style="width:100%" type="submit"><?= icon('restore') ?> Restore to Active</button>
            </form>
          <?php endif; ?>

          <form method="post" action="<?= url('4-resources/action.php') ?>"
                data-confirm-modal="Permanently delete '<?= e($resource['title']) ?>'? This action cannot be undone."
                data-confirm-title="Delete Resource Permanently"
                data-confirm-ok="Delete Permanently">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= $resourceId ?>">
            <input type="hidden" name="action" value="delete">
            <button class="btn btn-danger-ghost" style="width:100%" type="submit"><?= icon('trash') ?> Delete Permanently</button>
          </form>
        </div>
      </section>

      <!-- Resource Update History -->
      <section class="panel">
        <div class="panel-head">
          <div>
            <h2>Update History</h2>
            <p>Who changed what and when.</p>
          </div>
        </div>
        <div class="panel-body">
          <?php if (!$history): ?>
            <p class="muted" style="margin:0">No history entries yet.</p>
          <?php else: ?>
            <ul class="timeline">
              <?php foreach ($history as $h): ?>
                <li>
                  <span class="t-dot"></span>
                  <div>
                    <b style="color:var(--ink)"><?= e(ucfirst($h['action'])) ?></b>
                    <span class="muted">by <?= e($h['actor_name'] ?? 'System') ?></span>
                    <div style="font-size:13px;margin-top:2px"><?= e($h['details']) ?></div>
                    <div class="muted num" style="font-size:11.5px;margin-top:2px"><?= e(fmt_datetime($h['created_at'])) ?></div>
                  </div>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      </section>
    </div>
  </div>
</div>
<script>
  window.MOD4_UNITS_BY_COURSE = <?= json_encode($unitsByCourse, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<?php
page_footer();
