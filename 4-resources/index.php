<?php
// What this file does: Displays the searchable, filterable, paginated Learning Materials library scoped to the user's role.
// Who can use it: All signed-in roles (Admin, Department Chair, Faculty, Student).
// What it uses: shared/bootstrap.php, accessible_courses_for(), escape_like(), normalize_search_key(), and resources table.
require __DIR__ . '/../shared/bootstrap.php';

$user            = require_login();
$isManager       = in_array($user['role'], ['admin', 'faculty'], true);
$canFilterStatus = in_array($user['role'], ['admin', 'dean', 'chair', 'faculty'], true);
$canSeeStats     = $canFilterStatus;

// Collect filter parameters (validated & preserved across submits and pagination)
$search     = mb_substr(trim(input('q')), 0, 120);
$subjectId  = parse_positive_id($_GET['subject_id'] ?? 0);
$termId     = parse_positive_id($_GET['term_id'] ?? 0);
$courseId   = parse_positive_id($_GET['course_id'] ?? 0);
$category   = input('category');
$fileType   = strtolower(input('file_type'));
$status     = $canFilterStatus ? (input('status', 'active') === 'archived' ? 'archived' : 'active') : 'active';
$sort       = input('sort', 'newest');
$page       = max(1, parse_positive_id($_GET['page'] ?? 1));
$perPage    = 10;

// Build role-scoped base condition
$joins  = "FROM resources r
           JOIN courses c ON c.id = r.course_id
           JOIN subjects s ON s.id = c.subject_id
           JOIN terms t ON t.id = c.term_id
           LEFT JOIN syllabi sy ON sy.course_id = c.id
           LEFT JOIN units un ON un.id = r.unit_id
           LEFT JOIN users up ON up.id = r.uploaded_by";
$where  = [];
$params = [];

if ($user['role'] === 'chair') {
    $progId = (int)($user['program_id'] ?? 0);
    if ($progId > 0) {
        $where[]  = 'c.program_id = ?';
        $params[] = $progId;
    } else {
        $where[] = '1 = 0';
    }
} elseif ($user['role'] === 'faculty') {
    $progId = (int)($user['program_id'] ?? 0);
    $where[]  = 'c.instructor_id = ?';
    $params[] = (int)$user['id'];
    if ($progId > 0) {
        $where[]  = 'c.program_id = ?';
        $params[] = $progId;
    } else {
        $where[] = '1 = 0';
    }
} elseif ($user['role'] === 'student') {
    $progId = (int)($user['program_id'] ?? 0);
    $joins   .= ' JOIN enrollments en ON en.course_id = c.id';
    $where[]  = 'en.student_id = ?';
    $params[] = (int)$user['id'];
    if ($progId > 0) {
        $where[]  = 'c.program_id = ?';
        $params[] = $progId;
    } else {
        $where[] = '1 = 0';
    }
    $where[]  = "r.status = 'active'";
    $where[]  = "sy.status = 'published'"; // Students ONLY see active resources in published courses
}

