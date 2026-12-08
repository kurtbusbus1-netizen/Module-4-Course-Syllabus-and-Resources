<?php
// What this file does: Renders the shared Aurora layout (official SIS logo, sidebar, glass topbar, hero, footer, badges, modals, error pages).
// Who can use it: Internal helper loaded automatically by shared/bootstrap.php.
// What it uses: shared/css/styles.css, shared/js/app.js, shared/auth.php, and shared/notifications.php.

/**
 * Official SIS Logo SVG — kept exact and unmodified.
 * White rounded background stays crisp on light mode, dark mode, and crimson bands.
 */
function sis_logo(int $size = 42): string
{
    return <<<SVG
<svg class="logo" width="{$size}" height="{$size}" viewBox="0 0 48 48" aria-hidden="true">
  <rect x="2" y="2" width="44" height="44" rx="10" fill="#ffffff" stroke="#750113" stroke-width="3"/>
  <path d="M24 8.5 39 14.6 24 20.7 9 14.6Z" fill="#750113"/>
  <path d="M15.2 17.4v4.4c0 2 3.9 3.6 8.8 3.6s8.8-1.6 8.8-3.6v-4.4L24 21Z" fill="#750113"/>
  <path d="M36 15.6v5.6" stroke="#ffc72c" stroke-width="1.6" stroke-linecap="round"/>
  <circle cx="36" cy="22.4" r="1.5" fill="#ffc72c"/>
  <rect x="38.8" y="18.2" width="2.2" height="2.2" fill="#ffc72c"/>
  <rect x="41.2" y="20.4" width="2.2" height="2.2" fill="#ffc72c"/>
  <rect x="38.8" y="22.6" width="2.2" height="2.2" fill="#ffc72c"/>
  <path d="M9.5 27.5c4.4-1.6 9.4-1.2 14.5 1.7 5.1-2.9 10.1-3.3 14.5-1.7M9.5 31.2c4.4-1.6 9.4-1.2 14.5 1.7 5.1-2.9 10.1-3.3 14.5-1.7M24 29.2v8.4" fill="none" stroke="#750113" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
  <path d="M19.5 34.6v3.6M24 37.6v1.6M28.5 34.6v3.6" stroke="#750113" stroke-width="1.6" stroke-linecap="round"/>
  <circle cx="19.5" cy="39.6" r="1.5" fill="none" stroke="#750113" stroke-width="1.3"/>
  <circle cx="24" cy="40.6" r="1.5" fill="none" stroke="#750113" stroke-width="1.3"/>
  <circle cx="28.5" cy="39.6" r="1.5" fill="none" stroke="#750113" stroke-width="1.3"/>
</svg>
SVG;
}

