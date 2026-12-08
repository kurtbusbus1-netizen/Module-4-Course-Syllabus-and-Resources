<?php
// What this file does: Centralizes program/enrollment notification recipients, delivery, visibility guards, and archive/unenroll sync.
// Who can use it: Internal helper loaded automatically by shared/bootstrap.php.
// What it uses: Database helpers (q, q_one, q_all, q_val), escape_like(), fetch_course(), can_view_course(), and now_sql().

/**
 * Inserts a single notification row for one user.
 */
function notify_user(
    int $userId,
    string $type,
    string $title,
    string $message,
    string $link = '',
    ?int $courseId = null,
    ?int $resourceId = null
): void {
    try {
        q(
            "INSERT INTO notifications (user_id, course_id, resource_id, type, title, message, link, is_read, is_hidden, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, 0, ?)",
            [$userId, $courseId, $resourceId, $type, $title, $message, $link, now_sql()]
        );
    } catch (Throwable $ex) {
        log_error_line('Notification insert failed: ' . $ex->getMessage());
    }
}

/**
 * Sends a system-only notification to Admins (e.g., account, enrollment, or system error notices).
 * Never use this for course, syllabus, or learning resource events — use notify_course_event() instead.
 */
function notify_system_admins(string $title, string $message, string $link = '', ?int $excludeUserId = null): int
{
    $admins = q_all("SELECT id FROM users WHERE role = 'admin'");
    $count  = 0;
    foreach ($admins as $row) {
        $uid = (int)$row['id'];
        if ($excludeUserId !== null && $uid === $excludeUserId) {
            continue;
        }
        notify_user($uid, 'system', $title, $message, $link, null, null);
        $count++;
    }
    return $count;
}

/**
 * SINGLE SOURCE OF TRUTH for who receives course, syllabus, and resource notifications.
 *
 * Rules enforced here:
 * - Students: ONLY students currently enrolled in $courseId whose program matches the course's program.
 * - Faculty:  ONLY the course's assigned instructor (matching the course's program).
 * - Chair:    ONLY Department Chair(s) whose program matches the course's program.
 * - Dean:     ONLY for final-stage Dean approval events (college-wide).
 * - Admin:    NEVER notified for course, syllabus, or resource events.
 *
 * @return int[] Deduplicated list of recipient user IDs.
 */
function get_notification_recipients(int $courseId, string $event, ?int $excludeUserId = null): array
{
    if ($courseId <= 0) {
        return [];
    }
    $course = q_one("SELECT id, program_id, instructor_id FROM courses WHERE id = ?", [$courseId]);
    if (!$course) {
        return [];
    }

    $programId    = (int)($course['program_id'] ?? 0);
    $instructorId = (int)($course['instructor_id'] ?? 0);
    $ids          = [];

    switch ($event) {
        // Enrolled students in this exact course & program
        case 'resource_uploaded':
        case 'syllabus_published_students':
            if ($programId > 0) {
                $rows = q_all(
                    "SELECT e.student_id AS id
                     FROM enrollments e
                     JOIN users u ON u.id = e.student_id
                     WHERE e.course_id = ? AND u.role = 'student' AND u.program_id = ?",
                    [$courseId, $programId]
                );
                foreach ($rows as $r) {
                    $ids[] = (int)$r['id'];
                }
            }
            break;

        // Assigned instructor of this exact course & program
        case 'course_assigned':
        case 'syllabus_endorsed_faculty':
        case 'syllabus_published_faculty':
        case 'syllabus_returned_faculty':
            if ($instructorId > 0 && $programId > 0) {
                $validInst = (int)q_val(
                    "SELECT id FROM users WHERE id = ? AND role = 'faculty' AND program_id = ?",
                    [$instructorId, $programId]
                );
                if ($validInst > 0) {
                    $ids[] = $validInst;
                }
            }
            break;

        // Department Chair(s) whose program matches this course's program
        case 'syllabus_submitted':
        case 'syllabus_published_chair':
        case 'syllabus_returned_chair':
            if ($programId > 0) {
                $rows = q_all(
                    "SELECT id FROM users WHERE role = 'chair' AND program_id = ?",
                    [$programId]
                );
                foreach ($rows as $r) {
                    $ids[] = (int)$r['id'];
                }
            }
            break;

        // College-wide Dean for final-stage syllabus approval only
        case 'syllabus_pending_dean':
            $rows = q_all("SELECT id FROM users WHERE role = 'dean'");
            foreach ($rows as $r) {
                $ids[] = (int)$r['id'];
            }
            break;
    }

    // Deduplicate and exclude the actor if requested
    $unique = [];
    foreach ($ids as $uid) {
        if ($uid <= 0) {
            continue;
        }
        if ($excludeUserId !== null && $uid === $excludeUserId) {
            continue;
        }
        $unique[$uid] = $uid;
    }
    return array_values($unique);
}

