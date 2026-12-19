<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/id_card_branches.php';

$user = require_admin();
header('Cache-Control: private, no-store');
$pdo = db();
$branches = id_card_branches($pdo);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $assign = ($_POST['op'] ?? '') === 'assign';
    try {
        $id = filter_input(INPUT_POST, 'branch_id', FILTER_VALIDATE_INT);
        if ($assign) {
            $people = json_decode(is_string($_POST['people'] ?? null) ? $_POST['people'] : '', true);
            id_card_assign_branch($pdo, $user, (int)$id, is_array($people) ? $people : []);
            flash_set('ok', 'Assigned ' . count($people) . ' to ' . $branches[$id]['name'] . '. Permanent IDs are unchanged.');
        } elseif (($_POST['op'] ?? '') === 'save' && ($id === 0 || isset($branches[$id]))) {
            [$name, $phone] = id_card_branch_details(
                is_string($_POST['name'] ?? null) ? $_POST['name'] : '',
                is_string($_POST['phone'] ?? null) ? $_POST['phone'] : ''
            );
            if ($id === 0) {
                $pdo->prepare('INSERT INTO id_card_branches (name, phone) VALUES (?, ?)')->execute([$name, $phone]);
            } else {
                $pdo->prepare('UPDATE id_card_branches SET name = ?, phone = ? WHERE id = ?')->execute([$name, $phone, $id]);
            }
            flash_set('ok', 'Saved ' . $name . '. Open ID cards to see the updated details.');
        } else {
            throw new InvalidArgumentException('Choose a valid branch.');
        }
    } catch (InvalidArgumentException $error) {
        flash_set('error', $error->getMessage());
    } catch (PDOException $error) {
        flash_set('error', ($error->errorInfo[1] ?? null) === 1062
            ? 'That branch name already exists.' : 'Could not save the branch. Refresh and try again.');
    }
    redirect($assign ? '/id_cards/index.php' : '/id_cards/branches.php');
}

$pageTitle = 'ID card branches';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header" style="margin-bottom:1rem">
    <h1>ID card branches</h1>
    <a class="btn btn-primary" href="/id_cards/index.php">Open ID cards</a>
</div>
<p>Each card shows its branch name and phone above the photo. Changes apply to everyone at that branch.</p>
<p>New cards use <?= e($branches[ID_CARD_HOME_BRANCH]['name']) ?>. To transfer students or teachers, select their cards and choose <strong>Assign branch</strong>. Their IDs and saved photos stay the same.</p>
<?php foreach ($branches + [0 => ['name' => '', 'phone' => '']] as $id => $branch): ?>
    <section class="card card-form">
        <h2><?= $id ? e($branch['name']) : 'Add a branch' ?><?= $id === ID_CARD_HOME_BRANCH ? ' · Default' : '' ?></h2>
        <form method="post">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="op" value="save">
            <input type="hidden" name="branch_id" value="<?= $id ?>">
            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,230px),1fr)); gap:12px">
                <div class="field">
                    <label for="name-<?= $id ?>">Branch name</label>
                    <input id="name-<?= $id ?>" name="name" maxlength="32" value="<?= e($branch['name']) ?>" required>
                </div>
                <div class="field">
                    <label for="phone-<?= $id ?>">Branch phone</label>
                    <input id="phone-<?= $id ?>" name="phone" type="tel" maxlength="24" value="<?= e($branch['phone']) ?>" required>
                </div>
            </div>
            <button class="btn btn-primary" type="submit"><?= $id ? 'Save changes' : 'Add branch' ?></button>
        </form>
    </section>
<?php endforeach; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