/** Minimal clean stroke icons for buttons, nav items, and resource badges. */
function icon(string $name, string $cls = ''): string
{
    static $paths = [
        'search'    => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'calendar'  => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
        'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'arrow'     => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'left'      => '<path d="m15 6-6 6 6 6"/>',
        'right'     => '<path d="m9 6 6 6-6 6"/>',
        'up'        => '<path d="m6 15 6-6 6 6"/>',
        'down'      => '<path d="m6 9 6 6 6-6"/>',
        'grip'      => '<circle cx="9" cy="6" r="1.2" fill="currentColor"/><circle cx="15" cy="6" r="1.2" fill="currentColor"/><circle cx="9" cy="12" r="1.2" fill="currentColor"/><circle cx="15" cy="12" r="1.2" fill="currentColor"/><circle cx="9" cy="18" r="1.2" fill="currentColor"/><circle cx="15" cy="18" r="1.2" fill="currentColor"/>',
        'filter'    => '<path d="M4 6h16M7 12h10M10 18h4"/>',
        'user'      => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'users'     => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0M16 4a4 4 0 0 1 0 8M22 21a7 7 0 0 0-4-6.3"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
        'x'         => '<path d="M6 6l12 12M18 6 6 18"/>',
        'check'     => '<path d="m5 12 5 5 9-10"/>',
        'trash'     => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
        'download'  => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
        'upload'    => '<path d="M12 16V5M7 10l5-5 5 5M5 20h14"/>',
        'archive'   => '<rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v11a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8M10 13h4"/>',
        'restore'   => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>',
        'login'     => '<path d="M10 17l5-5-5-5M15 12H3M14 3h6v18h-6"/>',
        'logout'    => '<path d="M14 17l5-5-5-5M19 12H8M10 3H4v18h6"/>',
        'edit'      => '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13 7 4 4"/>',
        'book'      => '<path d="M4 5c3-1.5 5.5-1.3 8 .5 2.5-1.8 5-2 8-.5v14c-3-1.5-5.5-1.3-8 .5-2.5-1.8-5-2-8-.5Z"/><path d="M12 5.5V20"/>',
        'file'      => '<path d="M6 3h8l5 5v13a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z"/><path d="M14 3v5h5"/>',
        'link'      => '<path d="M10 14a5 5 0 0 0 7.1 0l2.1-2.1a5 5 0 0 0-7.1-7.1L10.8 6"/><path d="M14 10a5 5 0 0 0-7.1 0l-2.1 2.1a5 5 0 0 0 7.1 7.1L13.2 18"/>',
        'external'  => '<path d="M14 4h6v6M10 14 20 4M19 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5"/>',
        'eye'       => '<path d="M2 12s3.8-6.5 10-6.5S22 12 22 12s-3.8 6.5-10 6.5S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'folder'    => '<path d="M3 6a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
        'cap'       => '<path d="M2 9l10-5 10 5-10 5z"/><path d="M6 11v5c3 2 9 2 12 0v-5M22 9v6"/>',
        'print'     => '<path d="M7 9V3h10v6M7 17H4v-7h16v7h-3"/><rect x="7" y="14" width="10" height="7"/>',
        'shield'    => '<path d="M12 3 20 6v6c0 5-3.5 8.5-8 9.5C7.5 20.5 4 17 4 12V6Z"/>',
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1.6"/><rect x="14" y="3" width="7" height="5" rx="1.6"/><rect x="14" y="12" width="7" height="9" rx="1.6"/><rect x="3" y="16" width="7" height="5" rx="1.6"/>',
        'layers'    => '<path d="m12 3 9 5-9 5-9-5z"/><path d="m3 13 9 5 9-5"/>',
        'menu'      => '<path d="M4 7h16M4 12h16M4 17h10"/>',
        'sun'       => '<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M4.6 4.6 6 6M18 18l1.4 1.4M2.5 12h2M19.5 12h2M4.6 19.4 6 18M18 6l1.4-1.4"/>',
        'moon'      => '<path d="M20.5 13.2A8.5 8.5 0 1 1 10.8 3.5a6.6 6.6 0 0 0 9.7 9.7z"/>',
        'history'   => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/>',
        'bell'      => '<path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
        'copy'      => '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        'check-circle' => '<circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/>',
    ];
    return '<svg class="icon ' . e($cls) . '" viewBox="0 0 24 24" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

/** Animated Aurora SVG wave backdrop. */
function wave_bg(string $cls = ''): string
{
    return '<div class="waves ' . e($cls) . '" aria-hidden="true">'
        . '<svg viewBox="0 0 1600 900" preserveAspectRatio="xMidYMid slice">'
        . '<path class="w1" d="M690 900C640 640 760 330 1010 240C1200 175 1400 200 1470 150C1482 92 1470 40 1460 0H1600V900Z"/>'
        . '<path class="w2" d="M1050 900C1020 720 1150 560 1320 430C1460 322 1540 160 1600 60V900Z"/>'
        . '<path class="w3" d="M1462 0C1482 120 1470 172 1458 188C1520 172 1570 152 1600 140V0Z"/>'
        . '<path class="w4" d="M0 760C90 720 170 740 230 800C270 840 300 870 310 900H0Z"/>'
        . '</svg></div>';
}

function user_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $first = $parts[0] ?? '';
    $last  = count($parts) > 1 ? end($parts) : '';
    return strtoupper(mb_substr($first, 0, 1) . mb_substr((string)$last, 0, 1));
}