/**
 * Delivers a course/syllabus/resource notification strictly to the recipients approved by
 * get_notification_recipients(). Returns the number of notifications created.
 */
function notify_course_event(
    int $courseId,
    string $event,
    string $type,
    string $title,
    string $message,
    string $link = '',
    ?int $resourceId = null,
    ?int $excludeUserId = null
): int {
    $recipients = get_notification_recipients($courseId, $event, $excludeUserId);
    foreach ($recipients as $uid) {
        notify_user($uid, $type, $title, $message, $link, $courseId, $resourceId);
    }
    return count($recipients);
}

/**
 * Notifies ONLY enrolled students of the course when a new learning material is posted,
 * then immediately syncs visibility (so students only see it if the course syllabus is published).
 * Returns a short plain-English summary string for the flash banner.
 */
function notify_material_posted(
    int $courseId,
    int $resourceId,
    string $title,
    string $category,
    array $uploader,
    string $verb = 'uploaded'
): string {
    $courseInfo = fetch_course($courseId);
    $subject    = $courseInfo['subject_code'] ?? 'course';
    $section    = $courseInfo['section_code'] ?? '';
    $notifTitle = 'New material in ' . $subject . ($section !== '' ? ' (' . $section . ')' : '');
    $notifMsg   = $uploader['name'] . ' ' . $verb . ' "' . $title . '" (' . $category . ').';
    $notifLink  = '3-syllabus/view.php?course_id=' . $courseId . '&tab=resources&resource_id=' . $resourceId;

    $studentCount = notify_course_event(
        $courseId,
        'resource_uploaded',
        'resource',
        $notifTitle,
        $notifMsg,
        $notifLink,
        $resourceId,
        (int)$uploader['id']
    );

    refresh_resource_notifications($resourceId);

    $isPublished = (($courseInfo['syllabus_status'] ?? 'draft') === 'published');
    if ($studentCount === 0) {
        return 'No enrolled students to notify yet.';
    }
    return $isPublished
        ? "Notified $studentCount enrolled student(s)."
        : "Saved for $studentCount enrolled student(s) (they will see it once the syllabus is published).";
}

/**
 * Role-aware SQL safety net used when reading notifications or counting unread badges.
 * Guarantees users ONLY see notifications for courses/programs they currently have access to.
 */
function visible_notification_guard_for(string $role): string
{
    if ($role === 'student') {
        return " AND course_id IS NOT NULL"
             . " AND EXISTS ("
             . "     SELECT 1 FROM enrollments e"
             . "     JOIN courses c ON c.id = e.course_id"
             . "     JOIN users u ON u.id = e.student_id"
             . "     WHERE e.course_id = notifications.course_id"
             . "       AND e.student_id = notifications.user_id"
             . "       AND u.program_id IS NOT NULL"
             . "       AND c.program_id = u.program_id"
             . " )"
             . " AND (type <> 'syllabus' OR course_id IN (SELECT course_id FROM syllabi WHERE status = 'published'))"
             . " AND (type <> 'resource' OR (resource_id IS NOT NULL AND resource_id IN ("
             . "     SELECT r.id FROM resources r JOIN syllabi sy ON sy.course_id = r.course_id"
             . "     WHERE r.status = 'active' AND sy.status = 'published'"
             . " )))";
    }

    if ($role === 'faculty') {
        return " AND (course_id IS NULL OR EXISTS ("
             . "     SELECT 1 FROM courses c"
             . "     JOIN users u ON u.id = notifications.user_id"
             . "     WHERE c.id = notifications.course_id"
             . "       AND c.instructor_id = u.id"
             . "       AND u.program_id IS NOT NULL"
             . "       AND c.program_id = u.program_id"
             . " ))"
             . " AND (resource_id IS NULL OR resource_id IN (SELECT id FROM resources WHERE status = 'active'))";
    }

    if ($role === 'chair') {
        return " AND (course_id IS NULL OR EXISTS ("
             . "     SELECT 1 FROM courses c"
             . "     JOIN users u ON u.id = notifications.user_id"
             . "     WHERE c.id = notifications.course_id"
             . "       AND u.program_id IS NOT NULL"
             . "       AND c.program_id = u.program_id"
             . " ))"
             . " AND (resource_id IS NULL OR resource_id IN (SELECT id FROM resources WHERE status = 'active'))";
    }

    if ($role === 'admin') {
        // Admin only sees system notifications, never course/syllabus/resource notifications
        return " AND course_id IS NULL AND type NOT IN ('resource', 'syllabus', 'approval', 'returned', 'course')";
    }

    // Dean (college-wide syllabus review)
    return " AND (course_id IS NULL OR course_id IN (SELECT id FROM courses))"
         . " AND (resource_id IS NULL OR resource_id IN (SELECT id FROM resources WHERE status = 'active'))";
}

