<?php
// What this file does: Streams an uploaded syllabus file (PDF or DOCX) after verifying course access and published status.
// Who can use it: Enrolled Students (published only), assigned Faculty, Department Chair, and Admin.
// What it uses: shared/bootstrap.php, can_view_course(), database/uploads/, and syllabi table.
require __DIR__ . '/../shared/bootstrap.php';

$user     = require_login();
$courseId = parse_positive_id($_GET['course_id'] ?? 0);
$inline   = isset($_GET['inline']) && $_GET['inline'] === '1';

if ($courseId <= 0 || !can_view_course($user, $courseId)) {
    audit('access_denied', 'syllabus_download', $courseId, ['role' => $user['role']]);
    render_error(403, 'Access denied', 'You are not enrolled in or assigned to this course.');
}

$syllabus = q_one("SELECT * FROM syllabi WHERE course_id = ?", [$courseId]);
if (!$syllabus || empty($syllabus['file_path'])) {
    render_unavailable_material('No syllabus document is attached to this course.');
}

if ($user['role'] === 'student' && $syllabus['status'] !== 'published') {
    audit('access_denied', 'syllabus_download_draft', $courseId);
    render_unavailable_material('This syllabus is not published yet.');
}

global $CONFIG;
$fullPath = $CONFIG['uploads']['dir'] . '/' . basename((string)$syllabus['file_path']);
if (!is_file($fullPath)) {
    render_unavailable_material('The syllabus file is no longer available on the server.');
}

$downloadName = preg_replace('/["\r\n]/', '', (string)($syllabus['file_name'] ?: 'syllabus.pdf'));
$mimeType     = (string)($syllabus['mime_type'] ?: 'application/octet-stream');
$isPdf        = file_ext($downloadName) === 'pdf';
$disposition  = ($inline && $isPdf) ? 'inline' : 'attachment';

header('Content-Type: ' . $mimeType);
header('Content-Disposition: ' . $disposition . '; filename="' . $downloadName . '"');
header('Content-Length: ' . filesize($fullPath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');

readfile($fullPath);
exit;
