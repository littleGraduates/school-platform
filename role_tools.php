<?php
/**
 * role_tools.php — the usual tools of each role.
 *
 * Saving a role's list sets what new people start with. People who already have
 * an account change only when the admin ticks them in the "differs" list.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_admin();

$roles = tool_roles();
$people = db()->query("SELECT id, name, role, modules FROM users WHERE active = 1 AND role <> 'admin' ORDER BY name")->fetchAll();
$byRole = array_fill_keys($roles, []);
foreach ($people as $p) {
    $byRole[$p['role']][(int)$p['id']] = ['name' => $p['name'], 'modules' => user_modules_from_row($p)];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op   = $_POST['op'] ?? '';
    $role = (string)($_POST['role'] ?? '');
    $save = db()->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (:k, :v)
                           ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');

    if ($op === 'tasks') {
        $on = ($_POST['on'] ?? '') === '1';
        $save->execute([':k' => 'tasks_enabled', ':v' => $on ? '1' : '0']);
        flash_set('ok', $on ? 'Tasks is switched on again.' : 'Tasks is switched off. Its records are kept.');
        redirect('/role_tools.php');
    }
    if (!in_array($role, $roles, true)) {
        flash_set('error', 'Choose a role.');
        redirect('/role_tools.php');
    }
    if ($op === 'save') {
        $picked = is_array($_POST['tools'] ?? null) ? $_POST['tools'] : [];
        $save->execute([
            ':k' => 'role_tools_' . $role,
            ':v' => implode(',', array_intersect(array_keys(modules_available()), $picked)),
        ]);
        flash_set('ok', role_label($role) . ' tools saved. New people start with these.');
        redirect('/role_tools.php#role-' . $role);
    }
    if ($op === 'apply') {
        $wanted = role_tools($role);
        $ids    = is_array($_POST['people'] ?? null) ? array_map('intval', $_POST['people']) : [];
        $done   = 0;
        if ($wanted !== null) {
            $update = db()->prepare('UPDATE users SET modules = :m WHERE id = :id AND role = :r');
            foreach (array_intersect_key($byRole[$role], array_flip($ids)) as $id => $person) {
                $change = role_tools_change($person['modules'], $wanted);
                $update->execute([':m' => implode(',', $change['result']), ':id' => $id, ':r' => $role]);
                $done++;
            }
        }
        flash_set($done ? 'ok' : 'error', $done
            ? $done . ($done === 1 ? ' person' : ' people') . ' updated. They see the change on their next page.'
            : 'Nobody was ticked, so nothing changed.');
        redirect('/role_tools.php#role-' . $role);
    }
    redirect('/role_tools.php');
}

$tools   = modules_available();
$tasksOn = module_is_on('tasks');

$pageTitle = 'Tools for each role';
require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
    <h1>Tools for each role</h1>
    <p class="muted">Tick what each role should see. Admins always see everything, and everyone has their own duties, leave and notifications.
        For one person who needs something different, use <a href="/admin.php">Users &amp; access</a>.</p>
</div>

<?php foreach ($roles as $role):
    $members = $byRole[$role];
    $saved   = role_tools($role);
    $held    = array_count_values(array_merge([], ...array_column($members, 'modules')));
    // Until a list is saved, start from what most people in the role already have.
    $ticked  = $saved ?? array_keys(array_filter($held, static fn(int $n): bool => $n * 2 > count($members)));
    $differ  = [];
    if ($saved !== null) {
        foreach ($members as $id => $person) {
            $change = role_tools_change($person['modules'], $saved);
            if ($change['add'] || $change['remove']) $differ[$id] = $person + $change;
        }
    }
?>
<section class="card card-form" id="role-<?= e($role) ?>">
    <h2><?= e(role_label($role)) ?></h2>
    <p class="muted"><?= count($members) ?> <?= count($members) === 1 ? 'person' : 'people' ?>.
        <?= $saved === null ? 'Not saved yet. The ticks show what most of them have now.' : 'New people start with the ticked tools.' ?></p>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="op" value="save">
        <input type="hidden" name="role" value="<?= e($role) ?>">
        <div class="role-tools">
            <?php foreach ($tools as $key => [$name, $about]): ?>
            <label class="checkbox">
                <input type="checkbox" name="tools[]" value="<?= e($key) ?>" <?= in_array($key, $ticked, true) ? 'checked' : '' ?>>
                <span><strong><?= e($name) ?></strong><small class="muted"><?= e($about) ?> · <?= (int)($held[$key] ?? 0) ?> of <?= count($members) ?> have it</small></span>
            </label>
            <?php endforeach; ?>
        </div>
        <div class="actions"><button class="btn btn-primary">Save <?= e(strtolower(role_label($role))) ?> tools</button></div>
    </form>

    <?php if ($differ): ?>
    <form method="post" class="role-tools-differ">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="op" value="apply">
        <input type="hidden" name="role" value="<?= e($role) ?>">
        <h3>These people have different tools now</h3>
        <p class="muted">Tick the ones to change to the list above. Leave the others as they are.</p>
        <?php foreach ($differ as $id => $person): ?>
        <label class="checkbox role-tools-person">
            <input type="checkbox" name="people[]" value="<?= (int)$id ?>">
            <span><strong><?= e($person['name']) ?></strong><small class="muted"><?php
                $says = [];
                if ($person['add'])    $says[] = 'gets ' . module_names($person['add']);
                if ($person['remove']) $says[] = 'loses ' . module_names($person['remove']);
                echo e(implode(' · ', $says));
            ?></small></span>
        </label>
        <?php endforeach; ?>
        <div class="actions"><button class="btn">Change the ticked people</button></div>
    </form>
    <?php elseif ($saved !== null && $members): ?>
    <p class="muted">Everyone in this role has exactly these tools.</p>
    <?php endif; ?>
</section>
<?php endforeach; ?>

<section class="card card-form">
    <h2>Tasks</h2>
    <p class="muted"><?= $tasksOn
        ? 'The task board is on. People with the Tasks tool can open it.'
        : 'The task board is switched off for everyone. Its tasks and attachments are kept.' ?></p>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="op" value="tasks">
        <input type="hidden" name="on" value="<?= $tasksOn ? '0' : '1' ?>">
        <button class="btn"><?= $tasksOn ? 'Switch Tasks off' : 'Switch Tasks on again' ?></button>
    </form>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