/**
 * Returns visible notifications for a signed-in user (newest first).
 */
function get_visible_notifications(array $user, int $limit = 60, bool $unreadOnly = false): array
{
    $role   = (string)($user['role'] ?? '');
    $where  = "WHERE user_id = ? AND is_hidden = 0" . visible_notification_guard_for($role);
    $params = [(int)$user['id']];

    if ($unreadOnly) {
        $where .= " AND is_read = 0";
    }

    $params[] = max(1, $limit);
    return q_all("SELECT * FROM notifications $where ORDER BY id DESC LIMIT ?", $params);
}

/**
 * Counts unread, currently visible notifications for the topbar bell badge.
 */
function unread_notification_count(int $userId): int
{
    $role  = (string)(q_val("SELECT role FROM users WHERE id = ?", [$userId]) ?: '');
    $where = "WHERE user_id = ? AND is_hidden = 0 AND is_read = 0" . visible_notification_guard_for($role);
    return (int)q_val("SELECT COUNT(*) FROM notifications $where", [$userId]);
}

/**
 * Checks on demand whether a user is still allowed to open a specific notification row.
 * Used as a server-side safety net by 1-accounts/notifications.php before redirecting.
 */
function can_open_notification(array $user, array $notif): bool
{
    $role     = (string)($user['role'] ?? '');
    $courseId = (int)($notif['course_id'] ?? 0);
    $resId    = (int)($notif['resource_id'] ?? 0);
    $type     = (string)($notif['type'] ?? '');

    if ($role === 'admin' && ($courseId > 0 || in_array($type, ['resource', 'syllabus', 'approval', 'returned', 'course'], true))) {
        return false;
    }
    if ($courseId > 0 && !can_view_course($user, $courseId)) {
        return false;
    }
    if ($resId > 0) {
        $resRow = q_one(
            "SELECT r.id, r.status, r.course_id, COALESCE(sy.status, 'draft') AS syl_status
             FROM resources r
             LEFT JOIN syllabi sy ON sy.course_id = r.course_id
             WHERE r.id = ?",
            [$resId]
        );
        if (!$resRow || $resRow['status'] !== 'active') {
            return false;
        }
        if ($role === 'student' && $resRow['syl_status'] !== 'published') {
            return false;
        }
        if (!can_view_course($user, (int)$resRow['course_id'])) {
            return false;
        }
    }
    if ($type === 'syllabus' && $courseId > 0 && $role === 'student') {
        $sylStatus = (string)(q_val("SELECT status FROM syllabi WHERE course_id = ?", [$courseId]) ?: 'draft');
        if ($sylStatus !== 'published') {
            return false;
        }
    }
    return true;
}

/**
 * Single source of truth for resource notification visibility.
 * Called on archive, restore, delete, upload, edit, syllabus publish/unpublish, and enroll/unenroll.
 * - Deleted resource: removes all notifications for that resource.
 * - Moved to another course: removes stale notifications pointing to the old course.
 * - Archived resource: hides notifications for everyone.
 * - Active resource: visible ONLY to currently enrolled students in the course's program when the syllabus is published.
 */
