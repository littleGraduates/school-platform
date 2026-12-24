<?php
/**
 * admin.php — unified user management.
 *
 * Cross-module admin lives here. Per-module admin (students, indicators,
 * task columns, recurrences) stays in the module's own admin page.
 *
 * Actions: create / update / activate / deactivate / delete users,
 *          assign modules + role.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$me = require_admin();

function pin_is_in_use(string $pin, ?int $excludeUserId = null): bool
{
    $stmt = db()->query("SELECT id, pin_hash FROM users");
    foreach ($stmt as $row) {
        if ($excludeUserId !== null && (int)$row['id'] === $excludeUserId) continue;
        if (password_verify($pin, $row['pin_hash'])) return true;
    }
    return false;
}

function modules_from_post(array $post): string
{
    $picked = $post['modules'] ?? [];
    if (!is_array($picked)) $picked = [];
    $valid = array_intersect($picked, array_keys(module_catalog()));
    return implode(',', $valid);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = $_POST['op'] ?? '';

    if ($op === 'create') {
        $name    = trim($_POST['name'] ?? '');
        $pin     = preg_replace('/\D/', '', $_POST['pin'] ?? '');
        $role    = in_array($_POST['role'] ?? '', assignable_roles(), true) ? $_POST['role'] : 'teacher';
        $modules = modules_from_post($_POST);

        if ($name === '' || strlen($pin) < 4 || strlen($pin) > 6) {
            flash_set('error', 'Name and a 4–6 digit PIN are required.');
            redirect('/admin.php');
        }
        if (pin_is_in_use($pin)) {
            flash_set('error', 'That PIN is already in use. Pick another.');
            redirect('/admin.php');
        }

        $stmt = db()->prepare("INSERT INTO users (name, pin_hash, role, modules, active) VALUES (:n, :h, :r, :m, 1)");
        $stmt->execute([
            ':n' => $name,
            ':h' => password_hash($pin, PASSWORD_DEFAULT),
            ':r' => $role,
            ':m' => $modules,
        ]);
        flash_set('ok', "User added. Their PIN is $pin — share it with them privately.");
        redirect('/admin.php');
    }

    if ($op === 'update') {
        $id      = (int)($_POST['id'] ?? 0);
        $name    = trim($_POST['name'] ?? '');
        $role    = in_array($_POST['role'] ?? '', assignable_roles(), true) ? $_POST['role'] : 'teacher';
        $active  = !empty($_POST['active']) ? 1 : 0;
        $modules = modules_from_post($_POST);
        $newPin  = preg_replace('/\D/', '', $_POST['pin'] ?? '');

        if ($id === $me['id'] && $role !== 'admin') {
            flash_set('error', "You can't demote yourself.");
            redirect('/admin.php');
        }
        if ($id === $me['id'] && !$active) {
            flash_set('error', "You can't deactivate yourself.");
            redirect('/admin.php');
        }
        if ($name === '' || $id <= 0) {
            flash_set('error', 'Bad input.');
            redirect('/admin.php');
        }

        if ($newPin !== '') {
            if (strlen($newPin) < 4 || strlen($newPin) > 6) {
                flash_set('error', 'PIN must be 4–6 digits.');
                redirect('/admin.php');
            }
            if (pin_is_in_use($newPin, $id)) {
                flash_set('error', 'That PIN is already in use.');
                redirect('/admin.php');
            }
            $stmt = db()->prepare("UPDATE users SET name=:n, role=:r, active=:a, modules=:m, pin_hash=:h WHERE id=:id");
            $stmt->execute([
                ':n' => $name, ':r' => $role, ':a' => $active, ':m' => $modules,
                ':h' => password_hash($newPin, PASSWORD_DEFAULT), ':id' => $id,
            ]);
        } else {
            $stmt = db()->prepare("UPDATE users SET name=:n, role=:r, active=:a, modules=:m WHERE id=:id");
            $stmt->execute([':n'=>$name, ':r'=>$role, ':a'=>$active, ':m'=>$modules, ':id'=>$id]);
        }
        flash_set('ok', 'User updated.');
        redirect('/admin.php');
    }

    if ($op === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id === $me['id']) {
            flash_set('error', "You can't delete yourself.");
            redirect('/admin.php');
        }
        try {
            $stmt = db()->prepare("DELETE FROM users WHERE id = :id");
            $stmt->execute([':id' => $id]);
            flash_set('ok', 'User deleted.');
        } catch (PDOException $e) {
            flash_set('error', 'Cannot delete: this user has rows that reference them (students, assessments, or tasks). Deactivate instead.');
        }
        redirect('/admin.php');
    }

    if ($op === 'settings_save') {
        $newName  = trim($_POST['app_name'] ?? '');
        $newShort = trim($_POST['app_short_name'] ?? '');
        if ($newName === '') {
            flash_set('error', 'App name cannot be empty.');
            redirect('/admin.php');
        }
        $upsert = db()->prepare("
            INSERT INTO app_settings (setting_key, setting_value) VALUES (:k, :v)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $upsert->execute([':k' => 'app_name',       ':v' => substr($newName,  0, 120)]);
        $upsert->execute([':k' => 'app_short_name', ':v' => substr($newShort, 0, 30)]);
        // Long-form school identity that substitutes for {school_name} inside
        // every WA template + intro line (migration 034). Falls back to
        // app_name() when blank.
        $crmName = trim((string)($_POST['crm_school_name'] ?? ''));
        $upsert->execute([':k' => 'crm_school_name', ':v' => substr($crmName, 0, 160)]);
        // Google Drive backup (materials audits). Key is a service-account
        // JSON; validate its shape so a paste accident fails loudly here,
        // not at upload time. Empty clears the integration.
        $gjson = trim((string)($_POST['gdrive_service_json'] ?? ''));
        if ($gjson !== '') {
            $gd = json_decode($gjson, true);
            if (!is_array($gd) || empty($gd['client_email']) || empty($gd['private_key'])) {
                flash_set('error', 'That does not look like a Google service-account JSON key (needs client_email + private_key). Settings NOT saved.');
                redirect('/admin.php');
            }
        }
        $upsert->execute([':k' => 'gdrive_service_json', ':v' => $gjson]);
        $gfolder = trim((string)($_POST['gdrive_folder_id'] ?? ''));
        // Accept a pasted folder URL too — extract the ID.
        if (preg_match('#folders/([A-Za-z0-9_-]{10,})#', $gfolder, $gm)) $gfolder = $gm[1];
        $upsert->execute([':k' => 'gdrive_folder_id', ':v' => substr($gfolder, 0, 120)]);
        $upsert->execute([':k' => 'gdrive_token_cache', ':v' => '']);   // creds changed → drop cached token
        app_setting_clear_cache();
        // External app endpoints — admin can change these without a code
        // deploy. Empty string clears the integration.
        foreach (external_apps_registry() as $appKey => $appMeta) {
            $url = trim((string)($_POST[$appMeta['settings_key']] ?? ''));
            $upsert->execute([':k' => $appMeta['settings_key'], ':v' => substr($url, 0, 255)]);
        }
        // Postiz Public API key (Social media page). Blank keeps the saved
        // key so the masked field never wipes it; "clear" removes it.
        $pzKey = trim((string)($_POST['postiz_api_key'] ?? ''));
        if ($pzKey !== '') {
            $upsert->execute([':k' => 'postiz_api_key', ':v' => strtolower($pzKey) === 'clear' ? '' : substr($pzKey, 0, 200)]);
        }
        // WACRM single-sign-on secret — must match the CRM's MTT_SSO_SECRET.
        $ssoSecret = trim((string)($_POST['wacrm_sso_secret'] ?? ''));
        $upsert->execute([':k' => 'wacrm_sso_secret', ':v' => substr($ssoSecret, 0, 128)]);
        app_setting_clear_cache();
        flash_set('ok', 'App settings saved. The new name appears everywhere on next page load.');
        redirect('/admin.php');
    }
}

$users = db()->query("
    SELECT id, name, role, modules, active, created_at
    FROM users
    ORDER BY (role='admin') DESC, name
")->fetchAll();

// At-a-glance: active students + fee totals. Dues are clamped per-student
// (mirroring students/fees_report.php) so over-payments don't offset others.
$activeStudents = (int)db()->query(
    "SELECT COUNT(*) FROM students WHERE COALESCE(is_active, 1) = 1"
)->fetchColumn();

$feeTotals = db()->query("
    SELECT
        COALESCE(SUM(billed), 0) AS billed,
        COALESCE(SUM(paid),   0) AS paid
    FROM (
        SELECT s.id,
            COALESCE(SUM(CASE WHEN fi.status NOT IN ('cancelled','waived') THEN fi.amount + COALESCE((SELECT SUM(delta) FROM fee_invoice_adjustments WHERE invoice_id=fi.id),0) ELSE 0 END), 0) AS billed,
            COALESCE((
                SELECT SUM(fp.amount)
                FROM fee_payments fp
                JOIN fee_invoices fi2 ON fi2.id = fp.invoice_id
                WHERE fi2.student_id = s.id
                  AND fi2.status NOT IN ('cancelled','waived')
            ), 0) AS paid
        FROM students s
        LEFT JOIN fee_invoices fi ON fi.student_id = s.id
        WHERE COALESCE(s.is_active, 1) = 1
        GROUP BY s.id
    ) t
")->fetch();
$feeBilled = (float)($feeTotals['billed'] ?? 0);
$feePaid   = (float)($feeTotals['paid']   ?? 0);
require_once __DIR__.'/includes/fee_summary.php';
$activeIds=db()->query('SELECT id FROM students WHERE COALESCE(is_active,1)=1')->fetchAll(PDO::FETCH_COLUMN);
$feeDue=array_sum(array_column(fa_positions(db(),date('Y-m-d'),$activeIds),'due'))/100;
$money     = fn(float $v) => '₹' . number_format($v, 2);

// Tools ticked for a new person, by role. Admins see everything without ticks.
$newUserTools = [];
foreach (tool_roles() as $r) $newUserTools[$r] = role_tools($r) ?? ($r === 'teacher' ? ['montessori'] : []);

$pageTitle = 'Admin — Users';
require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
    <h1>Users &amp; access</h1>
    <p class="muted">Manage who can sign in and which modules they see.
        Module-specific admin lives inside each module
        (<a href="/assessment/admin.php">Assessment admin</a> ·
         <?php if (module_is_on('tasks')): ?><a href="/tasks/admin.php">Tasks admin</a> · <?php endif; ?><a href="/lg_si/access.php">LG SI access</a>).</p>
    <p><a class="btn" href="/role_tools.php">Choose tools for each role</a></p>
</div>

<ul class="admin-tiles" role="list">
    <li>
        <a class="admin-tile" href="/students/index.php">
            <span class="tile-label">Active students</span>
            <span class="tile-value"><?= (int)$activeStudents ?></span>
            <span class="tile-sub">Tap to manage</span>
        </a>
    </li>
    <li>
        <div class="admin-tile">
            <span class="tile-label">Billed</span>
            <span class="tile-value"><?= e($money($feeBilled)) ?></span>
            <span class="tile-sub">All active students</span>
        </div>
    </li>
    <li>
        <div class="admin-tile tile-ok">
            <span class="tile-label">Paid</span>
            <span class="tile-value"><?= e($money($feePaid)) ?></span>
            <span class="tile-sub">Received so far</span>
        </div>
    </li>
    <li>
        <a class="admin-tile <?= $feeDue > 0 ? 'tile-warn' : 'tile-ok' ?>" href="/students/fees_report.php?status=due">
            <span class="tile-label">Dues</span>
            <span class="tile-value"><?= $feeDue > 0 ? e($money($feeDue)) : 'All settled' ?></span>
            <span class="tile-sub">Due now for active students</span>
        </a>
    </li>
    <li>
        <a class="admin-tile tile-nav" href="/crm/index.php">
            <span class="tile-label">Admissions</span>
            <span class="tile-value">Pipeline</span>
            <span class="tile-sub">Inquiries &amp; revenue</span>
        </a>
    </li>
    <li>
        <a class="admin-tile tile-nav" href="/crm/leads.php">
            <span class="tile-label">Leads</span>
            <span class="tile-value">Inbox</span>
            <span class="tile-sub">By campaign &amp; priority</span>
        </a>
    </li>
    <li>
        <a class="admin-tile tile-nav" href="/crm/campaigns.php">
            <span class="tile-label">Campaigns</span>
            <span class="tile-value">Sources</span>
            <span class="tile-sub">Channels &amp; embed URLs</span>
        </a>
    </li>
    <li>
        <a class="admin-tile tile-nav" href="/assessment/admin.php">
            <span class="tile-label">Assessment</span>
            <span class="tile-value">Admin</span>
            <span class="tile-sub">Indicators &amp; rating</span>
        </a>
    </li>
    <?php if (module_is_on('tasks')): ?>
    <li>
        <a class="admin-tile tile-nav" href="/tasks/admin.php">
            <span class="tile-label">Tasks</span>
            <span class="tile-value">Admin</span>
            <span class="tile-sub">Columns &amp; recurrences</span>
        </a>
    </li>
    <?php endif; ?>
    <li>
        <a class="admin-tile tile-nav" href="/notifications.php">
            <span class="tile-label">Notifications</span>
            <span class="tile-value">Inbox</span>
            <span class="tile-sub">Recent activity</span>
        </a>
    </li>
    <li>
        <a class="admin-tile tile-nav" href="/id_cards/branches.php">
            <span class="tile-label">ID cards</span>
            <span class="tile-value">Branches</span>
            <span class="tile-sub">Branch names &amp; phones</span>
        </a>
    </li>
    <li>
        <a class="admin-tile tile-nav" href="#app-settings">
            <span class="tile-label">App settings</span>
            <span class="tile-value">Configure</span>
            <span class="tile-sub">Display name &amp; more</span>
        </a>
    </li>
</ul>

<details id="app-settings" class="card card-form">
    <summary>App settings</summary>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="op" value="settings_save">
        <div class="row">
            <div class="field" style="flex: 2 1 320px;">
                <label>Display name</label>
                <input name="app_name" value="<?= e(app_name()) ?>" maxlength="120" required>
                <span class="muted small">Appears in the top bar, the browser tab title and the login screen.</span>
            </div>
            <div class="field">
                <label>Short name</label>
                <input name="app_short_name" value="<?= e(app_short_name()) ?>" maxlength="30">
                <span class="muted small">Reserved for spaces where the long name doesn't fit. Currently unused on UI.</span>
            </div>
            <div class="field" style="flex: 2 1 100%;">
                <label>WhatsApp school name</label>
                <input name="crm_school_name" value="<?= e((string)app_setting('crm_school_name', '')) ?>" maxlength="160" placeholder="e.g. The Little Graduates Playschool, Kaloor, Kochi">
                <span class="muted small">Long-form identity that substitutes for <code>{school_name}</code> in every CRM WhatsApp template + intro. Blank falls back to the Display name above — but spelling out the location helps cold parents recognise who's writing.</span>
            </div>
        </div>
        <h3 style="margin:.8rem 0 .4rem;">Google Drive backup (materials audits)</h3>
        <div class="form-grid">
            <div class="field" style="flex: 2 1 100%;">
                <label>Service-account key (JSON)</label>
                <textarea name="gdrive_service_json" rows="3" placeholder='Paste the whole .json key file here — {"type":"service_account", …}' style="font-family:monospace; font-size:.78rem;"><?= e((string)app_setting('gdrive_service_json', '')) ?></textarea>
                <span class="muted small">Setup steps are on <a href="/materials/gdrive_push.php">Materials → Google Drive backup</a>. Blank = integration off.</span>
            </div>
            <div class="field" style="flex: 2 1 100%;">
                <label>Drive folder (ID or URL)</label>
                <input name="gdrive_folder_id" value="<?= e((string)app_setting('gdrive_folder_id', '')) ?>" maxlength="200" placeholder="e.g. 1AbC… or the folder's URL">
                <span class="muted small">Must be shared with the service account's <code>client_email</code> as Editor.</span>
            </div>
        </div>
        <h3 id="external-apps" style="margin:.8rem 0 .4rem;">External app URLs</h3>
        <p class="muted small" style="margin-top:0;">Set the address for each app, then grant access in Users &amp; access. Staff with access can find it under All apps.</p>
        <div class="row">
            <?php foreach (external_apps_registry() as $appKey => $appMeta): ?>
                <div class="field" style="flex: 1 1 280px;">
                    <label for="external-<?= e($appKey) ?>"><?= e($appMeta['name']) ?> URL</label>
                    <input type="url" id="external-<?= e($appKey) ?>" name="<?= e($appMeta['settings_key']) ?>"
                           value="<?= e(external_app_url($appKey)) ?>"
                           placeholder="https://…"
                           maxlength="255">
                    <span class="muted small"><?= e($appMeta['subtitle']) ?> — leave blank to hide the embed.</span>
                </div>
            <?php endforeach; ?>
        </div>
        <h3 style="margin:.8rem 0 .4rem;">Social media (Postiz)</h3>
        <p class="muted small" style="margin-top:0;">Put the Postiz address in <strong>Social Media URL</strong> above, save, then press <strong>Set up Social media</strong> on the <a href="/postiz/index.php">Social media</a> page: MTT creates the school's Postiz account and key by itself. Only paste a key here if Postiz already had an account.</p>
        <div class="row">
            <div class="field" style="flex: 2 1 360px;">
                <label>Postiz API key</label>
                <input type="password" name="postiz_api_key" value=""
                       placeholder="<?= app_setting('postiz_api_key', '') !== '' ? 'Saved. Paste a new key to replace it, or type clear' : 'paste the Postiz Public API key' ?>"
                       maxlength="200" autocomplete="off" spellcheck="false">
            </div>
        </div>
        <h3 style="margin:.8rem 0 .4rem;">WACRM single sign-on</h3>
        <p class="muted small" style="margin-top:0;">Paste the shared secret from the CRM server (its <code>MTT_SSO_SECRET</code>). When set, opening WACRM logs the user straight in — no second login. Leave blank to disable SSO.</p>
        <div class="row">
            <div class="field" style="flex: 2 1 360px;">
                <label>WACRM SSO secret</label>
                <input type="text" name="wacrm_sso_secret"
                       value="<?= e((string)app_setting('wacrm_sso_secret', '')) ?>"
                       placeholder="paste the secret from the CRM server"
                       maxlength="128" autocomplete="off" spellcheck="false">
                <span class="muted small">Must exactly match the CRM's <code>MTT_SSO_SECRET</code>. Only users with the WACRM module are synced.</span>
            </div>
        </div>
        <div class="actions">
            <button class="btn btn-primary" type="submit">Save</button>
        </div>
    </form>
</details>

<details class="card card-form" open>
    <summary>Add a user</summary>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="op" value="create">
        <div class="row">
            <div class="field">
                <label>Name</label>
                <input name="name" required maxlength="120" placeholder="e.g. Priya Sharma">
            </div>
            <div class="field">
                <label>PIN (4–6 digits)</label>
                <input name="pin" inputmode="numeric" pattern="[0-9]{4,6}" maxlength="6" required placeholder="e.g. 1234">
            </div>
            <div class="field">
                <label>Role</label>
                <select name="role" id="new-user-role" data-tools="<?= e((string)json_encode($newUserTools)) ?>">
                    <?php foreach (assignable_roles() as $r): ?>
                        <option value="<?= e($r) ?>"><?= e(role_label($r)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Modules</label>
                <?php foreach (modules_available() as $m => [$mName, $mAbout]): ?>
                <label class="checkbox" title="<?= e($mAbout) ?>"><input type="checkbox" name="modules[]" value="<?= e($m) ?>" <?= in_array($m, $newUserTools['teacher'], true) ? 'checked' : '' ?>><span><?= e($mName) ?></span></label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="actions">
            <button class="btn btn-primary">Add user</button>
        </div>
    </form>
    <script>
    // Picking a role ticks that role's usual tools.
    (function () {
        var role = document.getElementById('new-user-role');
        var tools = JSON.parse(role.dataset.tools);
        role.addEventListener('change', function () {
            role.form.querySelectorAll('input[name="modules[]"]').forEach(function (box) {
                box.checked = (tools[role.value] || []).indexOf(box.value) !== -1;
            });
        });
    })();
    </script>
</details>

<h2 class="section-h-spaced">Active &amp; inactive</h2>

<?php foreach ($users as $u): ?>
    <form id="u-edit-<?= (int)$u['id'] ?>" method="post" hidden>
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="op" value="update">
        <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
    </form>
    <form id="u-del-<?= (int)$u['id'] ?>" method="post" hidden
          onsubmit="return confirm('Delete this user? Anything they created or are assigned to will block deletion — deactivate instead if so.')">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="op" value="delete">
        <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
    </form>
<?php endforeach; ?>

<ul class="team-list">
    <?php foreach ($users as $u):
        $fid     = 'u-edit-' . (int)$u['id'];
        $mods    = user_modules_from_row($u);
    ?>
        <li class="team-row" style="--card: <?= e(user_color((int)$u['id'])) ?>;">
            <div class="team-dot"><?= e(user_initials($u['name'])) ?></div>
            <div>
                <div class="team-name"><?= e($u['name']) ?></div>
                <div class="team-meta">
                    <?= e(role_label($u['role'])) ?>
                    · <?= $u['active'] ? 'active' : 'inactive' ?>
                    <?php if ($u['role'] !== 'admin'): ?>
                        · tools: <?= ($shown = array_values(array_filter($mods, 'module_is_on'))) ? e(module_names($shown)) : '<em>none</em>' ?>
                    <?php else: ?>
                        · <em>all modules (admin)</em>
                    <?php endif; ?>
                    · since <?= e(substr((string)$u['created_at'], 0, 10)) ?>
                </div>
            </div>
            <div class="team-edit">
                <input form="<?= $fid ?>" name="name" value="<?= e($u['name']) ?>" maxlength="120" aria-label="Name">
                <select form="<?= $fid ?>" name="role" aria-label="Role">
                    <?php foreach (assignable_roles() as $r): ?>
                        <option value="<?= e($r) ?>" <?= $u['role'] === $r ? 'selected' : '' ?>><?= e(role_label($r)) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php foreach (module_catalog() as $m => [$mName, $mAbout]): ?>
                <?php if (!module_is_on($m)): if (in_array($m, $mods, true)): /* keep the grant for when it is switched on again */ ?>
                <input form="<?= $fid ?>" type="hidden" name="modules[]" value="<?= e($m) ?>">
                <?php endif; continue; endif; ?>
                <label class="checkbox" title="<?= e($mAbout) ?>">
                    <input form="<?= $fid ?>" type="checkbox" name="modules[]" value="<?= e($m) ?>" <?= in_array($m, $mods, true) ? 'checked' : '' ?>>
                    <span><?= e($mName) ?></span>
                </label>
                <?php endforeach; ?>
                <label class="checkbox" title="Active">
                    <input form="<?= $fid ?>" type="checkbox" name="active" value="1" <?= $u['active'] ? 'checked' : '' ?>>
                    <span>Active</span>
                </label>
                <input form="<?= $fid ?>" name="pin" inputmode="numeric" pattern="[0-9]{4,6}" maxlength="6"
                       placeholder="New PIN" aria-label="New PIN">
                <button class="btn" form="<?= $fid ?>">Save</button>
                <button class="link-btn" form="u-del-<?= (int)$u['id'] ?>">Delete</button>
            </div>
        </li>
    <?php endforeach; ?>
</ul>

<?php require __DIR__ . '/includes/footer.php'; ?>
