<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/notify.php';
$cfg = app_config();
$user = current_user();
$v = asset_version();
$unreadCount = $user ? unread_count((int)$user['id']) : 0;
$navGroups = [];
$navPhoneItems = [];
$navPath = parse_url($_SERVER['REQUEST_URI'] ?? '/index.php', PHP_URL_PATH) ?: '/index.php';
if ($navPath === '/') $navPath = '/index.php';
$navAllApps = $navPath === '/index.php' && isset($_GET['all']);
$navIcons = [
    'wrench' => 'M21 7a6 6 0 0 1-8 7L6 21a2.1 2.1 0 0 1-3-3l7-7a6 6 0 0 1 7-8l-4 4 4 4z',
    'id-card' => 'M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2ZM14 10h5m-5 4h3M5 16a3.5 3.5 0 0 1 7 0M10.5 10a2 2 0 1 1-4 0 2 2 0 1 1 4 0',
    'camera' => 'M3 6h4l2-3h6l2 3h4v14H3zM16 13a4 4 0 1 0-8 0 4 4 0 0 0 8 0',
    'grid' => 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
    'arrow' => 'm9 6 6 6-6 6',
    'alert' => 'M12 3 2 20h20zM12 9v5M12 17h.01',
    'clock' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20M12 6v6l4 2',
    'add' => 'M15 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M8.5 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M16 9h6m-3-3v6',
    'more' => 'M5 12h.1M12 12h.1M19 12h.1',
    'chat' => 'M21 11a9 9 0 0 1-12 8.5L3 21l1.6-5.4A9 9 0 1 1 21 11ZM8 9h8M8 13h5',

    'home' => 'M3 10.5 12 3l9 7.5V21h-6v-6H9v6H3z',
    'users' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M22 21v-2a4 4 0 0 0-3-4',
    'check' => 'M9 11l3 3L22 4M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11',
    'calendar' => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14H3V6a2 2 0 0 1 2-2z',
    'write' => 'M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z',
    'book' => 'M12 5v16M12 5C8 2 4 3 2 4v16c4-2 7-1 10 1 3-2 6-3 10-1V4c-2-1-6-2-10 1z',
    'box' => 'M21 8 12 3 3 8v8l9 5 9-5zM3 8l9 5 9-5M12 13v8',
    'list' => 'M9 6h12M9 12h12M9 18h12M4 6h.01M4 12h.01M4 18h.01',
    'person' => 'M20 21a8 8 0 0 0-16 0M12 13a5 5 0 1 0 0-10 5 5 0 0 0 0 10',
    'money' => 'M6 4h12M6 9h12M9 4c4 0 6 2 6 5s-3 5-6 5H8l7 7',
    'bus' => 'M5 17h14V6a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2zM5 11h14M7 20v-3M17 20v-3',
    'inbox' => 'M22 12h-6l-2 3h-4l-2-3H2M5 5h14l3 7v7H2v-7z',
    'search' => 'M21 21l-5-5M18 10a8 8 0 1 0-16 0 8 8 0 0 0 16 0',
    'menu' => 'M4 6h16M4 12h16M4 18h16',
    'close' => 'M6 6l12 12M18 6 6 18',
];
$navIcon = static function (string $name) use ($navIcons): string {
    return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $navIcons[$name] . '"></path></svg>';
};
if ($user) {
    require_once __DIR__ . '/plans.php';
    $navIsAdmin = $user['role'] === 'admin';
    $navIsTeacher = $user['role'] === 'teacher';
    $navHasClass = user_has_module($user, 'students') || user_has_module($user, 'montessori');
    $navCanSearch = $navHasClass || user_has_module($user, 'staff');
    $navHome = ($navIsTeacher || $user['role'] === 'non_teaching') ? '/today.php' : '/index.php';
    $navClass = user_has_module($user, 'students') ? '/students/index.php' : '/assessment/index.php';
    // Build every module link through the original gate, including the duty-based Plans exception.
    $navModuleLinks = [];
    foreach ([
        'tasks' => ['Tasks', '/tasks/index.php', 'list'],
        'montessori' => ['Assessment', '/assessment/index.php', 'book'],
        'students' => ['Students', '/students/index.php', 'users'],
        'crm' => ['Admissions', '/crm/home.php', 'users'],
        'recruitment' => ['Recruitment', '/recruitment/index.php', 'person'],
        'staff' => ['Staff', '/staff/index.php', 'person'],
        'expenses' => ['Expenses', '/expenses/index.php', 'money'],
        'fees' => ['Fees', '/fees/index.php', 'money'],
        'logbook' => ['Logbook', '/logbook/index.php', 'book'],
        'inventory' => ['Inventory', '/inventory/index.php', 'box'],
        'materials' => ['Materials', '/materials/daily.php', 'box'],
        'plans' => ['Weekly plans', '/plans/index.php', 'calendar'],
        'daycare' => ['Daycare', '/daycare/index.php', 'users'],
        'transport' => ['Transport', '/transport/index.php', 'bus'],
        'wacrm' => ['WhatsApp', '/wacrm/index.php', 'chat'],
        'n8n' => ['n8n', '/n8n/index.php', 'list'],
        'postiz' => ['Social media', '/postiz/index.php', 'camera'],
    ] as $navModule => $navLink) {
        if ($navModule === 'plans' ? plan_can_access($user) : user_has_module($user, $navModule)) {
            $navModuleLinks[$navModule] = $navLink;
        }
    }
    $navTakeModules = static function (array $keys) use ($navModuleLinks): array {
        return array_values(array_intersect_key($navModuleLinks, array_flip($keys)));
    };
    if ($navIsAdmin) {
        $navSectionIcons = ['Children' => 'users', 'Admissions' => 'chat', 'People' => 'person',
            'Operations' => 'box', 'Money' => 'money', 'More' => 'more'];
        $navGroups = [
            'Today' => [['Home', '/index.php', 'home'], ['Inbox', '/notifications.php', 'inbox'], ['All apps', '/index.php?all=1', 'grid']],
            'Children' => array_merge($navTakeModules(['students']), [['Attendance', '/students/attendance.php', 'check'], ['Parents', '/parents.php', 'chat']], $navTakeModules(['montessori', 'plans', 'logbook', 'daycare'])),
            'Admissions' => $navTakeModules(['crm', 'wacrm', 'postiz']),
            'People' => array_merge($navTakeModules(['staff']), [['ID cards', '/id_cards/index.php', 'id-card'], ['Leave', '/staff/leave.php', 'calendar'], ['Payroll', '/staff/payroll.php', 'money']], $navTakeModules(['recruitment', 'tasks']), [['My duties', '/duties/index.php', 'check']]),
            'Operations' => array_merge([['Maintenance', '/maintenance/index.php', 'wrench']], $navTakeModules(['transport', 'materials', 'inventory', 'n8n'])),
            'Money' => array_merge([['Money overview', '/money.php', 'money']], $navTakeModules(['fees', 'expenses'])),
            'More' => [['Feedback', '/feedback/index.php', 'inbox'], ['Surveys', '/surveys/index.php', 'list'], ['Grades', '/grades.php', 'book'], ['MCP API', '/mcp_admin.php', 'list'], ['Users & access', '/admin.php', 'person']],
        ];
    } else {
        $navDaily = [['Today', $navHome, 'home']];
        if ($navIsTeacher && $navHasClass) $navDaily[] = ['My class', $navClass, 'users'];
        // The observation route offers a chooser within the existing child scope.
        if ($navIsTeacher && isset($navModuleLinks['montessori'])) {
            $navDaily[] = ['Observations', '/assessment/observe.php', 'write'];
            $navDaily[] = $navModuleLinks['montessori'];
        }
        if ($navIsTeacher) $navDaily = array_merge($navDaily, $navTakeModules(['plans', 'materials']));
        $navDaily[] = ['My duties', '/duties/index.php', 'check'];
        $navDaily[] = ['Maintenance', '/maintenance/index.php', 'wrench'];
        $navDaily[] = ['My leave', '/staff/leave.php', 'calendar'];
        $navDaily[] = ['School calendar', '/parents.php', 'calendar'];
        $navUsedLinks = array_column($navDaily, 1);
        $navMore = array_values(array_filter($navModuleLinks, static function (array $navLink) use ($navUsedLinks): bool { return !in_array($navLink[1], $navUsedLinks, true); }));
        $navMore[] = ['All apps', '/index.php?all=1', 'box'];
        $navGroups = ['My day' => $navDaily, 'More' => $navMore];
    }
    require_once __DIR__.'/lg_si/access.php';
    $navSi=si_rights($user);
    if ($navSi) $navGroups[$navIsAdmin?'Today':'My day'][]=['LG SI','/lg_si/index.php','write'];
    $navPhoneItems = [['Today', $navHome, 'home']];
    if ($navIsTeacher) {
        $navPhoneItems[] = $navHasClass ? ['Class', $navClass, 'users'] : ['Duties', '/duties/index.php', 'check'];
        $navPhoneItems[] = isset($navModuleLinks['montessori']) ? ['Observe', '/assessment/observe.php', 'write'] : ['Leave', '/staff/leave.php', 'calendar'];
    } elseif ($navIsAdmin) {
        $navPhoneItems[] = ['Children', '/students/index.php', 'users'];
        $navPhoneItems[] = ['Inbox', '/notifications.php', 'inbox'];
    } else {
        $navPhoneItems[] = ['Duties', '/duties/index.php', 'check'];
        $navPhoneItems[] = ['Leave', '/staff/leave.php', 'calendar'];
    }
    // Exact destinations win over section parents (Attendance before Students,
    // Leave before Staff). Select one link even when two labels share a URL.
    $navActiveLink = null;
    $navActivePrefixLength = 0;
    foreach ($navGroups as $navLinks) {
        foreach ($navLinks as $navLink) {
            if (isset($navLink[3]) || strpos($navLink[1], '?') !== false) continue;
            if ($navPath === $navLink[1]) {
                $navActiveLink = $navLink;
                break 2;
            }
            // Section homes (…/index.php, or …/home.php for Admissions) also
            // light up for every other page in their folder.
            if (!preg_match('~^(/.+/)(?:index|home)\.php$~', $navLink[1], $navSection)) continue;
            $navPrefix = $navSection[1];
            if ($navPrefix === '/' || strpos($navPath, $navPrefix) !== 0) continue;
            if (strlen($navPrefix) > $navActivePrefixLength) {
                $navActiveLink = $navLink;
                $navActivePrefixLength = strlen($navPrefix);
            }
        }
    }
    $navActive = static function (array $navLink) use ($navActiveLink, $navAllApps): bool {
        if ($navAllApps) return $navLink[1] === '/index.php?all=1';
        return $navActiveLink !== null && $navLink === $navActiveLink;
    };
    $navRenderLink = static function (array $navLink) use ($navActive, $navIcon, $unreadCount): void {
        ?><a class="workspace-nav-link" href="<?= e($navLink[1]) ?>"<?= $navActive($navLink) ? ' aria-current="page"' : '' ?><?= isset($navLink[3]) ? ' title="' . e($navLink[3]) . '"' : '' ?>><?= $navIcon($navLink[2]) ?><span><?= e($navLink[0]) ?></span><?php if ($navLink[1] === '/notifications.php' && $unreadCount): ?><span class="nav-unread"><?= (int)$unreadCount ?></span><?php endif; ?></a><?php
    };
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#F7F6F3">
    <meta name="csrf-token" content="<?= e(function_exists('csrf_token') ? csrf_token() : '') ?>">
    <meta name="school-name" content="<?= e(function_exists('crm_school_full_name') ? crm_school_full_name() : app_name()) ?>">
    <title><?= e($pageTitle ?? app_name()) ?></title>
    <?php if (($bodyClass ?? '') !== 'page-id-cards'): ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="/assets/css/tasks.css?v=<?= e($v) ?>">
    <?php else: ?>
    <link rel="icon" href="/assets/img/logo.png">
    <?php endif; ?>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= e($v) ?>">
    <?php if (($bodyClass ?? '') === 'page-id-cards'): ?>
    <link rel="stylesheet" href="/assets/css/id-cards.css?v=<?= filemtime(__DIR__ . '/../assets/css/id-cards.css') ?>">
    <script src="/assets/js/id-cards.js?v=<?= filemtime(__DIR__ . '/../assets/js/id-cards.js') ?>" defer></script>
    <?php endif; ?>
    <?php if (($bodyClass ?? '') === 'page-maintenance'): ?>
    <link rel="stylesheet" href="/assets/css/maintenance.css?v=<?= filemtime(__DIR__ . '/../assets/css/maintenance.css') ?>">
    <script src="/assets/js/maintenance.js?v=<?= filemtime(__DIR__ . '/../assets/js/maintenance.js') ?>" defer></script>
    <?php endif; ?>
    <?php if (in_array($navPath, ['/postiz/index.php', '/postiz/'], true)): ?>
    <link rel="stylesheet" href="/assets/css/social.css?v=<?= e($v) ?>">
    <script src="/assets/js/social.js?v=<?= e($v) ?>" defer></script>
    <?php endif; ?>
    <?php if (!empty($schoolHome)): ?>
    <link rel="stylesheet" href="/assets/css/school-home.css?v=<?= e($v) ?>">
    <?php endif; ?>
    <?php if (str_starts_with($navPath,'/lg_si/')): ?><link rel="stylesheet" href="/assets/css/lg-si.css?v=<?= filemtime(__DIR__.'/../assets/css/lg-si.css') ?>"><?php endif; ?>
    <?php if ($user): ?><script src="/assets/js/navigation.js?v=<?= e($v) ?>" defer></script><?php endif; ?>
    <?php if (!empty($_SESSION['_app_workspace'])): ?>
    <link rel="stylesheet" href="/assets/css/app-workspace.css?v=<?= e($v) ?>">
    <script src="/assets/js/app-workspace.js?v=<?= e($v) ?>" defer data-user="<?= (int)($user['id'] ?? 0) ?>"></script>
    <?php endif; ?>
</head>
<body class="<?= e(trim(($bodyClass ?? '') . ($user ? ' has-workspace-nav' : ''))) ?>">
<?php if ($user): ?>
<a class="workspace-skip" href="#main-content">Skip to content</a>
<header class="workspace-topbar">
    <a href="<?= e($navHome) ?>" class="brand"><img src="/assets/img/logo.png" alt="" class="brand-logo"><span class="brand-mark"><?= e(app_name()) ?></span></a>
    <div class="workspace-top-actions">
        <?php if ($navCanSearch): ?><button class="workspace-icon-button" type="button" data-search-open aria-label="Search school" hidden><?= $navIcon('search') ?></button><?php endif; ?>
        <button class="workspace-icon-button" type="button" data-nav-open aria-controls="workspace-navigation" aria-expanded="false" aria-label="Open navigation" hidden><?= $navIcon('menu') ?></button>
    </div>
</header>
<button class="workspace-backdrop" type="button" data-nav-close aria-label="Close navigation" hidden></button>
<aside class="workspace-sidebar" id="workspace-navigation" aria-label="School navigation">
    <div class="workspace-sidebar-brand"><a href="<?= e($navHome) ?>" class="brand"><img src="/assets/img/logo.png" alt="" class="brand-logo"><span class="brand-mark"><?= e(app_name()) ?></span></a><button class="workspace-icon-button workspace-drawer-close" type="button" data-nav-close aria-label="Close navigation" hidden><?= $navIcon('close') ?></button></div>
    <?php if ($navCanSearch): ?><button type="button" class="workspace-search-trigger" data-search-open hidden><?= $navIcon('search') ?><span>Search school</span><kbd>Ctrl K</kbd></button><?php endif; ?>
    <nav class="workspace-navigation<?= $navIsAdmin ? ' workspace-admin' : '' ?>" aria-label="<?= $navIsAdmin ? 'Admin' : ($navIsTeacher ? 'Teacher' : 'Staff') ?>">
        <?php foreach ($navGroups as $navGroup => $navLinks): if (!$navLinks) continue; ?>
            <?php if ($navIsAdmin && $navGroup !== 'Today'): ?>
                <details class="workspace-section"<?= array_filter($navLinks, $navActive) ? ' open' : '' ?>>
                    <summary><?= $navIcon($navSectionIcons[$navGroup]) ?><span><?= e($navGroup) ?></span><?= $navIcon('arrow') ?></summary>
                    <div class="workspace-nav-group"><?php foreach ($navLinks as $navLink) $navRenderLink($navLink); ?></div>
                </details>
            <?php elseif ($navGroup === 'More'): ?>
                <details class="workspace-more"<?= array_filter($navLinks, $navActive) ? ' open' : '' ?>><summary>More</summary><div class="workspace-nav-group"><?php foreach ($navLinks as $navLink) $navRenderLink($navLink); ?></div></details>
            <?php else: ?>
                <div class="workspace-nav-group"><h2><?= e($navGroup) ?></h2><?php foreach ($navLinks as $navLink) $navRenderLink($navLink); ?></div>
            <?php endif; ?>
        <?php endforeach; ?>
    </nav>
    <div class="workspace-account">
        <div class="workspace-person"><span class="workspace-avatar"><?= e(user_initials($user['name'])) ?></span><div><strong><?= e(first_name($user['name'])) ?></strong><span><?= e(role_label($user['role'])) ?></span></div></div>
        <a href="/notifications.php">Notifications<?= $unreadCount ? ' (' . (int)$unreadCount . ')' : '' ?></a>
        <a href="/notification_preferences.php">Notification preferences</a>
        <a href="/logout.php">Log out</a>
    </div>
</aside>
<nav class="workspace-tabs" aria-label="Quick navigation">
    <?php foreach ($navPhoneItems as $navLink):
        $navPhoneCurrent = !$navAllApps && $navPath === $navLink[1];
        if (in_array($navLink[0], ['Class', 'Children'], true)) $navPhoneCurrent = strpos($navPath, '/students/') === 0;
        if ($navLink[0] === 'Duties') $navPhoneCurrent = strpos($navPath, '/duties/') === 0;
        if ($navLink[0] === 'Observe') $navPhoneCurrent = strpos($navPath, '/assessment/') === 0;
        if ($navLink[0] === 'Class' && $navClass === '/assessment/index.php') $navPhoneCurrent = false;
    ?><a href="<?= e($navLink[1]) ?>"<?= $navPhoneCurrent ? ' aria-current="page"' : '' ?><?= isset($navLink[3]) ? ' title="' . e($navLink[3]) . '"' : '' ?>><span><?= $navIcon($navLink[2]) ?></span><?= e($navLink[0]) ?></a><?php endforeach; ?>
    <button type="button" data-nav-open="account" aria-controls="workspace-navigation" aria-expanded="false" hidden><span><?= $navIcon('person') ?></span>Me</button>
</nav>
<dialog class="workspace-search-dialog" id="workspace-search" aria-labelledby="workspace-search-title">
    <div class="workspace-search-head"><label id="workspace-search-title" for="workspace-search-input">Search school</label><button type="button" class="workspace-icon-button" data-search-close aria-label="Close search"><?= $navIcon('close') ?></button></div>
    <div class="workspace-search-field"><?= $navIcon('search') ?><input id="workspace-search-input" type="search" placeholder="Find an app, child, family or staff member…" autocomplete="off" spellcheck="false" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="workspace-search-results" aria-describedby="workspace-search-status"></div>
    <p id="workspace-search-status" class="workspace-search-status" role="status">Type at least 2 characters to search.</p>
    <div id="workspace-search-results" role="listbox" aria-label="Search results"></div>
    <div class="workspace-search-help"><span>↑ ↓ to move</span><span>Enter to open</span><span>Esc to close</span></div>
</dialog>
<?php else: ?>
<header class="topbar"><a href="/index.php" class="brand"><img src="/assets/img/logo.png" alt="" class="brand-logo"><span class="brand-mark"><?= e(app_name()) ?></span></a></header>
<?php endif; ?>
<main id="main-content" tabindex="-1" class="container<?= !empty($wideLayout) ? ' wide' : '' ?>">
<?php foreach (flash_get() as $navFlash): ?>
    <div class="flash flash-<?= e($navFlash['type']) ?>"><?= e($navFlash['msg']) ?></div>
<?php endforeach; ?>