// Wider search: title, description, course code, subject title, program, section, and combined program-section
// Case-insensitive, ignores spaces & hyphens, escapes LIKE wildcards (% and _), supports multi-word queries
if ($search !== '') {
    $likeRaw  = '%' . escape_like(mb_strtolower($search)) . '%';
    $normKey  = normalize_search_key($search);
    $likeNorm = '%' . escape_like($normKey) . '%';

    $searchParts = [
        "lower(r.title) LIKE ? ESCAPE '\\'",
        "lower(r.description) LIKE ? ESCAPE '\\'",
        "lower(s.code) LIKE ? ESCAPE '\\'",
        "lower(s.title) LIKE ? ESCAPE '\\'",
        "lower(c.program) LIKE ? ESCAPE '\\'",
        "lower(c.section) LIKE ? ESCAPE '\\'",
        "lower(c.section_code) LIKE ? ESCAPE '\\'",
        "lower(s.code || ' ' || s.title || ' ' || c.program || ' ' || c.section || ' ' || c.section_code) LIKE ? ESCAPE '\\'",
    ];
    for ($i = 0; $i < 8; $i++) {
        $params[] = $likeRaw;
    }

    if ($normKey !== '') {
        $searchParts[] = "replace(replace(lower(c.program || c.section), ' ', ''), '-', '') LIKE ? ESCAPE '\\'";
        $searchParts[] = "replace(replace(lower(c.section_code), ' ', ''), '-', '') LIKE ? ESCAPE '\\'";
        $searchParts[] = "replace(replace(lower(s.code), ' ', ''), '-', '') LIKE ? ESCAPE '\\'";
        $searchParts[] = "replace(replace(lower(s.code || s.title || c.program || c.section || c.section_code), ' ', ''), '-', '') LIKE ? ESCAPE '\\'";
        $params[] = $likeNorm;
        $params[] = $likeNorm;
        $params[] = $likeNorm;
        $params[] = $likeNorm;
    }

    $where[] = '(' . implode(' OR ', $searchParts) . ')';
}
if ($subjectId > 0) {
    $where[]  = 'c.subject_id = ?';
    $params[] = $subjectId;
}
if ($termId > 0) {
    $where[]  = 'c.term_id = ?';
    $params[] = $termId;
}
if ($courseId > 0) {
    $where[]  = 'r.course_id = ?';
    $params[] = $courseId;
}
if ($category !== '' && in_array($category, $CONFIG['uploads']['categories'], true)) {
    $where[]  = 'r.category = ?';
    $params[] = $category;
}
if ($fileType !== '') {
    if ($fileType === 'link') {
        $where[] = "r.type = 'link'";
    } elseif (in_array($fileType, ['pdf', 'docx', 'pptx', 'xlsx', 'txt'], true)) {
        $where[]  = "r.type = 'file' AND lower(r.file_name) LIKE ?";
        $params[] = '%.' . $fileType;
    }
}

