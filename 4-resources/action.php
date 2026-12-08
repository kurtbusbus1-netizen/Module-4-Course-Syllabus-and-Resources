<?php
// What this file does: Handles Archive, Restore, and Permanent Delete for a learning material and syncs notifications.
// Who can use it: Assigned Faculty (for their own courses) and Admin (POST with CSRF only).
// What it uses: shared/bootstrap.php, shared/uploads.php, shared/notifications.php, and resources table.
require __DIR__ . '/../shared/bootstrap.php';

$user = require_role('faculty', 'admin');
if (!is_post()) {
    render_error(405, 'Method not allowed', 'Resource actions must be submitted via a secure form.');
}
verify_csrf();

$resourceId = parse_positive_id($_POST['id'] ?? 0);
$action     = input('action');
$resource   = $resourceId > 0 ? q_one("SELECT * FROM resources WHERE id = ?", [$resourceId]) : null;

if (!$resource) {
    flash('error', 'Resource not found.');
    redirect('4-resources/index.php');
}

if (!can_manage_course($user, (int)$resource['course_id'])) {
    audit('access_denied', 'resource_action', $resourceId, ['action' => $action]);
    render_error(403, 'Access denied', 'You cannot modify resources for courses not assigned to you.');
}

if ($action === 'archive') {
    q("UPDATE resources SET status = 'archived', updated_at = ? WHERE id = ?", [now_sql(), $resourceId]);
    refresh_resource_notifications($resourceId);
    log_resource_history($resourceId, 'archived', 'Moved to archived materials (hidden from students).', (int)$user['id']);
    audit('archive_resource', 'resource', $resourceId, ['title' => $resource['title']]);
    flash('ok', '"' . $resource['title'] . '" was archived. You can restore it anytime from the Archived tab.');
    redirect('4-resources/index.php?status=active');
}

if ($action === 'restore') {
    q("UPDATE resources SET status = 'active', updated_at = ? WHERE id = ?", [now_sql(), $resourceId]);
    refresh_resource_notifications($resourceId);
    log_resource_history($resourceId, 'restored', 'Restored to active learning resources.', (int)$user['id']);
    audit('restore_resource', 'resource', $resourceId, ['title' => $resource['title']]);
    flash('ok', '"' . $resource['title'] . '" was restored to active materials.');
    redirect('4-resources/index.php?status=active');
}

if ($action === 'delete') {
    $title = (string)$resource['title'];
    if ($resource['type'] === 'file' && !empty($resource['stored_name'])) {
        delete_stored_file((string)$resource['stored_name']);
    }
    q("DELETE FROM resources WHERE id = ?", [$resourceId]);
    refresh_resource_notifications($resourceId);
    audit('delete_resource', 'resource', $resourceId, ['title' => $title]);
    flash('ok', '"' . $title . '" was permanently deleted.');
    redirect('4-resources/index.php');
}

flash('error', 'Unknown resource action.');
redirect('4-resources/index.php');