/** Role-aware side rail navigation groups. */
function rail_items(array $user): array
{
    if ($user['role'] === 'admin') {
        return [
            'Overview' => [
                ['5-dashboard/admin.php', 'Admin Dashboard', 'dashboard'],
            ],
            'Course Setup' => [
                ['2-terms-subjects/terms.php', 'Academic Terms', 'calendar'],
                ['2-terms-subjects/subjects.php', 'Subjects', 'book'],
                ['2-terms-subjects/courses.php', 'Class Offerings', 'layers'],
            ],
            'Resources' => [
                ['4-resources/index.php', 'Learning Materials', 'folder'],
                ['4-resources/upload.php', 'Upload Material', 'upload'],
            ],
            'Accounts & Security' => [
                ['1-accounts/notifications.php', 'Notifications', 'bell'],
                ['1-accounts/users.php', 'User Accounts', 'users'],
                ['1-accounts/audit.php', 'Audit Log', 'shield'],
                ['1-accounts/account.php', 'My Account', 'user'],
            ],
        ];
    }

    if ($user['role'] === 'dean') {
        return [
            "Dean's Office" => [
                ['5-dashboard/dean.php', 'Dean Dashboard', 'dashboard'],
                ['3-syllabus/approvals.php', 'Syllabus Approvals', 'check-circle'],
            ],
            'Course Materials' => [
                ['4-resources/index.php', 'Learning Materials', 'folder'],
            ],
            'Account' => [
                ['1-accounts/notifications.php', 'Notifications', 'bell'],
                ['1-accounts/account.php', 'My Account', 'user'],
            ],
        ];
    }

    if ($user['role'] === 'chair') {
        return [
            'Department Chair' => [
                ['5-dashboard/chair.php', 'Chair Dashboard', 'dashboard'],
                ['3-syllabus/approvals.php', 'Syllabus Approvals', 'check-circle'],
            ],
            'Course Materials' => [
                ['4-resources/index.php', 'Learning Materials', 'folder'],
            ],
            'Account' => [
                ['1-accounts/notifications.php', 'Notifications', 'bell'],
                ['1-accounts/account.php', 'My Account', 'user'],
            ],
        ];
    }

    if ($user['role'] === 'faculty') {
        return [
            'Teaching' => [
                ['5-dashboard/faculty.php', 'My Courses & Syllabi', 'dashboard'],
            ],
            'Resources' => [
                ['4-resources/index.php', 'Learning Materials', 'folder'],
                ['4-resources/upload.php', 'Upload Material', 'upload'],
            ],
            'Account' => [
                ['1-accounts/notifications.php', 'Notifications', 'bell'],
                ['1-accounts/account.php', 'My Account', 'user'],
            ],
        ];
    }

    // Student
    return [
        'Learning' => [
            ['5-dashboard/student.php', 'My Courses', 'dashboard'],
            ['4-resources/index.php', 'Learning Materials', 'folder'],
            ['1-accounts/notifications.php', 'Notifications', 'bell'],
        ],
        'Account' => [
            ['1-accounts/account.php', 'My Account', 'user'],
        ],
    ];
}

