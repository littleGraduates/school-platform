<?php
/**
 * fees/config.php — admin: manage fee amounts for the calculator + parent guide.
 *
 * Saves each fee component as a row in app_settings with key prefix 'fee_'.
 * The public calculator and parent guide read these via includes/fees.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/fees.php';

require_admin();
require_once __DIR__.'/../includes/fee_schedule.php';

$fields = [
    ['key' => 'admission_fee',     'label' => 'Admission / Registration Fee',    'default' => 7500],
    ['key' => 'starter_kit',       'label' => 'Yearly Starter Kit',              'default' => 6500],
    ['key' => 'resource_renewal',  'label' => 'Annual Resource Renewal',         'default' => 5000],
    ['key' => 'school_fee_monthly','label' => 'School Fee (monthly base)',       'default' => 7900],
    ['key' => 'monthly_billing',   'label' => 'Monthly Billing Add-on',          'default' => 300],
    ['key' => 'weekly_rate',       'label' => 'School Fee (weekly rate)',         'default' => 1975],
    ['key' => 'quarterly_rate',    'label' => 'School Fee (quarterly rate)',      'default' => 22800],
    ['key' => 'daycare_monthly',   'label' => 'Daycare (monthly) — 0 disables the Daycare fee tier', 'default' => 0],
    ['key' => 'care_rest',         'label' => 'Rest Care (monthly add-on)',      'default' => 1500],
    ['key' => 'care_enrichment',   'label' => 'Enrichment Care (monthly)',       'default' => 3800],
    ['key' => 'care_fullday',      'label' => 'Full Day Care (monthly)',         'default' => 5500],
    ['key' => 'ukg_readiness',     'label' => 'UKG Readiness Programme (monthly)','default' => 1500],
    ['key' => 'late_fee',          'label' => 'Late Payment Fee',                'default' => 500],
    ['key' => 'grace_days',        'label' => 'Grace Period (days)',             'default' => 7],
    ['key' => 'payment_due_day',   'label' => 'Monthly Payment Due Day (e.g. 5 = before 5th)', 'default' => 5],
];

foreach (['early','full','halfDay','fullDay','registration','after','evening'] as $code) {
    $fields[]=['key'=>'account_'.$code,'label'=>FA_LABELS[$code].' · fee accounts','default'=>FA_GUIDE[$code]];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_section']??'')==='rates') {
    csrf_check();
    $pdo = db();
    foreach ($fields as $f) {
        $n=filter_var($_POST[$f['key']]??'',FILTER_VALIDATE_INT);
        $max=match($f['key']) { 'grace_days'=>60,'payment_due_day'=>31,default=>999999 };
        if ($n===false || $n<($f['key']==='payment_due_day'?1:0) || $n>$max) {
            flash_set('error','Check the value for '.$f['label'].'. No rates changed.');
            redirect('/fees/config.php');
        }
    }
    $pdo->beginTransaction();
    foreach ($fields as $f) {
        $val = (string)(int)$_POST[$f['key']];
        $pdo->prepare("
            INSERT INTO app_settings (setting_key, setting_value)
            VALUES (:k, :v)
            ON DUPLICATE KEY UPDATE setting_value = :v2
        ")->execute([':k' => 'fee_' . $f['key'], ':v' => $val, ':v2' => $val]);
    }
    $pdo->commit();
    app_setting_clear_cache();
    flash_set('ok', 'Fee configuration saved. The calculator and parent guide now use the new amounts.');
    redirect('/fees/config.php');
}

// Handle CoFee API settings separately (string values, not integers).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_section'] ?? '') === 'cofee') {
    csrf_check();
    $pdo = db();
    $pdo->beginTransaction();
    $cofeeFields = ['cofee_branch_name', 'cofee_org_id', 'cofee_branch_id', 'cofee_token'];
    foreach ($cofeeFields as $k) {
        $val = trim((string)($_POST[$k] ?? ''));
        if ((in_array($k,['cofee_token','cofee_branch_name'],true) && $val==='') || !isset($_POST[$k])) continue;
        $pdo->prepare("
            INSERT INTO app_settings (setting_key, setting_value)
            VALUES (:k, :v)
            ON DUPLICATE KEY UPDATE setting_value = :v2
        ")->execute([':k' => $k, ':v' => $val, ':v2' => $val]);
    }
    // Also save group IDs so the wizard can link directly.
    $groupFields = ['cofee_group_joining', 'cofee_group_monthly', 'cofee_group_weekly', 'cofee_group_quarterly', 'cofee_group_ukg'];
    foreach ($groupFields as $k) {
        if (!isset($_POST[$k])) continue;
        $val = trim((string)$_POST[$k]);
        $pdo->prepare("
            INSERT INTO app_settings (setting_key, setting_value)
            VALUES (:k, :v)
            ON DUPLICATE KEY UPDATE setting_value = :v2
        ")->execute([':k' => $k, ':v' => $val, ':v2' => $val]);
    }
    $pdo->commit();
    app_setting_clear_cache();
    flash_set('ok', 'CoFee API settings saved.');
    redirect('/fees/config.php#cofee');
}

$pageTitle = 'Fee Configuration';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
    <div>
        <a href="/fees/?view=plans">← Fee settings</a><h1>Calculator and template rates</h1>
        <p class="muted">These rates supply new plan templates, the <a href="/fees_calculator.php" target="_blank">public fee calculator</a> and the parent fee guide. Edit published rates in <a href="/fees/?view=plans">Fee plans</a>. Existing agreements stay unchanged.</p>
    </div>
    <div class="actionbar">
        <a class="btn" href="/fees_calculator.php" target="_blank">Preview calculator</a>
    </div>
</div>

<link rel="stylesheet" href="/assets/css/fee-accounts.css?v=<?= filemtime(__DIR__.'/../assets/css/fee-accounts.css') ?>">
<form method="post" class="fa">
    <input type="hidden" name="_section" value="rates">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <?php
    $groups=[
        'School fees'=>['school_fee_monthly','monthly_billing','quarterly_rate','ukg_readiness'],
        'Joining and annual fees'=>['admission_fee','starter_kit','resource_renewal'],
        'Weekday care'=>['account_early','care_enrichment','account_full'],
        'On-demand days'=>['account_halfDay','account_fullDay'],
        'External daycare'=>['account_registration','account_after','account_evening'],
        'Payment terms'=>['grace_days','late_fee'],
        'Calculator only'=>['weekly_rate','daycare_monthly','care_rest','care_fullday','payment_due_day'],
    ];
    $byKey=array_column($fields,null,'key');
    foreach ($groups as $heading=>$keys): ?>
    <section class="fa-card">
        <h2><?= e($heading) ?></h2>
        <?php if ($heading==='Payment terms'): ?><small>Prepaid and non-refundable. Absences do not reduce fees. Only admins can approve exceptions.</small>
        <?php elseif ($heading==='School fees'): ?><small>Monthly payments include the base fee and monthly add-on. Quarterly billing uses the quarter rate.</small>
        <?php elseif ($heading==='Calculator only'): ?><small>These options are used for estimates and do not generate charges on fee accounts.</small><?php endif; ?>
        <div class="fa-fields">
        <?php foreach ($keys as $key): $f=$byKey[$key]; ?>
            <label><?= e(str_replace(' · fee accounts','',$f['label'])) ?><?= in_array($key,['grace_days','payment_due_day'],true)?'':' (₹)' ?>
                <input id="<?= e($key) ?>" name="<?= e($key) ?>" type="number" required
                       min="<?= $key==='payment_due_day'?1:0 ?>" max="<?= match($key){'grace_days'=>60,'payment_due_day'=>31,default=>999999} ?>"
                       step="1" value="<?= (int)fee_int($key,$f['default']) ?>">
            </label>
        <?php endforeach; ?>
        </div>
    </section>
    <?php endforeach; ?>
    <div class="fa-actions"><button class="primary" type="submit">Save school rates</button><a href="/fees/?view=plans">Cancel</a></div>
</form>

<section class="card" id="cofee">
    <h2>CoFee API Integration</h2>
    <p class="muted small"><a href="/fees/cofee_sync.php">CoFee sync</a> uses branch exports and requires no login token. API credentials below are for the separate enrolment wizard.</p>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="_section" value="cofee">
        <table class="data-table">
            <tbody>
                <tr>
                    <td><label for="cofee_branch_name">Branch name in reports</label></td>
                    <td><input required maxlength="150" id="cofee_branch_name" name="cofee_branch_name" value="<?= e(app_setting('cofee_branch_name','The Little Graduates')) ?>"></td>
                </tr>
                <tr>
                    <td><label for="cofee_org_id">Organisation ID</label></td>
                    <td><input id="cofee_org_id" name="cofee_org_id" value="<?= e((string)app_setting('cofee_org_id', 'org_DmdMcjbAFx2232')) ?>" placeholder="org_..."></td>
                </tr>
                <tr>
                    <td><label for="cofee_branch_id">Branch ID</label></td>
                    <td><input id="cofee_branch_id" name="cofee_branch_id" value="<?= e((string)app_setting('cofee_branch_id', 'brch_ZG3hZaurVN2682')) ?>" placeholder="brch_..."></td>
                </tr>
                <tr>
                    <td><label for="cofee_token">JWT Token</label></td>
                    <td><input id="cofee_token" name="cofee_token" type="password" autocomplete="new-password" placeholder="Leave blank to keep saved token"></td>
                </tr>
            </tbody>
        </table>

        <h3 style="margin-top:1rem;">CoFee Group IDs</h3>
        <p class="muted small">Paste the group IDs from CoFee so the wizard can link and enrol directly. Find them in Groups → click a group → the URL contains the ID (grp_...).</p>
        <table class="data-table">
            <tbody>
                <tr><td><label>Joining Fees group</label></td><td><input name="cofee_group_joining" value="<?= e((string)app_setting('cofee_group_joining', '')) ?>" placeholder="grp_..."></td></tr>
                <tr><td><label>School Fee — Monthly group</label></td><td><input name="cofee_group_monthly" value="<?= e((string)app_setting('cofee_group_monthly', '')) ?>" placeholder="grp_..."></td></tr>
                <tr><td><label>School Fee — Weekly group</label></td><td><input name="cofee_group_weekly" value="<?= e((string)app_setting('cofee_group_weekly', '')) ?>" placeholder="grp_..."></td></tr>
                <tr><td><label>School Fee — Quarterly group</label></td><td><input name="cofee_group_quarterly" value="<?= e((string)app_setting('cofee_group_quarterly', '')) ?>" placeholder="grp_..."></td></tr>
                <tr><td><label>UKG Readiness group</label></td><td><input name="cofee_group_ukg" value="<?= e((string)app_setting('cofee_group_ukg', '')) ?>" placeholder="grp_..."></td></tr>
            </tbody>
        </table>
        <div class="actions" style="margin-top:.8rem;">
            <button class="btn btn-primary" type="submit">Save CoFee settings</button>
        </div>
    </form>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>
