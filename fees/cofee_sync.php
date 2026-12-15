<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/cofee_roster.php';
require_once __DIR__.'/../includes/fee_views/helpers.php';

function cf_uploaded_rosters(string $field): array {
    $files=$_FILES[$field]??null;
    fa_check(is_array($files['tmp_name']??null) && $files['tmp_name'],'Choose the three group member exports.');
    foreach ($files['tmp_name'] as $i=>$path) {
        fa_check(($files['error'][$i]??null)===UPLOAD_ERR_OK && is_string($path) && is_uploaded_file($path),'Check the group member files.');
    }
    return $files['tmp_name'];
}

// Pasted CSV lives only for this request, just like a PHP file upload.
function cf_collection_input(string $field,array &$streams): string {
    $file=$_FILES[$field]??null;
    $text=trim((string)($_POST[$field]??''));
    if ($file && $file['error']!==UPLOAD_ERR_NO_FILE) {
        fa_check($text==='' && $file['error']===UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']),'Choose a file or paste CSV for each input.');
        return $file['tmp_name'];
    }
    fa_check($text!=='' && strlen($text)<=8388608,'Provide both the active roster and payment report.');
    $stream=tmpfile();
    fa_check($stream && fwrite($stream,$text)===strlen($text) && fflush($stream),'Could not read pasted file.');
    $streams[]=$stream;
    return stream_get_meta_data($stream)['uri'];
}

$user=require_admin();
header('Cache-Control: private, no-store');
$branch=app_setting('cofee_branch_name','The Little Graduates');
$today=date('Y-m-d');
$end=$today;
$error='';
$data=null;
$history=[];
$rosterOnly=false;
$enrolled=(int)db()->query("SELECT COUNT(*) FROM students WHERE is_active=1 AND enrollment_status='enrolled'")->fetchColumn();
$focus=(int)($_GET['student_id']??0);
if ($_SERVER['REQUEST_METHOD']==='POST') csrf_check();
try {
    if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['op']??'',['roster','live'],true)) {
        $rosterOnly=true;
        $focus=0;
        if ($_POST['op']==='live') {
            $members=cf_fetch_members();
        } else {
            $members=cf_read_rosters(cf_uploaded_rosters('roster'),cf_start($today),$today,$branch);
        }
        [$school]=cf_local(db());
        $data=cf_collect(['members'=>$members],$school,[],cf_start($today),$today);
    } elseif ($_SERVER['REQUEST_METHOD']==='POST') {
        $focus=0;
        $short=($_POST['format']??'')==='collections';
        if ($short) {
            $streams=[];
            $paths=['members'=>cf_collection_input('group_csv',$streams),'collections'=>cf_collection_input('report_csv',$streams)];
        } else $paths=['members'=>cf_uploaded_rosters('members')];
        foreach ($short?[]:CF_FILES as $kind=>$label) {
            if ($kind==='members') continue;
            $file=$_FILES[$kind]??null;
            fa_check($file && $file['error']===UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']),'Choose the file for '.$label.'.');
            $paths[$kind]=$file['tmp_name'];
        }
        $end=(string)$_POST['end'];
        $checks=[];
        if ($short && isset($_POST['reviewed'])) $checks['reviewed']=true;
        if (trim($_POST['expected']??'')!=='') $checks['members']=(int)$_POST['expected'];
        if (trim($_POST['paid_total']??'')!=='') $checks['received']=cf_amount($_POST['paid_total']);
        if (trim($_POST['link_total']??'')!=='') $checks['by_link']=cf_amount($_POST['link_total']);
        $data=cf_sync(db(),$paths,$branch,$end,($_POST['op']??'')==='save',(int)$user['id'],$checks);
        if (isset($data['id']) && !$data['blocks'] && $_POST['op']==='save') {
            flash_set('ok',$data['action'].' · No changes to invoices or payments.');
            redirect('/fees/cofee_sync.php?run='.$data['id']);
        }
    }
    $q=db()->prepare('SELECT id,as_of,fy_start,created_at,branch_key FROM fee_cofee_runs WHERE branch_key IN (?,?) ORDER BY id DESC');
    $q->execute([cf_scope($branch),cf_scope(cf_collection_scope($branch))]);
    $history=$q->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    if (!$data && $history) {
        $run=isset($_GET['run'])?(int)$_GET['run']:array_key_first($history);
        fa_check(isset($history[$run]),'Choose an available report.');
        $scope=$history[$run]['branch_key']===cf_scope($branch)?$branch:cf_collection_scope($branch);
        $data=cf_previous(db(),$scope,$history[$run]['fy_start'],$run);
        if (!isset($data['stats']['active_groups']) && !isset($_GET['run'])) $data=null;
    }
    if ($data && !$rosterOnly) [$school]=cf_local(db());
} catch (Throwable $err) {
    $data=null;
    $error=$err instanceof DomainException?$err->getMessage():'Could not read the report. Check the file format and migration 085.';
}
$pageTitle='Fees · Import payment history';
$bodyClass='page-fee-accounts';
require __DIR__.'/../includes/header.php';
?>
<link rel="stylesheet" href="/assets/css/fee-accounts.css?v=<?= filemtime(__DIR__.'/../assets/css/fee-accounts.css') ?>">
<div class="fa">
<nav class="fa-nav"><a href="/fees/?view=plans">← Fee settings</a><a href="/fees/?view=children">Children</a>
<a href="https://web.cofee.life/branches/reports" rel="noopener" target="_blank">CoFee reports ↗</a></nav>
<div class="fa-head"><div><h1>Import payment history</h1><small><?= e($branch) ?> · One-time import from CoFee. Existing bills and payments stay unchanged. You can repeat an import during the transition.</small></div>
<?php if ($history): ?><form class="fa-actions" method="get">
<select name="run" aria-label="Import history"><?php foreach ($history as $id=>$run): ?><option value="<?= $id ?>" <?= $id==($data['id']??0)?'selected':'' ?>>#<?= $id ?> · <?= $run['branch_key']===cf_scope($branch)?'Full':'Payments' ?> · <?= fa_short($run['as_of']) ?> · <?= e($run['created_at']) ?></option><?php endforeach; ?></select><button>View</button></form><?php endif; ?></div>
<details class="fa-card" id="cofee" <?= isset($_GET['settings'])?'open':'' ?>>
<summary>Legacy tools and connection settings</summary>
<p>File imports work without an API token. Use these tools only while you still manage enrolment in CoFee.</p>
<div class="fa-actions"><a href="/fees/cofee_enroll.php">Enrolment wizard</a><a href="/fees/cofee_admin_guide.php">Admin guide</a></div>
    <form method="post" action="/fees/config.php">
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
</details>
<?php if ($error): ?><p role="alert" class="amber"><?= e($error) ?></p><?php endif; ?>
<?php if (!$focus || !$data): ?>
<details class="fa-card" <?= !$data?'open':'' ?>><summary>Check active group members</summary>
<div class="fa-head"><h2>Active members only</h2><strong><?= $enrolled ?> enrolled in school</strong></div>
<p><strong><?= e(implode(' · ',CF_GROUPS)) ?></strong></p>
<p>In CoFee, open each group → Members → Export → Active members. Include Group, Admission Number and Status alongside Name and Primary Number. Select all three files together.</p>
<small>Check matches without saving. A child can be active in more than one group.</small>
<div class="fa-actions">
<?php if (cofee_is_configured()): ?>
<form method="post"><?php fa_hidden(); ?><button name="op" value="live">Check connected roster</button></form>
<?php else: ?><small>CoFee API is not connected.</small><?php endif; ?>
<form class="fa-actions" method="post" enctype="multipart/form-data">
<?php fa_hidden(); ?><label>Group member lists<input required multiple name="roster[]" type="file" accept=".csv,.xlsx"></label>
<button name="op" value="roster">Check matches</button></form>
</div></details>
<details class="fa-card" <?= !$data?'open':'' ?>><summary>Import payments from one Collection Report</summary>
<p>Choose files or paste CSV with headers. Use one combined group roster with Status and the 13-column Collection Report. Group and Quick Collect payments count only for a unique full name on the same active group roster. Check the branch before importing.</p>
<form method="post" enctype="multipart/form-data" autocomplete="off">
<?php fa_hidden(); ?><input type="hidden" name="format" value="collections">
<div class="fa-fields">
<?php foreach (['group_csv'=>'Active group roster','report_csv'=>'Collection Report'] as $field=>$label): ?>
<div><label><?= $label ?><input name="<?= $field ?>" type="file" accept=".csv,.xlsx"></label>
<label>Or paste <?= $label ?> CSV<textarea name="<?= $field ?>" rows="3" spellcheck="false" style="width:100%"></textarea></label></div>
<?php endforeach; ?>
<label>Through<input type="date" name="end" required max="<?= $today ?>" value="<?= e($end) ?>"></label>
<label>Active payments to check (₹)<input name="paid_total" inputmode="decimal" placeholder="Optional"></label>
</div>
<label><input type="checkbox" name="reviewed" value="1"> Apply reviewed student links</label>
<small>Optional roster columns · Reviewed child (exact school name) and Match basis (phone or confirmed). Use confirmed only for individually verified identities. Leave both blank for automatic matching.</small>
<small>Group schedules may include Next installment amount, Next request date, Total pending, Fee cycle, Reference fee, Fee basis, School start and Coverage from / through. These are for review only.</small>
<small>Include all Not Paid rows. To verify amounts, supply Raised unpaid or Total due per membership, excluding future instalments. A zero paid amount alone cannot tell us how much remains.</small>
<div class="fa-actions"><button name="op" value="preview">Preview payments</button>
<button class="primary" name="op" value="save">Save payment comparison</button></div>
<small>Preview saves nothing. Supply the same inputs again to save. No invoices or payment reminders are created.</small>
</form></details>
<details class="fa-card"><summary>Import financial-year reports</summary>
<p>Select the same group member files. In Branch Reports, export Collection Report four times for these three groups only. Exclude Quick Collect and leave Group by blank.</p>
<p>Use 1 April through the same end date, all columns and UTF-8 CSV or single-sheet XLSX. Use a header-only file for an empty report. Check totals against active memberships only.</p>
<form method="post" enctype="multipart/form-data">
<?php fa_hidden(); ?>
<div class="fa-fields">
<label>Through<input type="date" name="end" required max="<?= $today ?>" value="<?= e($end) ?>"></label>
<?php foreach (CF_FILES as $kind=>$label): ?>
<label><?= e($label) ?><input required name="<?= $kind ?><?= $kind==='members'?'[]':'' ?>" <?= $kind==='members'?'multiple':'' ?> type="file" accept=".csv,.xlsx"></label>
<?php endforeach; ?>
<label>Unique active members to check<input type="number" name="expected" min="1" placeholder="Optional"></label>
<label>Link-date total to check (₹)<input name="link_total" inputmode="decimal" placeholder="Optional"></label>
<label>Paid-date total to check (₹)<input name="paid_total" inputmode="decimal" placeholder="Optional"></label>
</div>
<div class="fa-actions"><button name="op" value="preview">Preview only</button>
<button class="primary" name="op" value="save">Save comparison</button></div>
<small>Preview stores nothing. Choose the files again to save. Older comparisons remain available.</small>
</form></details>
<?php endif; if ($data):
$s=$data['stats'];
$short=isset($s['collections']);
$byPerson=[];
foreach ($data['rows'] as $r) $byPerson[$r['person']][]=$r;
?>
<?php if (!$focus && isset($s['active_groups'])): ?>
<h2><?= $s['members'] ?> unique active members · <?= $s['roster_rows'] ?> memberships</h2>
<div class="fa-stats"><?php foreach ($s['active_groups'] as $group=>$count): ?>
<div><small><?= e($group) ?></small><strong><?= (int)$count ?></strong>active</div>
<?php endforeach; ?></div>
<?php if ($s['inactive'] || $s['unassigned']): ?>
<p class="amber">Excluded · <?= $s['inactive'] ?> inactive memberships · <?= $s['unassigned'] ?> report identities without a unique group match</p>
<?php endif; ?>
<?php elseif (!$focus): ?><p class="amber">Historical comparison · Includes the previous branch-wide roster.</p><?php endif; ?>
<?php if ($rosterOnly): ?>
<p><?= $s['matched'] ?> matched · <?= $s['review'] ?> identities to check · <?= $s['school_only'] ?> active school children without a confirmed match</p>
<?php else: ?>
<div class="fa-head"><h2><?= e($data['action']??('Saved #'.$data['id'])) ?> · <?= fa_short($data['start']) ?> – <?= fa_short($data['end']) ?></h2>
<?php if ($focus): ?><a href="/fees/cofee_sync.php">Show everyone</a><?php endif; ?></div>
<?php foreach ($data['blocks']??[] as $reason): ?><p role="alert" class="amber">Not saved · <?= e($reason) ?></p><?php endforeach; ?>
<?php if ($short):
    $linked=cf_by_student($data);
    $paidLinked=array_sum(array_column($linked,'received'));
    $requests=cf_next_requests($linked,$today,$data['end']);
    if (!$focus): ?>