/** Renders the page <head>, side rail + glass topbar (in-app) or public header. */
function page_header(string $title, string $area = 'app'): void
{
    $user  = current_user();
    $inApp = ($user !== null && $area !== 'public');
    $GLOBALS['__mod4_in_app'] = $inApp;

    $relPath = current_rel_path();
    // Map detail subpages to their parent rail item so active pill highlights nicely
    $parentMap = [
        '3-syllabus/editor.php'   => '5-dashboard/faculty.php',
        '3-syllabus/versions.php' => $user && in_array($user['role'], ['chair', 'dean'], true) ? '3-syllabus/approvals.php' : ($user && $user['role'] === 'admin' ? '2-terms-subjects/courses.php' : '5-dashboard/faculty.php'),
        '3-syllabus/view.php'     => $user ? home_for($user) : 'index.php',
        '4-resources/edit.php'    => '4-resources/index.php',
    ];
    $activePath   = $parentMap[$relPath] ?? $relPath;
    $unreadCount  = $inApp ? unread_notification_count((int)$user['id']) : 0;
    $pendingChair = 0;
    if ($inApp && $user['role'] === 'dean') {
        $pendingChair = (int)q_val("SELECT COUNT(*) FROM syllabi WHERE status = 'pending_dean'");
    } elseif ($inApp && $user['role'] === 'chair' && (int)($user['program_id'] ?? 0) > 0) {
        $pendingChair = (int)q_val(
            "SELECT COUNT(*)
             FROM syllabi sy
             JOIN courses c ON c.id = sy.course_id
             WHERE sy.status = 'pending_chair' AND c.program_id = ?",
            [(int)$user['program_id']]
        );
    }
    ?>
<!doctype html>
<html lang="en" data-design="3" data-theme="light">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?> | <?= e(app_name()) ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= url('shared/favicon.svg') ?>">
  <script>
    (function () {
      var saved = localStorage.getItem("sis-mod4-theme");
      if (saved === "dark" || saved === "light") {
        document.documentElement.dataset.theme = saved;
      }
      document.documentElement.dataset.design = "3";
    })();
  </script>
  <link rel="preload" href="<?= url('shared/fonts/manrope-latin.woff2') ?>" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="<?= url('shared/css/styles.css') ?>?v=3">
</head>
<body class="area-<?= e($area) ?><?= $inApp ? ' in-app' : '' ?>">
<a class="skip" href="#main">Skip to content</a>

<?php if ($inApp): ?>
<?= wave_bg('app-waves') ?>
<div class="app" id="app">
  <aside class="rail" id="rail" aria-label="Main navigation">
    <a class="rail-brand" href="<?= url(home_for($user)) ?>" aria-label="SIS Module 4 Home">
      <?= sis_logo(42) ?>
      <span>
        <b>SIS · Mod 4</b>
        <small>Syllabus &amp; Resources</small>
      </span>
    </a>

    <nav class="rail-nav">
      <?php foreach (rail_items($user) as $group => $items): ?>
        <div class="nav-group"><?= e($group) ?></div>
        <?php foreach ($items as [$href, $label, $ico]):
            $isCurrent = ($href === $activePath);
        ?>
          <a class="nav-item" href="<?= url($href) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>>
            <?= icon($ico) ?><span style="flex:1"><?= e($label) ?></span>
            <?php if ($href === '1-accounts/notifications.php' && $unreadCount > 0): ?>
              <span class="nav-pill-count"><?= $unreadCount > 99 ? '99+' : $unreadCount ?></span>
            <?php elseif ($href === '3-syllabus/approvals.php' && $pendingChair > 0): ?>
              <span class="nav-pill-count"><?= $pendingChair ?></span>
            <?php endif; ?>
          </a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>

    <div class="rail-foot">
      <?php require_once __DIR__ . '/sso.php'; ?>
      <a class="nav-item" href="<?= e(sis_back_url()) ?>">
        <?= icon('left') ?><span>Back to SIS</span>
      </a>
      <button class="nav-item" type="button" data-theme-toggle>
        <?= icon('moon') ?><span data-theme-label>Dark mode</span>
      </button>
      <form method="post" action="<?= url('1-accounts/logout.php') ?>" class="inline">
        <?= csrf_field() ?>
        <button class="nav-item" type="submit"><?= icon('logout') ?><span>Log out</span></button>
      </form>
    </div>
  </aside>

  <div class="scrim" data-rail-close hidden></div>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn only-mobile" type="button" data-rail-open aria-label="Open menu" aria-controls="rail">
        <?= icon('menu') ?>
      </button>

      <form class="search" role="search" action="<?= url('4-resources/index.php') ?>" method="get">
        <?= icon('search') ?>
        <label class="sr-only" for="topbar-q">Search learning resources</label>
        <input id="topbar-q" name="q" type="search" placeholder="Search title, description, course code, subject, program, or section" value="<?= e($_GET['q'] ?? '') ?>" autocomplete="off">
      </form>

      <div class="top-actions">
        <a class="icon-btn notif-btn<?= $relPath === '1-accounts/notifications.php' ? ' active' : '' ?>" href="<?= url('1-accounts/notifications.php') ?>" aria-label="Notifications<?= $unreadCount > 0 ? ' (' . $unreadCount . ' unread)' : '' ?>" title="Notifications">
          <?= icon('bell') ?>
          <?php if ($unreadCount > 0): ?>
            <span class="notif-badge"><?= $unreadCount > 9 ? '9+' : $unreadCount ?></span>
          <?php endif; ?>
        </a>
        <button class="icon-btn" type="button" data-theme-toggle aria-label="Switch theme" title="Toggle light / dark mode">
          <?= icon('moon') ?>
        </button>
        <a class="profile-chip<?= $relPath === '1-accounts/account.php' ? ' active' : '' ?>" href="<?= url('1-accounts/account.php') ?>" title="My account (<?= e($user['email']) ?>)">
          <span class="avatar sm"><?= e(user_initials($user['name'])) ?></span>
          <span class="who">
            <b><?= e($user['name']) ?></b>
            <small><?= e(ROLE_LABELS[$user['role']] ?? $user['role']) ?></small>
          </span>
        </a>
      </div>
    </header>
<?php else: ?>
  <header class="site-header">
    <div class="wrap">
      <a class="brand" href="<?= url($user ? home_for($user) : 'index.php') ?>">
        <?= sis_logo(40) ?>
        <span class="brand-text">
          <strong>Student Information System</strong>
          <small><b>Module 4</b> · Course Syllabus &amp; Resource Management</small>
        </span>
      </a>
      <nav class="header-actions" aria-label="Main">
        <?php require_once __DIR__ . '/sso.php'; ?>
        <a class="btn btn-ghost-light" href="<?= e(sis_back_url()) ?>"><?= icon('left') ?> Back to SIS</a>
        <?php if ($user): ?>
          <a class="btn btn-gold" href="<?= url(home_for($user)) ?>">Open Dashboard <?= icon('arrow') ?></a>
          <form method="post" action="<?= url('1-accounts/logout.php') ?>" class="inline">
            <?= csrf_field() ?>
            <button class="btn btn-ghost-light" type="submit"><?= icon('logout') ?> Log out</button>
          </form>
        <?php else: ?>
          <a class="btn btn-gold" href="<?= url('1-accounts/login.php') ?>"><?= icon('login') ?> Log in</a>
        <?php endif; ?>
        <button class="icon-btn on-dark" type="button" data-theme-toggle aria-label="Switch theme" title="Toggle light / dark mode">
          <?= icon('moon') ?>
        </button>
      </nav>
    </div>
  </header>
<?php endif;

    $flashes = take_flashes();
    if ($flashes):
        $lastToast = end($flashes)[1] ?? '';
        echo '<div class="wrap flash-wrap" data-flash-toast="' . e($lastToast) . '">';
        foreach ($flashes as [$type, $msg]) {
            $cls = $type === 'error' ? 'bad' : ($type === 'info' ? 'info' : 'ok');
            echo '<div class="notice ' . $cls . '" role="status">' . e($msg) . '</div>';
        }
        echo '</div>';
    endif;

    echo '<main id="main" tabindex="-1">';
}