function refresh_resource_notifications(int $resourceId): void
{
    if ($resourceId <= 0) {
        return;
    }
    $row = q_one(
        "SELECT r.id, r.title, r.status AS resource_status, r.course_id, c.program_id,
                COALESCE(sy.status, 'draft') AS syllabus_status
         FROM resources r
         JOIN courses c ON c.id = r.course_id
         LEFT JOIN syllabi sy ON sy.course_id = r.course_id
         WHERE r.id = ?",
        [$resourceId]
    );

    if (!$row) {
        q("DELETE FROM notifications WHERE resource_id = ?", [$resourceId]);
        return;
    }

    $courseId  = (int)$row['course_id'];
    $programId = (int)($row['program_id'] ?? 0);

    // Link any legacy notifications matching this course + quoted title
    if ($row['title'] !== '') {
        q(
            "UPDATE notifications
             SET resource_id = ?
             WHERE resource_id IS NULL
               AND type = 'resource'
               AND course_id = ?
               AND message LIKE ? ESCAPE '\\'",
            [$resourceId, $courseId, '%"' . escape_like((string)$row['title']) . '"%']
        );
    }

    // Remove stale notifications pointing to an old course if the resource was moved
    q("DELETE FROM notifications WHERE resource_id = ? AND course_id IS NOT NULL AND course_id <> ?", [$resourceId, $courseId]);

    // Archived resource: hide all notifications for this resource
    if ($row['resource_status'] !== 'active') {
        q("UPDATE notifications SET is_hidden = 1 WHERE resource_id = ?", [$resourceId]);
        return;
    }

    // Default to hidden, then unhide ONLY currently eligible recipients (prevents stale/unenrolled leaks)
    q("UPDATE notifications SET is_hidden = 1 WHERE resource_id = ?", [$resourceId]);

    // Enrolled students in the same program see it ONLY when the course syllabus is published
    if ($row['syllabus_status'] === 'published' && $programId > 0) {
        q(
            "UPDATE notifications
             SET is_hidden = 0
             WHERE resource_id = ?
               AND user_id IN (
                   SELECT e.student_id
                   FROM enrollments e
                   JOIN users u ON u.id = e.student_id
                   WHERE e.course_id = ? AND u.role = 'student' AND u.program_id = ?
               )",
            [$resourceId, $courseId, $programId]
        );
    }
}

/**
 * Single unified refresh for ALL notifications tied to a course offering.
 * Handles: archived/restored/deleted resources, published/unpublished syllabi,
 * and unenrolled/re-enrolled students (hiding on drop, restoring on re-enroll with zero duplicates),
 * plus instructor reassignment or program changes.
 */
function refresh_course_notifications(int $courseId): void
{
    if ($courseId <= 0) {
        return;
    }
    $course = q_one(
        "SELECT c.id, c.program_id, c.instructor_id, COALESCE(sy.status, 'draft') AS syl_status
         FROM courses c
         LEFT JOIN syllabi sy ON sy.course_id = c.id
         WHERE c.id = ?",
        [$courseId]
    );
    if (!$course) {
        return;
    }

    $programId    = (int)($course['program_id'] ?? 0);
    $instructorId = (int)($course['instructor_id'] ?? 0);
    $isPublished  = ($course['syl_status'] === 'published');

    // 1. Refresh every resource belonging to this course (handles active/archived, published, and enrollment)
    $resources = q_all("SELECT id FROM resources WHERE course_id = ?", [$courseId]);
    foreach ($resources as $res) {
        refresh_resource_notifications((int)$res['id']);
    }

    // 2. Refresh student-facing non-resource notifications (e.g., syllabus published) for this course:
    //    Hide all first, then show ONLY for currently enrolled matching-program students when syllabus is published
    q(
        "UPDATE notifications
         SET is_hidden = 1
         WHERE course_id = ?
           AND resource_id IS NULL
           AND user_id IN (SELECT id FROM users WHERE role = 'student')",
        [$courseId]
    );
    if ($isPublished && $programId > 0) {
        q(
            "UPDATE notifications
             SET is_hidden = 0
             WHERE course_id = ?
               AND resource_id IS NULL
               AND type = 'syllabus'
               AND user_id IN (
                   SELECT e.student_id
                   FROM enrollments e
                   JOIN users u ON u.id = e.student_id
                   WHERE e.course_id = ? AND u.role = 'student' AND u.program_id = ?
               )",
            [$courseId, $courseId, $programId]
        );
    }

    // 3. Refresh faculty notifications for this course (only visible to current assigned instructor in same program)
    q(
        "UPDATE notifications
         SET is_hidden = CASE WHEN user_id = ? THEN 0 ELSE 1 END
         WHERE course_id = ?
           AND resource_id IS NULL
           AND user_id IN (SELECT id FROM users WHERE role = 'faculty')",
        [$instructorId, $courseId]
    );

    // 4. Refresh Chair notifications for this course (only visible to chairs in this course's program)
    if ($programId > 0) {
        q(
            "UPDATE notifications
             SET is_hidden = CASE
                 WHEN user_id IN (SELECT id FROM users WHERE role = 'chair' AND program_id = ?) THEN 0
                 ELSE 1
             END
             WHERE course_id = ?
               AND resource_id IS NULL
               AND user_id IN (SELECT id FROM users WHERE role = 'chair')",
            [$programId, $courseId]
        );
    }
}