// Compute Active / Archived tab counts before filtering by status (Admin, Chair, Faculty)
$baseWhereSql     = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$activeTabCount   = 0;
$archivedTabCount = 0;
if ($canFilterStatus) {
    $activeTabCount   = (int)q_val("SELECT COUNT(*) $joins " . ($baseWhereSql ? "$baseWhereSql AND " : "WHERE ") . "r.status = 'active'", $params);
    $archivedTabCount = (int)q_val("SELECT COUNT(*) $joins " . ($baseWhereSql ? "$baseWhereSql AND " : "WHERE ") . "r.status = 'archived'", $params);
    $where[]  = 'r.status = ?';
    $params[] = $status;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$orderSql = match ($sort) {
    'oldest'          => 'ORDER BY r.uploaded_at ASC, r.id ASC',
    'title_asc'       => 'ORDER BY lower(r.title) ASC, r.id DESC',
    'most_downloaded' => 'ORDER BY r.download_count DESC, r.uploaded_at DESC',
    default           => 'ORDER BY r.uploaded_at DESC, r.id DESC',
};

$total      = (int)q_val("SELECT COUNT(*) $joins $whereSql", $params);
$totalPages = max(1, (int)ceil($total / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

$resources = q_all(
    "SELECT r.*,
            c.section_code, s.code AS subject_code, s.title AS subject_title,
            t.name AS term_name,
            un.title AS unit_title, un.week_number AS unit_week,
            up.name AS uploader_name
     $joins
     $whereSql
     $orderSql
     LIMIT ? OFFSET ?",
    array_merge($params, [$perPage, $offset])
);

// Populate filter dropdowns with subjects & terms relevant to this user
$accessibleCourses = accessible_courses_for($user);
$subjectOpts = ['0' => 'All Subjects'];
$termOpts    = ['0' => 'All Terms'];
$activeCourseBadge = null;
foreach ($accessibleCourses as $ac) {
    $subjectOpts[$ac['subject_id']] = $ac['subject_code'] . ' — ' . $ac['subject_title'];
    $termOpts[$ac['term_id']]       = $ac['term_name'];
    if ($courseId > 0 && (int)$ac['id'] === $courseId) {
        $activeCourseBadge = $ac['subject_code'] . ' · ' . $ac['section_code'];
    }
}
// Also include all subjects/terms for Admin
if ($user['role'] === 'admin') {
    foreach (q_all("SELECT id, code, title FROM subjects ORDER BY code ASC") as $s) {
        $subjectOpts[$s['id']] = $s['code'] . ' — ' . $s['title'];
    }
    foreach (q_all("SELECT id, name FROM terms ORDER BY is_current DESC, start_date DESC") as $t) {
        $termOpts[$t['id']] = $t['name'];
    }
}

$categoryOpts = ['' => 'All Categories'];
foreach ($CONFIG['uploads']['categories'] as $cat) {
    $categoryOpts[$cat] = $cat;
}
$fileTypeOpts = [
    ''     => 'All Types',
    'pdf'  => 'PDF',
    'docx' => 'DOCX',
    'pptx' => 'PPTX',
    'xlsx' => 'XLSX',
    'txt'  => 'TXT',
    'link' => 'External Link',
];
$sortOpts = [
    'newest'         => 'Newest First',
    'oldest'         => 'Oldest First',
    'title_asc'      => 'Title A–Z',
];
if ($canSeeStats) {
    $sortOpts['most_downloaded'] = 'Most Downloaded';
}

$currentQuery = array_filter([
    'q'          => $search,
    'subject_id' => $subjectId ?: null,
    'term_id'    => $termId ?: null,
    'course_id'  => $courseId ?: null,
    'category'   => $category,
    'file_type'  => $fileType,
    'status'     => $canFilterStatus ? $status : null,
    'sort'       => $sort,
], fn($v) => $v !== null && $v !== '');

$heroActions = $isManager
    ? '<a class="btn btn-gold" href="' . url('4-resources/upload.php' . ($courseId ? '?course_id=' . $courseId : '')) . '">' . icon('upload') . ' Upload Material</a>'
    : '';

page_header('Learning Materials');
page_hero(
    'Learning',
    'Materials',
    $isManager
        ? 'Manage lecture notes, modules, presentations, and reference links across your courses. Archive older items instead of deleting to keep history intact.'
        : 'Browse, filter, preview, and download learning materials for your courses.',
    $heroActions
);
?>
<div class="wrap">
  <!-- Search & Filter Panel -->
  <section class="panel">
    <?php if ($canFilterStatus): ?>
      <nav class="tabs" aria-label="Resource Status">
        <?php
        $activeHref   = '?' . http_build_query(array_merge($currentQuery, ['status' => 'active', 'page' => 1]));
        $archivedHref = '?' . http_build_query(array_merge($currentQuery, ['status' => 'archived', 'page' => 1]));
        ?>
        <a class="tab<?= $status === 'active' ? ' active" aria-current="page' : '' ?>" href="<?= e($activeHref) ?>">
          <?= icon('folder') ?> Active Materials (<span class="num"><?= $activeTabCount ?></span>)
        </a>
        <a class="tab<?= $status === 'archived' ? ' active" aria-current="page' : '' ?>" href="<?= e($archivedHref) ?>">
          <?= icon('archive') ?> Archived (<span class="num"><?= $archivedTabCount ?></span>)
        </a>
      </nav>
    <?php endif; ?>

    <div class="panel-body">
      <form method="get" data-auto-filter>
        <input type="hidden" name="page" value="1">

        <div class="filter-bar<?= $canFilterStatus ? ' with-status' : '' ?>">
          <div class="field">
            <label for="f-q">Search Materials &amp; Courses</label>
            <input id="f-q" name="q" type="search" value="<?= e($search) ?>" placeholder="Search title, description, course code, subject, program, or section">
          </div>
          <div class="field">
            <label for="f-subject">Subject</label>
            <select id="f-subject" name="subject_id"><?= select_options($subjectOpts, $subjectId) ?></select>
          </div>
          <div class="field">
            <label for="f-term">Semester / Term</label>
            <select id="f-term" name="term_id"><?= select_options($termOpts, $termId) ?></select>
          </div>
          <div class="field">
            <label for="f-cat">Category</label>
            <select id="f-cat" name="category"><?= select_options($categoryOpts, $category) ?></select>
          </div>
          <div class="field">
            <label for="f-type">File Type</label>
            <select id="f-type" name="file_type"><?= select_options($fileTypeOpts, $fileType) ?></select>
          </div>
          <?php if ($canFilterStatus): ?>
            <div class="field">
              <label for="f-status">Status</label>
              <select id="f-status" name="status">
                <?= select_options(['active' => 'Active', 'archived' => 'Archived'], $status) ?>
              </select>
            </div>
          <?php endif; ?>
        </div>

        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-top:14px;padding-top:14px;border-top:1px solid var(--line)">
          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <span class="muted" style="font-size:13px" data-filter-status>
              Showing <b class="num"><?= count($resources) ?></b> of <b class="num"><?= $total ?></b> material<?= $total === 1 ? '' : 's' ?>
            </span>
            <?php if ($activeCourseBadge): ?>
              <span class="chip blue">Course: <?= e($activeCourseBadge) ?></span>
            <?php endif; ?>
            <?php if ($search !== '' || $subjectId || $termId || $courseId || $category !== '' || $fileType !== ''): ?>
              <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/index.php' . ($canFilterStatus ? '?status=' . $status : '')) ?>">Reset Filters</a>
            <?php endif; ?>
          </div>

          <div style="display:flex;align-items:center;gap:8px">
            <label for="f-sort" style="font-size:12.5px;font-weight:700">Sort:</label>
            <select id="f-sort" name="sort" style="height:34px;border:1px solid var(--line-strong);border-radius:10px;padding:0 10px;background:var(--surface)">
              <?= select_options($sortOpts, $sort) ?>
            </select>
            <button class="btn btn-red btn-sm" type="submit"><?= icon('filter') ?> Apply</button>
          </div>
        </div>
      </form>
    </div>
  </section>

  <!-- Resources List (No horizontal scroll) -->
  <section class="panel">
    <div class="resource-list">
      <?php if (!$resources): ?>
        <div class="res-empty">
          No <?= $status === 'archived' ? 'archived' : '' ?> learning resources match your current filters.
        </div>
      <?php else: foreach ($resources as $r): ?>
        <article class="resource-row">
          <div class="res-main">
            <div class="res-icon-col">
              <?= file_type_badge($r['type'], $r['file_name']) ?>
            </div>
            <div class="res-body">
              <div class="res-head">
                <span class="res-title"><?= e($r['title']) ?></span>
                <?php if ($r['status'] === 'active' && is_new_resource($r['uploaded_at'])): ?>
                  <span class="chip new-badge">New</span>
                <?php endif; ?>
                <span class="chip blue"><?= e($r['category']) ?></span>
                <?php if ($r['status'] === 'archived'): ?>
                  <?= status_chip('archived') ?>
                <?php endif; ?>
              </div>

              <?php if ($r['description'] !== ''): ?>
                <p class="res-desc"><?= e($r['description']) ?></p>
              <?php endif; ?>

              <div class="res-meta">
                <a href="<?= url('3-syllabus/view.php?course_id=' . (int)$r['course_id']) ?>">
                  <?= e($r['subject_code']) ?> · <?= e($r['section_code']) ?>
                </a>
                <span class="res-sep">•</span>
                <span><?= e($r['term_name']) ?></span>
                <span class="res-sep">•</span>
                <span><?= e($r['uploader_name'] ?? 'Faculty') ?></span>
                <span class="res-sep">•</span>
                <span class="num"><?= e(fmt_date($r['uploaded_at'])) ?></span>
                <span class="res-sep">•</span>
                <span class="num"><?= $r['type'] === 'link' ? 'External Link' : e(format_bytes((int)$r['file_size'])) ?></span>
                <?php if ($canSeeStats): ?>
                  <span class="dl-stat" title="Total downloads / views">
                    <?= icon('download') ?>
                    <span><?= number_format((int)($r['download_count'] ?? 0)) ?> <?= $r['type'] === 'link' ? 'opens' : 'downloads' ?></span>
                  </span>
                <?php endif; ?>
              </div>

              <?php if (!empty($r['unit_title']) || ($r['type'] === 'file' && $r['file_name'])): ?>
                <div class="res-meta" style="margin-top:3px">
                  <?php if (!empty($r['unit_title'])): ?>
                    <span class="chip gray chip-wrap">Wk <?= (int)$r['unit_week'] ?>: <?= e($r['unit_title']) ?></span>
                  <?php endif; ?>
                  <?php if ($r['type'] === 'file' && $r['file_name']): ?>
                    <span class="res-file"><?= e($r['file_name']) ?></span>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <div class="res-actions">
            <?php if ($r['type'] === 'link'): ?>
              <a class="btn btn-red btn-sm" href="<?= url('4-resources/open.php?id=' . (int)$r['id']) ?>" target="_blank" rel="noopener noreferrer"><?= icon('external') ?> Open Link</a>
            <?php else: ?>
              <?php if (file_ext($r['file_name']) === 'pdf'): ?>
                <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/download.php?id=' . (int)$r['id'] . '&inline=1') ?>" target="_blank" rel="noopener" title="Open PDF in browser"><?= icon('eye') ?> View PDF</a>
              <?php endif; ?>
              <a class="btn btn-red btn-sm" href="<?= url('4-resources/download.php?id=' . (int)$r['id']) ?>" title="Download file"><?= icon('download') ?> Download</a>
            <?php endif; ?>

            <?php if ($isManager): ?>
              <a class="btn btn-ghost btn-sm" href="<?= url('4-resources/edit.php?id=' . (int)$r['id']) ?>" title="Edit details or view history"><?= icon('edit') ?></a>

              <?php if ($r['status'] === 'active'): ?>
                <form method="post" action="<?= url('4-resources/action.php') ?>" class="inline"
                      data-confirm-modal="Archive '<?= e($r['title']) ?>'? It will be hidden from students and moved to your Archived tab where you can restore it anytime."
                      data-confirm-title="Archive Material (Recommended)"
                      data-confirm-ok="Archive">
                  <?= csrf_field() ?>
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <input type="hidden" name="action" value="archive">
                  <button class="btn btn-ghost btn-sm" type="submit" title="Archive (recommended over deleting)"><?= icon('archive') ?></button>
                </form>
              <?php else: ?>
                <form method="post" action="<?= url('4-resources/action.php') ?>" class="inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <input type="hidden" name="action" value="restore">
                  <button class="btn btn-gold btn-sm" type="submit" title="Restore to active materials"><?= icon('restore') ?> Restore</button>
                </form>
              <?php endif; ?>

              <form method="post" action="<?= url('4-resources/action.php') ?>" class="inline"
                    data-confirm-modal="Permanently delete '<?= e($r['title']) ?>'? This removes the file and its history forever. Tip: Archive instead if you may need it later."
                    data-confirm-title="Delete Learning Resource"
                    data-confirm-ok="Delete Permanently">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="action" value="delete">
                <button class="btn btn-danger-ghost btn-sm" type="submit" title="Delete permanently"><?= icon('trash') ?></button>
              </form>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; endif; ?>
    </div>
    <?= pagination_bar($page, $totalPages, $currentQuery) ?>
  </section>
</div>
<?php
page_footer();
