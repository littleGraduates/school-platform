<?php
declare(strict_types=1);
require_once __DIR__.'/fee_accounts.php';
require_once __DIR__.'/cofee_sync.php';
require_once __DIR__.'/fee_delivery.php';

function fb_options(array $input,string $today): array {
    $first=fa_day(substr($today,0,7).'-01','+1 month');
    $from=(string)($input['from']??$first);
    $year=(int)substr($from,0,4)+(int)(substr($from,5,2)>'05');
    $through=(string)($input['through']??"$year-05-31");
    fa_date($from);
    fa_date($through);
    fa_check($from>=$today && $through>=$from && $through<fa_day($from,'+2 years') && $from<=fa_day($today,'+1 year'),
        'Start today or within the next year and choose up to two years of billing dates.');
    $template=(string)($input['template']??'match');
    $mode=($input['mode']??'')==='saved'?'saved':'new';
    return compact('from','through','template','mode');
}

// Choices for children without an agreement are previews only. A draft cannot
// activate a plan, replace a concession or change an existing billing cycle.
function fb_templates(array $history,string $from): array {
    $choices=[];
    foreach (fp_available($history,$from) as $v) {
        foreach ($v['items'] as $item) {
            $care=in_array($item['binding'],FP_SLOTS,true);
            if (!$care && ($item['type']!=='tuition' || !in_array($item['cycle'],['monthly','quarter','annual'],true))) continue;
            if ($care && array_filter($v['items'],fn($x)=>$x['type']==='tuition')) continue;
            $opts=['frequency'=>$care?'':$item['cycle'],'care'=>$care?$item['binding']:'none'];
            $choices[$v['id'].'-'.$item['id']]=['version'=>$v,'options'=>$opts,'rate'=>$item['amount']*100,
                'label'=>$v['name'].' · '.($care?$item['label']:FP_CYCLES[$item['cycle']]).' · '.fp_price($item)];
        }
    }
    return $choices;
}

function fb_cycle(string $key,array $plan): string {
    if (str_ends_with($key,'-join')) return 'once';
    if (str_starts_with($key,'school-')) return $plan['frequency'];
    if (str_starts_with($key,'renewal-')) return 'annual';
    if (preg_match('/^(care|ukg)-/',$key)) return 'monthly';
    foreach ($plan['definition']['items']??[] as $item) {
        if (substr($key,0,-8)==='item-'.$item['id']) return $item['cycle'];
    }
    return 'once';
}

function fb_charges(array $a,array $ledger,string $from,string $through): array {
    $rows=fa_schedule($a,$through);
    fa_apply_exceptions($a,$rows);
    $invoices=[];
    foreach ($rows as $key=>$r) {
        if ($r['on']<$from || $r['on']>$through || $r['amount']<=0 || isset($ledger[$key])) continue;
        $plan=fp_at($a,$r['on']);
        $invoices[$key]=['cycle'=>fb_cycle($key,$plan),'label'=>$r['label'],'amount'=>$r['amount'],'on'=>$r['on'],'until'=>$r['until'],
            'detail'=>$r['detail'],'plan'=>$plan['plan'],'version'=>$plan['versionId']??0,
            'planId'=>$plan['planId'],'start'=>$plan['start'],'frequency'=>$plan['frequency'],'care'=>$plan['care']]
            +fa_charge_service($key,$r);
    }
    uasort($invoices,static fn($l,$r)=>strcmp($l['on'],$r['on']));
    return $invoices;
}

function fb_overlaps(string $key,array $line,array $periods): bool {
    $group=match(explode('-',$key)[0]) {
        'school'=>CF_GROUPS['yearly'],'care','day'=>CF_GROUPS['aftercare'],default=>null
    };
    if (!$group || empty($line['from'])) return false;
    foreach ($periods[$group]??[] as $p) {
        if ($p['from']<=$line['through'] && $p['through']>=$line['from']) return true;
    }
    return false;
}

