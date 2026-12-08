<?php
// What this file does: Displays a paginated, searchable security and activity audit log.
// Who can use it: Admin only.
// What it uses: shared/bootstrap.php, escape_like(), parse_positive_id(), and audit_log table.
require __DIR__ . '/../shared/bootstrap.php';

require_role('admin');

$filterAction = input('action_filter');
$page         = max(1, parse_positive_id($_GET['page'] ?? 1));
$perPage      = 15;

$where  = [];
$params = [];
if ($filterAction !== '') {
    $where[]  = "lower(action) LIKE ? ESCAPE '\\'";
    $params[] = '%' . escape_like(mb_strtolower($filterAction)) . '%';
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$total      = (int)q_val("SELECT COUNT(*) FROM audit_log $whereSql", $params);
$totalPages = max(1, (int)ceil($total / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

$logs = q_all(
    "SELECT * FROM audit_log $whereSql ORDER BY id DESC LIMIT ? OFFSET ?",
    array_merge($params, [$perPage, $offset])
);

page_header('Audit Log');
page_hero('Security', 'Audit Log', 'Chronological record of logins, syllabus updates, resource uploads, and administrative changes.');
?>
<div class="wrap">
  <section class="panel">
    <div class="panel-head">
      <div>
        <h2>Recent Events (<span class="num"><?= number_format($total) ?></span>)</h2>
        <p>Filter by action name (e.g., login, publish, upload, archive, delete).</p>
      </div>
      <form method="get" class="panel-tools">
        <label class="sr-only" for="action_filter">Filter action</label>
        <input id="action_filter" name="action_filter" type="search" value="<?= e($filterAction) ?>" placeholder="Filter action..." style="height:36px;border:1px solid var(--line-strong);border-radius:10px;padding:0 12px;background:var(--surface)">
        <button class="btn btn-red btn-sm" type="submit">Filter</button>
        <?php if ($filterAction !== ''): ?>
          <a class="btn btn-ghost btn-sm" href="<?= url('1-accounts/audit.php') ?>">Clear</a>
        <?php endif; ?>
      </form>
    </div>

    <div class="table-wrap">
      <table class="data">
        <thead>
          <tr>
            <th>Timestamp</th>
            <th>User</th>
            <th>Action</th>
            <th>Entity</th>
            <th>Details</th>
            <th>IP</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$logs): ?>
            <tr class="empty-row"><td colspan="6">No audit entries found.</td></tr>
          <?php else: foreach ($logs as $log): ?>
            <tr>
              <td class="num" style="white-space:nowrap"><?= e(fmt_datetime($log['created_at'])) ?></td>
              <td><b><?= e($log['user_name']) ?></b></td>
              <td><code><?= e($log['action']) ?></code></td>
              <td><?= e(($log['entity'] ?? '—') . ($log['entity_id'] ? ' #' . $log['entity_id'] : '')) ?></td>
              <td class="muted" style="font-size:12.5px;max-width:340px;overflow-wrap:anywhere"><?= e($log['details'] ?? '—') ?></td>
              <td class="num muted"><?= e($log['ip'] ?? '—') ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <?= pagination_bar($page, $totalPages, ['action_filter' => $filterAction]) ?>
  </section>
</div>
<?php
page_footer();