/** Wine/crimson Aurora hero banner inside app pages. */
function page_hero(string $goldWord, string $restTitle, string $subtitle = '', string $actionsHtml = '', string $extraHtml = ''): void
{
    echo '<div class="wrap"><section class="dash-hero">'
        . '<div>'
        . '<h1><span class="gold">' . e($goldWord) . '</span> ' . e($restTitle) . '</h1>'
        . ($subtitle !== '' ? '<p>' . e($subtitle) . '</p>' : '')
        . $extraHtml
        . '</div>'
        . ($actionsHtml !== '' ? '<div class="hero-actions">' . $actionsHtml . '</div>' : '')
        . '</section></div>';
}

/** Closes <main>, renders footer with official small SIS logo, confirmation modal, toast, and JS. */
function page_footer(): void
{
    $inApp = !empty($GLOBALS['__mod4_in_app']);
    if ($inApp):
        ?>
    </main>
    <footer class="app-footer">
      <span class="footer-mini">
        <?= sis_logo(24) ?>
        <span>&copy; <?= date('Y') ?> <?= e(school_name()) ?> · SIS Module 4</span>
      </span>
      <span>Course Syllabus &amp; Resource Management</span>
    </footer>
  </div>
</div>
<?php else: ?>
  </main>
  <footer class="site-footer">
    <div class="wrap">
      <div class="footer-bottom" style="margin-top:0;border-top:0;padding-top:0">
        <span class="footer-mini">
          <?= sis_logo(28) ?>
          <span><strong>Student Information System</strong> · Module 4: Course Syllabus &amp; Resource Management</span>
        </span>
        <span>&copy; <?= date('Y') ?> <?= e(school_name()) ?></span>
      </div>
    </div>
  </footer>
<?php endif; ?>

<!-- Reusable Confirmation Modal -->
<div class="modal" id="confirm-modal" role="dialog" aria-modal="true" aria-labelledby="confirm-modal-title">
  <div class="modal-box modal-sm">
    <div class="modal-head">
      <h2 id="confirm-modal-title">Confirm Action</h2>
      <button class="icon-btn" type="button" data-close aria-label="Close"><?= icon('x') ?></button>
    </div>
    <div class="modal-body">
      <p id="confirm-modal-msg" style="margin:12px 0 0;line-height:1.6">Are you sure you want to continue?</p>
    </div>
    <div class="modal-foot">
      <button class="btn btn-ghost" type="button" data-close>Cancel</button>
      <button class="btn btn-red" type="button" id="confirm-modal-ok">Confirm</button>
    </div>
  </div>
</div>

<div class="toast" role="status" aria-live="polite"></div>
<script src="<?= url('shared/js/app.js') ?>?v=2"></script>
</body>
</html>
<?php
}

