<?php
// What this file does: Shows the user's notification inbox and safely validates links before opening them.
// Who can use it: All signed-in roles (Admin, Department Chair, Faculty, Student).
// What it uses: shared/bootstrap.php, shared/notifications.php, and notifications table.
require __DIR__ . '/../shared/bootstrap.php';

$user = require_login();
$uid  = (int)$user['id'];

/**
 * Validates that a notification's target resource or syllabus is still accessible before redirecting.
 */
function open_notification_target(array $user, int $nid, bool $markAsRead): never
{
    $uid   = (int)$user['id'];
    $notif = $nid > 0
        ? q_one("SELECT * FROM notifications WHERE id = ? AND user_id = ? AND is_hidden = 0", [$nid, $uid])
        : null;
    if (!$notif) {
        render_unavailable_material('This notification or material is no longer available.');
    }

    // Safety net: confirm the user is STILL enrolled (student), assigned (faculty), or chairs the program (chair),
    // and that any linked resource/syllabus is still active and published.
    if (!can_open_notification($user, $notif)) {
        if (!empty($notif['resource_id'])) {
            refresh_resource_notifications((int)$notif['resource_id']);
        } elseif (!empty($notif['course_id'])) {
            refresh_course_notifications((int)$notif['course_id']);
        }
        render_unavailable_material('This notification or course material is no longer available to your account.');
    }

    if ($markAsRead) {
        q("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?", [$nid, $uid]);
    }
    if (!empty($notif['link']) && !preg_match('#^https?://#i', (string)$notif['link'])) {
        redirect((string)$notif['link']);
    }
    redirect('1-accounts/notifications.php');
}

// Read-only GET fallback for bookmarked links (never modifies database state on GET)
if (isset($_GET['open'])) {
    open_notification_target($user, parse_positive_id($_GET['open']), false);
}

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'open') {
        open_notification_target($user, parse_positive_id($_POST['id'] ?? 0), true);
    } elseif ($action === 'mark_all_read') {
        q("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_hidden = 0 AND is_read = 0", [$uid]);
        flash('ok', 'All notifications marked as read.');
    } elseif ($action === 'mark_read') {
        $nid = parse_positive_id($_POST['id'] ?? 0);
        if ($nid > 0) {
            q("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ? AND is_hidden = 0", [$nid, $uid]);
        }
    } elseif ($action === 'clear_read') {
        q("DELETE FROM notifications WHERE user_id = ? AND is_hidden = 0 AND is_read = 1", [$uid]);
        flash('ok', 'Cleared read notifications.');
    }
    redirect('1-accounts/notifications.php');
}

$filter      = ($_GET['filter'] ?? 'all') === 'unread' ? 'unread' : 'all';
$allVisible  = get_visible_notifications($user, 50, false);
$unreadTotal = unread_notification_count($uid);
$allTotal    = count($allVisible);
$items       = $filter === 'unread' ? get_visible_notifications($user, 50, true) : $allVisible;

$heroActions = '';
if ($unreadTotal > 0) {
    $heroActions .= '<form method="post" class="inline">' . csrf_field()
        . '<input type="hidden" name="action" value="mark_all_read">'
        . '<button class="btn btn-gold" type="submit">' . icon('check') . ' Mark All Read</button></form>';
}
if ($allTotal > $unreadTotal) {
    $heroActions .= '<form method="post" class="inline">' . csrf_field()
        . '<input type="hidden" name="action" value="clear_read">'
        . '<button class="btn btn-ghost-light" type="submit">Clear Read</button></form>';
}

page_header('Notifications');
page_hero(
    'My',
    'Notifications',
    'Stay updated when new course materials are posted or when syllabus approvals change.',
    $heroActions
);
?>
<div class="wrap">
  <section class="panel">
    <nav class="tabs" aria-label="Notification Filter">
      <a class="tab<?= $filter === 'all' ? ' active" aria-current="page' : '' ?>" href="<?= url('1-accounts/notifications.php') ?>">
        All (<span class="num"><?= $allTotal ?></span>)
      </a>
      <a class="tab<?= $filter === 'unread' ? ' active" aria-current="page' : '' ?>" href="<?= url('1-accounts/notifications.php?filter=unread') ?>">
        Unread (<span class="num"><?= $unreadTotal ?></span>)
      </a>
    </nav>

    <div class="resource-list">
      <?php if (!$items): ?>
        <div class="res-empty">
          <?= $filter === 'unread' ? 'You are all caught up — no unread notifications.' : 'No notifications yet.' ?>
        </div>
      <?php else: foreach ($items as $n):
        $isUnread = ((int)$n['is_read'] === 0);
        $badgeMap = [
            'course'   => ['blue',  'Course Assigned'],
            'resource' => ['blue',  'New Material'],
            'approval' => ['amber', 'Review Needed'],
            'syllabus' => ['green', 'Syllabus'],
            'returned' => ['red',   'Revision Needed'],
        ];
        [$bCls, $bLbl] = $badgeMap[$n['type']] ?? ['gray', 'Update'];
      ?>
        <div class="notif-row<?= $isUnread ? ' is-unread' : '' ?>">
          <div style="display:flex;gap:12px;align-items:flex-start;min-width:0;flex:1">
            <span class="notif-dot<?= $isUnread ? '' : ' read' ?>" aria-hidden="true"></span>
            <div style="min-width:0;flex:1">
              <div class="res-head">
                <b style="color:var(--ink);font-size:14.5px"><?= e($n['title']) ?></b>
                <span class="chip <?= $bCls ?>"><?= e($bLbl) ?></span>
                <?php if ($isUnread): ?><span class="chip new-badge">Unread</span><?php endif; ?>
              </div>
              <?php if ($n['message'] !== ''): ?>
                <p class="res-desc" style="margin-top:4px"><?= e($n['message']) ?></p>
              <?php endif; ?>
              <div class="muted num" style="font-size:12px;margin-top:5px"><?= e(fmt_datetime($n['created_at'])) ?></div>
            </div>
          </div>

          <div class="res-actions">
            <?php if ($n['link'] !== ''): ?>
              <form method="post" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="open">
                <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                <button class="btn btn-red btn-sm" type="submit">Open <?= icon('arrow') ?></button>
              </form>
            <?php endif; ?>
            <?php if ($isUnread): ?>
              <form method="post" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="mark_read">
                <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                <button class="btn btn-ghost btn-sm" type="submit">Mark Read</button>
              </form>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; endif; ?>
    </div>
  </section>
</div>
<?php
page_footer();