<section class="fa-card">
<div class="fa-head"><h2><?= count($linked) ?> linked children · <?= $s['matched'] ?> CoFee names</h2>
<?php if (isset($data['id']) && $data['id']===array_key_first($history) && $data['start']===cf_start($today)): ?>
<a href="/fees/?view=children&amp;source=cofee">View linked children →</a>
<?php endif; ?></div>
<?php fa_line('Linked payments',fa_rupees($paidLinked));
fa_line($s['review'].' names awaiting review',fa_rupees($s['received']-$paidLinked));
foreach ($requests as $date=>$amounts) fa_line('CoFee request · '.fa_short($date),fa_rupees(array_sum($amounts)),count($amounts).' children · no new invoices'); ?>
</section>
<?php elseif (isset($linked[$focus])): $summary=$linked[$focus]; ?>
<section class="fa-card">
<div class="fa-head"><h2><?= e($school[$focus]['name']??'Child account') ?></h2>
<a href="/fees/?view=account&amp;student_id=<?= $focus ?>">School account →</a></div>
<?php fa_line('Received via CoFee',fa_rupees($summary['received']),$summary['payments'].' payments · '.implode(' / ',$summary['labels']));
foreach ($summary['groups'] as $group=>$value) fa_line($group,fa_rupees($value)); ?>
<small>Payment history only. This report does not establish dues or due dates.</small>
</section>
<?php endif; endif; if (!$focus): ?>
<div class="fa-stats fa-account-stats">
<div><small>Matched to school</small><strong><?= $s['matched'] ?></strong>of <?= $s['members'] ?> roster identities</div>
<div><small>Check identity</small><strong class="amber"><?= $s['review'] ?></strong><?= $s['school_only'] ?> active children without a match</div>
<div><small>Received by paid date</small><strong><?= fa_rupees($s['received']) ?></strong><?= $s['local_confirmed'] ?> matched receipts</div>
<?php if ($short): ?><div><small>Transactions</small><strong><?= $s['transactions'] ?></strong><?= $s['flagged_rows'] ?> to review</div>
<?php else: ?><div><small>Remaining by due date</small><strong><?= fa_rupees($s['due']) ?></strong><?= $s['flagged_rows'] ?> rows to review</div><?php endif; ?>
</div>
<p>Roster rows · <?= $s['roster_rows'] ?> &nbsp; Invoice IDs · <?= $s['invoices'] ?> &nbsp; Transaction IDs · <?= $s['transactions'] ?> &nbsp; Missing local references · <?= $s['unrecorded'] ?></p>
<?php if ($short): ?>
<?php $raised=cf_raised_summary(cf_by_student($data)); ?>
<p><strong>Raised and unpaid</strong> · <?= $raised['count'] ?> linked requests · <?= fa_rupees($raised['total']) ?> verified · <?= $raised['unknown'] ?> amounts to check. These are excluded from receipts.</p>
<small>Source report · <?= $s['collections']['unpaid'] ?> unpaid requests. Skipped <?= $s['collections']['copies'] ?> repeat lines and <?= $s['collections']['outside'] ?> out-of-scope transactions.</small>
<?php endif; ?>
<?php if (isset($s['by_link'])): ?>
<p>Collected by link creation date · <strong><?= fa_rupees($s['by_link']) ?></strong> &nbsp; Difference from paid date · <?= fa_rupees($s['received']-$s['by_link']) ?></p>
<?php endif; ?>
<small>Review totals before use. Conflicting transaction IDs and unverified amounts are excluded. Local matches reflect the time of import. Unmatched receipts may already exist under a different reference.</small>
<details class="fa-card"><summary>Activity by group · <?= count($data['groups']) ?></summary>
<?php foreach ($data['groups'] as $name=>$g) fa_line((string)$name,fa_rupees($g['received']).' paid',$g['people'].' identities'.($short?'':' · '.fa_rupees($g['due']).' remaining')); ?>
</details>
<?php endif; endif; if (!$focus): ?>
<details class="fa-card"><summary>Active school children without a confirmed match · <?= count($data['schoolOnly']) ?></summary>
<?php foreach ($data['schoolOnly'] as $id): ?><p><a href="/students/view.php?id=<?= (int)$id ?>"><?= e($school[$id]['name']??'Former student') ?> · <?= e($school[$id]['admission']??'') ?></a></p><?php endforeach; ?>
</details>
<?php endif; ?>
<label>Find a member, group, invoice or reference<input type="search" id="cf-find" placeholder="Search this comparison"></label>
<label><input type="checkbox" id="cf-review"> Only show items to check</label>
<?php
$found=false;
foreach (['Check identity','Matched'] as $category) {
    foreach ($data['people'] as $key=>$person) {
        $id=$person['student'];
        if (($id?'Matched':'Check identity')!==$category || ($focus && $id!==$focus)) continue;
        $found=true;
        $entries=$byPerson[$key]??[];
        $review=!$id || array_filter($entries,static fn($row)=>$row['issues'] || $row['reconciliation']==='No local reference');
?>
<details class="fa-card" data-cf-item="<?= $review?'review':'ok' ?>" <?= $focus?'open':'' ?>>
<summary><?= e($person['name']?:'Unnamed payment') ?><?= $id && !$focus?' → '.e($school[$id]['name']??'Child account'):'' ?> · <?= e($person['admission']) ?> <span class="<?= $review?'amber':'green' ?>"><?= $category ?><?= $id && $review?' · Check receipts':'' ?></span>
<small><?= e(implode(' · ',array_unique(array_merge($person['groups'],$person['activity'])))) ?><?php if (!$rosterOnly): ?> · <?= fa_rupees($person['received']) ?> paid<?php if (!$short): ?> · <?= fa_rupees($person['due']) ?> left<?php endif; endif; ?></small></summary>
<?php if ($id): ?><a href="/fees/?view=account&amp;student_id=<?= (int)$id ?>"><?= e($school[$id]['name']??'Child account') ?> →</a> · <?= e($person['reason']) ?>
<?php else: ?><p class="amber"><?= e(implode(' · ',array_unique($person['issues']))) ?></p>
<?php foreach ($person['possible'] as $candidate): ?><p>Possible match · <a href="/students/view.php?id=<?= (int)$candidate ?>"><?= e($school[$candidate]['name']??'Former student') ?> · <?= e($school[$candidate]['admission']??'') ?></a></p><?php endforeach; endif; ?>
<?php if (!$entries && !$rosterOnly): ?><p>No financial activity in these reports.</p><?php endif; ?>
<?php foreach ($entries as $r):
    $details=[$r['group'],$short?$r['type']:$r['head'],$r['invoice']?'Invoice '.$r['invoice']:'',$r['tx']?'Transaction '.$r['tx']:'',$r['method'],$r['utr']];
    foreach (CF_DATE_COLUMNS as $k=>$label) if ($r[$k]) $details[]=ucfirst($label).' '.$r[$k];
    foreach (['total'=>'Billed','paid_to_date'=>'Paid to date','balance'=>'Remaining','settlement'=>'Settled'] as $k=>$label) if ($r[$k]!==null) $details[]=$label.' '.fa_rupees($r[$k]);
    foreach ($r['items']??[] as $item) if ($item['label']!=='') $details[]=$item['label'].' '.fa_rupees($item['amount']);
    if (!empty($r['notes'])) $details[]=$r['notes'];
    $details[]=$r['reconciliation'];
    fa_line($r['status']?:'Check status',$r['amount']===null?'—':fa_rupees($r['amount']),implode(' · ',array_filter(array_merge($details,$r['issues']))),$r['issues']?'amber':'');
endforeach; ?>
</details>
<?php } } if (!$found): ?><p>No matched CoFee history for this child in this comparison.</p><?php endif; ?>
<script>
(() => {
    const search = document.getElementById('cf-find'), review = document.getElementById('cf-review');
    const rows = [...document.querySelectorAll('[data-cf-item]')].map(el => [el, el.textContent.toLowerCase()]);
    const filter = () => {
        for (const [el, text] of rows) el.hidden = (review.checked && el.dataset.cfItem !== 'review') || !text.includes(search.value.toLowerCase().trim());
    };
    search.addEventListener('input', filter);
    review.addEventListener('change', filter);
})();
</script>
<?php endif; ?>
</div>
<?php require __DIR__.'/../includes/footer.php'; ?>