function fb_coverage(string $today): array {
    $scope=cf_collection_scope(app_setting('cofee_branch_name','The Little Graduates'));
    $fy=cf_start($today);
    $periods=$versions=$history=$review=$raised=[];
    foreach ([$fy,fa_day($fy,'-1 year')] as $start) {
        $report=cf_previous(db(),$scope,$start);
        if (!$report) continue;
        $versions[]=$report['id'];
        $students=cf_by_student($report);
        foreach ($students as $id=>$student) {
            foreach ($student['raised']??[] as $group=>$request) $raised[$id][$group]=$report['end'];
            if ($start===$fy) $history[$id]=$student['schedules'][CF_GROUPS['yearly']]??[];
            foreach ($student['schedules']??[] as $group=>$s) if (!empty($s['from'])) $periods[$id][$group][]=$s;
        }
        foreach (cf_fee_activity($report,$students)['rows'] as $receipt) {
            $id=$receipt['childId'];
            if (!$id) continue;
            $p=$receipt['period'];
            $group=$receipt['group'];
            if ($group===CF_GROUPS['joining']) {
                if (empty($receipt['tuitionMonths']) && !(cf_annual_item($receipt) && isset($report['periods'][$receipt['tx']]))) continue;
                $group=CF_GROUPS['yearly'];
                if (empty($p['from']) || !empty($p['suggested'])) {
                    // An item identifies tuition received, not its exact dates.
                    if (!empty($receipt['tuitionMonths']) && ($start===$fy || !empty($p['from']))) {
                        $review[$id][]=['period'=>$p,'tx'=>$receipt['tx'],'paid'=>$receipt['paid'],
                            'description'=>fa_joining_label($receipt),'current'=>$start===$fy];
                    }
                    continue;
                }
            }
            if (!empty($p['from']) && empty($p['suggested'])) $periods[$id][$group][]=$p;
        }
    }
    return [$periods,$versions,$history,$review,$raised];
}

function fb_joining_warnings(string $key,array $line,array $reviews): array {
    if (!str_starts_with($key,'school-') || empty($line['from'])) return [];
    return array_values(array_filter($reviews,static function($r) use($line) {
        $p=$r['period'];
        return empty($p['from']) || ($p['from']<=$line['through'] && $p['through']>=$line['from']);
    }));
}

// Offer an unconfirmed preview only where a published tuition rate matches.
// Never convert this suggestion into a child agreement.
function fb_match(array $templates,array $history,array $defaults): ?array {
    $frequency=match($history['cycle']??'') {
        'monthly'=>'monthly','quarterly'=>'quarter','annual'=>'annual',default=>null
    };
    if (!$frequency || empty($history['fee'])) return null;
    $matches=$preferred=[];
    foreach ($templates as $choice) {
        if ($choice['options']['frequency']!==$frequency || $choice['rate']!==$history['fee']) continue;
        $v=$choice['version'];
        $matches[]=$choice;
        if (($defaults[$v['programme']]??null)===$v['plan_id']) $preferred[]=$choice;
    }
    if (count($preferred)===1) return $preferred[0];
    return count($matches)===1?$matches[0]:null;
}

