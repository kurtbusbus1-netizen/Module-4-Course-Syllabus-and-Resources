<?php
// What this file does: Streams an uploaded learning file (download or inline PDF) and records the download count.
// Who can use it: Enrolled Students (active + published only), assigned Faculty, Department Chair, and Admin.
// What it uses: shared/bootstrap.php, can_view_course(), database/uploads/, resources, and resource_downloads tables.
require __DIR__ . '/../shared/bootstrap.php';

$user       = require_login();
$resourceId = parse_positive_id($_GET['id'] ?? 0);
$inline     = isset($_GET['inline']) && $_GET['inline'] === '1';

$resource = $resourceId > 0 ? q_one(
    "SELECT r.*, COALESCE(sy.status, 'draft') AS syllabus_status
     FROM resources r
     LEFT JOIN syllabi sy ON sy.course_id = r.course_id
     WHERE r.id = ?",
    [$resourceId]
) : null;

if (!$resource || $resource['type'] !== 'file' || empty($resource['stored_name'])) {
    render_unavailable_material('This learning material could not be found or has been removed.');
}

$courseId = (int)$resource['course_id'];
if (!can_view_course($user, $courseId)) {
    audit('access_denied', 'resource_download', $resourceId, ['role' => $user['role']]);
    render_error(403, 'Access denied', 'You are not enrolled in or assigned to this course.');
}

// Students can only access active resources in courses with a published syllabus
if ($user['role'] === 'student') {
    if ($resource['status'] !== 'active') {
        audit('access_denied', 'resource_download_archived', $resourceId);
        render_unavailable_material('This material was archived by your instructor and is no longer available.');
    }
    if ($resource['syllabus_status'] !== 'published') {
        audit('access_denied', 'resource_download_unpublished', $resourceId);
        render_unavailable_material('This course is currently unpublished, so its materials are temporarily unavailable.');
    }
}

global $CONFIG;
$fullPath = $CONFIG['uploads']['dir'] . '/' . basename((string)$resource['stored_name']);
if (!is_file($fullPath)) {
    log_error_line("Missing uploaded file on disk for resource #$resourceId: $fullPath");
    render_unavailable_material('This file is no longer available on the server.');
}

$downloadName = preg_replace('/["\r\n]/', '', (string)($resource['file_name'] ?: 'download'));
$mimeType     = (string)($resource['mime_type'] ?: 'application/octet-stream');
$isPdf        = file_ext($downloadName) === 'pdf';
$disposition  = ($inline && $isPdf) ? 'inline' : 'attachment';

// Record download / view count so faculty can see what students use
try {
    q("UPDATE resources SET download_count = download_count + 1 WHERE id = ?", [$resourceId]);
    q(
        "INSERT INTO resource_downloads (resource_id, user_id, mode, downloaded_at) VALUES (?, ?, ?, ?)",
        [$resourceId, (int)$user['id'], $disposition === 'inline' ? 'inline' : 'download', now_sql()]
    );
} catch (Throwable $ex) {
    log_error_line('Download count update failed: ' . $ex->getMessage());
}

header('Content-Type: ' . $mimeType);
header('Content-Disposition: ' . $disposition . '; filename="' . $downloadName . '"');
header('Content-Length: ' . filesize($fullPath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');

readfile($fullPath);
exit;