function render_error(int $code, string $heading, string $detail = ''): never
{
    http_response_code($code);
    $user = current_user();
    page_header($heading, $user ? 'app' : 'public');
    echo '<div class="wrap" style="padding:56px 24px;text-align:center">';
    echo '<div class="panel" style="max-width:560px;margin:0 auto;padding:36px 28px">';
    echo '<span class="chip red" style="margin-bottom:12px">HTTP ' . $code . '</span>';
    echo '<h1 class="section-title" style="margin-bottom:10px">' . e($heading) . '</h1>';
    if ($detail !== '') {
        echo '<p class="muted" style="margin:0 0 22px">' . e($detail) . '</p>';
    }
    echo '<a class="btn btn-red" href="' . url($user ? home_for($user) : 'index.php') . '">Return to Dashboard</a>';
    echo '</div></div>';
    page_footer();
    exit;
}

/** Friendly page shown when an old link or notification points to an archived, deleted, or unpublished material. */
function render_unavailable_material(string $detail = 'This material may have been archived, removed, or its course syllabus is currently unpublished.', int $code = 404): never
{
    http_response_code($code);
    $user = current_user();
    page_header('Material No Longer Available', $user ? 'app' : 'public');
    echo '<div class="wrap" style="padding:56px 24px;text-align:center">';
    echo '<div class="panel" style="max-width:560px;margin:0 auto;padding:38px 28px">';
    echo '<span class="chip amber" style="margin-bottom:12px">Unavailable</span>';
    echo '<h1 class="section-title" style="margin-bottom:10px">This material is no longer available</h1>';
    echo '<p class="muted" style="margin:0 0 24px">' . e($detail) . '</p>';
    echo '<div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">';
    echo '<a class="btn btn-red" href="' . url('4-resources/index.php') . '">Back to Course Materials</a>';
    if ($user) {
        echo '<a class="btn btn-ghost" href="' . url(home_for($user)) . '">Go to Dashboard</a>';
    }
    echo '</div></div></div>';
    page_footer();
    exit;
}