// Preview and submit use the same server-side calculation. A different
// agreement, imported history, date, draft or amount invalidates a selection.
function fb_preview(array $options,string $today,array $children,string $secret): array {
    ['from'=>$from,'through'=>$through,'template'=>$template,'mode'=>$mode]=$options;
    $saved=$mode==='saved';
    $plans=fp_history();
    $templates=fb_templates($plans,$from);
    $defaults=fp_defaults(fp_available($plans,$from),$from);
    fa_check($saved || $template==='match' || $template==='' || isset($templates[$template]),'Choose a plan available at the billing start.');
    $accounts=array_column(fa_query('SELECT * FROM fee_accounts')->fetchAll(),null,'student_id');
    $ledger=fa_ledger();
    $drafts=[];
    foreach (fa_query('SELECT d.*,j.state automation,j.reason hold_reason,j.whatsapp,j.email
        FROM fee_invoice_drafts d LEFT JOIN fee_invoice_jobs j ON j.draft_id=d.id
        WHERE d.open_slot=1 ORDER BY d.bill_on,d.id') as $d) {
        $id=(int)$d['student_id'];
        if (!isset($ledger[$id][$d['item_key']])) $drafts[$id][$d['item_key']]=$d;
    }
    [$periods,$versions,$history,$review,$raised]=fb_coverage($today);
    $lines=$empty=[];
    $count=0;
    foreach ($children as $id=>$child) {
        $record=$accounts[$id]??null;
        $active=!empty($record['active']);
        $existing=$drafts[$id]??[];
        $count+=count($existing);
        if ($saved && !$existing) continue;
        $a=null;
        if ($active) $a=fa_decode($record['arrangement']);
        elseif (!$saved && $template) {
            $match=$template==='match';
            $choice=$match?fb_match($templates,$history[$id]??[],$defaults):$templates[$template];
            $start=$from;
            if ($match && !empty($history[$id]['through'])) {
                $start=max($start,$history[$id]['renewal']??fa_day($history[$id]['through'],'+1 day'));
            }
            if ($choice && $start<=$through) {
                $a=fp_agreement($choice['version'],$choice['options']+['start'=>$start],$today);
            }
        }
        $charges=$a?fb_charges($a,$ledger[$id]??[],
            $saved?min(array_column($existing,'bill_on')):$from,$saved?max(array_column($existing,'bill_on')):$through):[];
        $added=0;
        foreach ($saved?$existing:$charges as $key=>$value) {
            if (!$saved && isset($existing[$key])) continue;
            $line=$saved?fa_decode($value['snapshot']):$value;
            if (!$saved && str_starts_with($key,'school-')) {
                foreach ($existing as $otherKey=>$draft) {
                    if (!str_starts_with($otherKey,'school-')) continue;
                    $old=fa_decode($draft['snapshot']);
                    if (isset($old['from'],$line['from']) && $old['from']<=$line['through'] && $old['through']>=$line['from']) continue 2;
                }
            }
            $draftId=$saved?(int)$value['id']:0;
            $state='Draft';
            if (!$active) $state='Needs plan';
            elseif ($saved && ($charges[$key]??null)!==$line) $state='Plan changed';
            elseif ($saved) $state=$line['on']<=$today?'Ready to issue':'Scheduled';
            if (fb_overlaps($key,$line,$periods[$id]??[])) $state='Already covered';
            $warnings=$state==='Already covered'?[]:fb_joining_warnings($key,$line,$review[$id]??[]);
            $automation=$value['automation']??'';
            $reason=$value['hold_reason']??'';
            $group=match(explode('-',$key)[0]) {
                'school'=>CF_GROUPS['yearly'],'care','day'=>CF_GROUPS['aftercare'],default=>null
            };
            $pending=$group && isset($raised[$id][$group]) && ($line['from']??$line['on'])<=$raised[$id][$group];
            $automatic=!$warnings && !$pending && in_array($state,['Draft','Scheduled','Ready to issue'],true);
            $channels=[];
            foreach (['whatsapp','email'] as $channel) if (($value[$channel]??'')==='waiting') $channels[]=$channel;
            $token=hash_hmac('sha256',fa_json([$today,$id,$key,$record['revision']??0,$draftId,$line,$state,$versions,$automation,$automatic,$channels]),$secret);
            $lines[$id][$token]=compact('key','line','draftId','state','warnings','automatic','automation','reason','channels','pending');
            $added++;
        }
        if (!$added && !$saved) $empty[$id]=$active?'No new charges in range':'Choose a published plan to preview';
    }
    return compact('lines','templates','count','empty');
}

function fb_apply(array $input,array $user,string $today,string $secret): int {
    fa_check($user['role']==='admin' && isset($input['reviewed']) && db()->inTransaction(),'Review the selection as an administrator.');
    $options=fb_options($input,$today);
    $action=$input['batch_action']??'';
    fa_check(in_array($action,$options['mode']==='saved'?['issue','cancel','schedule','pause']:['generate','schedule'],true),'Check the action.');
    $selected=json_decode((string)($input['selection']??''),true,4,JSON_THROW_ON_ERROR);
    fa_check(is_array($selected) && count($selected)>0,'Select invoices first.');
    ksort($selected,SORT_NUMERIC);
    $children=[];
    foreach ($selected as $id=>$tokens) {
        fa_check(is_int($id) && is_array($tokens) && count($tokens)>0,'Select an enrolled child.');
        $child=fa_query("SELECT * FROM students WHERE id=? AND is_active=1 AND enrollment_status='enrolled' FOR UPDATE",[$id])->fetch();
        fa_check((bool)$child,'Enrolment changed. Reload the planner.');
        fa_query('SELECT student_id FROM fee_accounts WHERE student_id=? FOR UPDATE',[$id]);
        $children[$id]=$child;
    }
    $preview=fb_preview($options,$today,$children,$secret);
    $uid=(int)$user['id'];
    $delivery=$action==='schedule'?fd_options($input,$uid):[];
    $total=0;
    foreach ($selected as $id=>$tokens) {
        $toIssue=[];
        foreach (array_unique($tokens) as $token) {
            $entry=$preview['lines'][$id][$token]??null;
            fa_check((bool)$entry,'An invoice or its plan changed. Review the updated schedule.');
            ['line'=>$line,'key'=>$key,'draftId'=>$draftId,'state'=>$state]=$entry;
            if ($action==='schedule') {
                fa_check($entry['automatic'] && $entry['automation']!=='armed','Review the agreement, prior payments and scheduling status first.');
            }
            if (!$draftId) {
                fa_check($state!=='Already covered','This period is already covered.');
                fa_query('INSERT INTO fee_invoice_drafts(student_id,item_key,bill_on,snapshot,created_by) VALUES(?,?,?,?,?)',
                    [$id,$key,$line['on'],fa_json($line),$uid]);
                $draftId=(int)db()->lastInsertId();
            }
            if ($action==='schedule') {
                fd_arm($draftId,$uid,$delivery);
            } elseif ($action==='pause') {
                fa_check($entry['automation']==='armed','Choose an automatic invoice to pause.');
                fd_stop($draftId,'paused');
            } elseif ($action==='cancel') {
                fd_stop($draftId,'cancelled');
                fa_query('UPDATE fee_invoice_drafts SET cancelled_by=?,cancelled_at=NOW(),open_slot=NULL WHERE id=? AND open_slot=1',[$uid,$draftId]);
            } elseif ($action==='issue') {
                fa_check($entry['automation']!=='armed','Pause automatic issuance before manually issuing this invoice.');
                fd_stop($draftId,'manual');
                fa_check($state==='Ready to issue','Only unchanged, due invoices on confirmed plans can be issued.');
                $toIssue[$key]=$line;
            }
            $total++;
        }
        if ($toIssue) fb_issue_selected($id,$uid,$today,$toIssue);
    }
    return $total;
}

function fb_issue_selected(int $id,int $uid,string $today,array $toIssue): void {
    $ledger=fa_ledger($id);
    $a=fa_decode(fa_query('SELECT arrangement FROM fee_accounts WHERE student_id=?',[$id])->fetchColumn());
    $bill=fa_bill($a,$today,$ledger);
    foreach ($toIssue as $key=>$line) {
        $row=$bill['rows'][$key]??null;
        fa_check($row && !$row['issued'] && $row['left']===$line['amount'] && $row['on']===$line['on'],
            'A credit or change needs individual review. Open the child account.');
    }
    // Scope issuance strictly to selected items. Never post other dues or move funds.
    fa_issue($id,$uid,$today,['rows'=>array_intersect_key($bill['rows'],$toIssue),'moves'=>[]],$ledger);
    fa_query('UPDATE fee_accounts SET revision=revision+1 WHERE student_id=?',[$id]);
    fa_event($id,$uid,'issue','Issued '.count($toIssue).' scheduled charge(s) · '.fa_rupees(array_sum(array_column($toIssue,'amount'))));
}
