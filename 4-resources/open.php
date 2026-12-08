<?php
// What this file does: Verifies access to an external reference link, counts the open, and redirects to the validated http/https URL.
// Who can use it: Enrolled Students (active + published only), assigned Faculty, Department Chair, and Admin.
// What it uses: shared/bootstrap.php, can_view_course(), validate_http_url(), resources, and resource_downloads tables.
require __DIR__ . '/../shared/bootstrap.php';

$user       = require_login();
$resourceId = parse_positive_id($_GET['id'] ?? 0);

$resource = $resourceId > 0 ? q_one(
    "SELECT r.*, COALESCE(sy.status, 'draft') AS syllabus_status
     FROM resources r
     LEFT JOIN syllabi sy ON sy.course_id = r.course_id
     WHERE r.id = ?",
    [$resourceId]
) : null;

if (!$resource || $resource['type'] !== 'link' || empty($resource['url'])) {
    render_unavailable_material('This external reference link is no longer available.');
}

if (!can_view_course($user, (int)$resource['course_id'])) {
    render_error(403, 'Access denied', 'You are not enrolled in or assigned to this course.');
}
if ($user['role'] === 'student') {
    if ($resource['status'] !== 'active') {
        render_unavailable_material('This material was archived by your instructor and is no longer available.');
    }
    if ($resource['syllabus_status'] !== 'published') {
        render_unavailable_material('This course is currently unpublished, so its materials are temporarily unavailable.');
    }
}

$urlCheck = validate_http_url((string)$resource['url']);
if (!$urlCheck['ok']) {
    render_unavailable_material('This reference link is no longer valid.');
}

q("UPDATE resources SET download_count = download_count + 1 WHERE id = ?", [$resourceId]);
q("INSERT INTO resource_downloads (resource_id, user_id, mode, downloaded_at) VALUES (?, ?, 'link', ?)", [$resourceId, (int)$user['id'], now_sql()]);

header('Location: ' . $urlCheck['value']);
exit;