/** Palette-compliant status chip helper. */
function status_chip(string $status): string
{
    $map = [
        'published'        => ['green', 'Published'],
        'pending_chair'    => ['blue',  'Pending Chair Review'],
        'pending_dean'     => ['amber', 'Pending Dean Approval'],
        'pending_approval' => ['blue',  'Pending Chair Review'],
        'returned'         => ['red',   'Needs Revision'],
        'draft'            => ['gray',  'Draft'],
        'active'           => ['green', 'Active'],
        'archived'         => ['gray',  'Archived'],
        'current'          => ['blue',  'Current Term'],
        'admin'            => ['red',   'Admin'],
        'dean'             => ['red',   'Dean'],
        'chair'            => ['amber', 'Dept. Chair'],
        'faculty'          => ['blue',  'Faculty'],
        'student'          => ['green', 'Student'],
    ];
    [$cls, $label] = $map[strtolower($status)] ?? ['gray', ucfirst($status)];
    return '<span class="chip ' . $cls . '">' . e($label) . '</span>';
}

/** Visual file type badge (PDF, DOCX, PPTX, XLSX, TXT, LINK). */
function file_type_badge(string $type, ?string $fileName = null): string
{
    if ($type === 'link') {
        return '<span class="file-badge fb-link">' . icon('link') . '<span>LINK</span></span>';
    }
    $ext = strtoupper(file_ext($fileName));
    $cls = match ($ext) {
        'PDF'  => 'fb-pdf',
        'DOCX' => 'fb-docx',
        'PPTX' => 'fb-pptx',
        'XLSX' => 'fb-xlsx',
        'TXT'  => 'fb-txt',
        default => 'fb-other',
    };
    return '<span class="file-badge ' . $cls . '">' . icon('file') . '<span>' . e($ext ?: 'FILE') . '</span></span>';
}

function select_options(array $options, $selected = ''): string
{
    $html = '';
    foreach ($options as $val => $label) {
        $isSel = ((string)$val === (string)$selected) ? ' selected' : '';
        $html .= '<option value="' . e($val) . '"' . $isSel . '>' . e($label) . '</option>';
    }
    return $html;
}

/** Renders pagination bar preserving existing query params. */
function pagination_bar(int $page, int $totalPages, array $queryParams): string
{
    if ($totalPages <= 1) {
        return '';
    }
    $buildUrl = function (int $targetPage) use ($queryParams): string {
        $params = array_merge($queryParams, ['page' => $targetPage]);
        return '?' . http_build_query($params);
    };

    $html = '<nav class="pagination" aria-label="Pagination">';
    if ($page > 1) {
        $html .= '<a class="btn btn-ghost btn-sm" href="' . e($buildUrl($page - 1)) . '">' . icon('left') . ' Previous</a>';
    } else {
        $html .= '<span class="btn btn-ghost btn-sm" aria-disabled="true" style="opacity:.45;pointer-events:none">' . icon('left') . ' Previous</span>';
    }

    $html .= '<span class="page-info">Page <b class="num">' . $page . '</b> of <b class="num">' . $totalPages . '</b></span>';

    if ($page < $totalPages) {
        $html .= '<a class="btn btn-ghost btn-sm" href="' . e($buildUrl($page + 1)) . '">Next ' . icon('right') . '</a>';
    } else {
        $html .= '<span class="btn btn-ghost btn-sm" aria-disabled="true" style="opacity:.45;pointer-events:none">Next ' . icon('right') . '</span>';
    }
    $html .= '</nav>';
    return $html;
}
