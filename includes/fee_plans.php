<?php
declare(strict_types=1);

// Published definitions and child snapshots are immutable. An edit appends a revision.
const FP_CYCLES=['once'=>'One-time','monthly'=>'Monthly','quarter'=>'Quarterly','annual'=>'Annual','use'=>'Per use'];
const FP_TYPES=['tuition'=>'Tuition','admission'=>'Admission','kit'=>'Starter kit','renewal'=>'Resource renewal','daycare'=>'Daycare','service'=>'Optional service'];
const FP_SLOTS=['early','mid','full','after','evening'];
const FP_DAYS=['halfDay','fullDay'];

function fp_seed(array $card,string $pack): array {
    $r=$card['rates'];
    $school=$pack==='school';
    $items=[];
    $codes=$school?['quarter','monthly','admission','kit','renewal','ukg','early','mid','full']:['registration','after','evening'];
    foreach (array_merge($codes,FP_DAYS) as $key) {
        $cycle=match($key) {
            'quarter'=>'quarter','admission','registration','kit'=>'once','renewal'=>'annual',
            'halfDay','fullDay'=>'use',default=>'monthly'
        };
        $type=match($key) {
            'quarter','monthly'=>'tuition','registration','admission'=>'admission','kit','renewal'=>$key,
            'ukg'=>'service',default=>'daycare'
        };
        $items[]=['id'=>$key,'label'=>FA_LABELS[$key],'type'=>$type,'cycle'=>$cycle,'amount'=>$r[$key],
            'binding'=>in_array($key,array_merge(FP_DAYS,FP_SLOTS),true)?$key:'',
            'optional'=>$key==='ukg'||$type==='daycare','prorate'=>in_array($cycle,['quarter','monthly'],true),'base'=>null];
    }
    return ['name'=>$card['name'],'programme'=>$school?'Montessori school':'External daycare','pack'=>$pack,
        'items'=>$items,'grace'=>$r['grace'],'late'=>$r['late'],'dueDay'=>1,'lead'=>1];
}

function fp_number($value,int $max=999999,int $min=0): int {
    $n=filter_var($value,FILTER_VALIDATE_INT);
    fa_check($n!==false && $n>=$min && $n<=$max,"Enter a whole number between $min and $max.");
    return $n;
}
function fp_definition(array $in): array {
    $name=fa_text($in,'name',90);
    $programme=fa_text($in,'programme',70);
    $pack=$in['pack']??'';
    fa_check(in_array($pack,['school','external'],true),'Choose a programme type.');
    $grace=fp_number($in['grace']??null,60);
    $late=fp_number($in['late']??null);
    $dueDay=fp_number($in['dueDay']??null,28,1);
    $lead=fp_number($in['lead']??null,30);
    $items=$used=[];
    fa_check(!empty($in['items']) && count($in['items'])<=32,'Include 1 to 32 fee items.');
    foreach ($in['items'] as $row) {
        $id=$row['id']??'';
        fa_check(preg_match('/^[a-zA-Z0-9_]{1,20}$/D',$id) && !isset($used[$id]),'Each fee needs a unique key.');
        $used[$id]=true;
        $label=fa_text($row,'label',70);
        $type=$row['type']??'';
        $cycle=$row['cycle']??'';
        fa_check(isset(FP_TYPES[$type],FP_CYCLES[$cycle]),'Choose a fee type and frequency.');
        $binding=$row['binding']??'';
        $optional=isset($row['optional']);
        $prorate=in_array($cycle,['monthly','quarter'],true) && isset($row['prorate']);
        if ($binding!=='') {
            $allowed=$cycle==='use'?FP_DAYS:($cycle==='monthly'?array_intersect(fa_care_options($pack),FP_SLOTS):[]);
            fa_check($type==='daycare' && in_array($binding,$allowed,true) && !isset($used['slot:'.$binding]),'Choose a unique weekday slot for monthly care or a day booking for per-use care.');
            $used['slot:'.$binding]=true;
            $optional=true;
            $prorate=$cycle==='monthly';
        }
        if ($type==='admission' && $cycle==='once') {
            fa_check(!isset($used['admission:once']),'Use one joining admission fee per plan.');
            $used['admission:once']=true;
        }
        if ($type==='tuition') {
            fa_check(!isset($used['tuition:'.$cycle]),'Use one tuition rate per frequency.');
            $used['tuition:'.$cycle]=true;
        }
        $base=null;
        if ($type==='tuition' && $cycle==='quarter' && isset($row['derived'])) {
            $base=fp_number($row['base']??null,333333);
            $amount=$base*3;
        } else $amount=fp_number($row['amount']??null);
        $items[]=compact('id','label','type','cycle','amount','binding','optional','prorate','base');
    }
    return compact('name','programme','pack','items','grace','late','dueDay','lead');
}

function fp_price(array $item): string {
    return (($item['derived']??($item['base']!==null))?fa_rupees($item['base']*100).' × 3 = ':'').fa_rupees(100*$item['amount']);
}
function fp_rate(array $d): string {
    $main=array_filter($d['items'],fn($i)=>$i['type']==='tuition');
    if (!$main) $main=array_filter($d['items'],fn($i)=>$i['cycle']==='monthly');
    return implode(' · ',array_map(fn($i)=>fp_price($i).' '.strtolower(FP_CYCLES[$i['cycle']]),$main?:array_slice($d['items'],0,1)));
}
function fp_history(): array {
    $out=[];
    foreach (fa_query("SELECT v.*,COALESCE(u.name,'Rate card import') actor, d.version_id AS made_default FROM fee_plan_versions v
          LEFT JOIN users u ON u.id=v.actor_id LEFT JOIN fee_plan_defaults d ON d.version_id=v.id ORDER BY v.id DESC") as $v) {
        $out[$v['plan_id']][]=$v+fa_decode($v['definition']);
    }
    return $out;
}
// The applicable version is determined by the service date, never the edit date.
function fp_available(array $history,string $on): array {
    $result=[];
    foreach ($history as $id=>$versions) {
        if ($versions[0]['state']==='archived') continue;
        foreach ($versions as $v) {
            if ($v['state']==='published' && $v['effective']<=$on) {
                $result[$id]=$v;
                break;
            }
        }
    }
    return $result;
}
function fp_defaults(array $available,string $on): array {
    $out=[];
    foreach (fa_query('SELECT v.plan_id,d.programme FROM fee_plan_defaults d JOIN fee_plan_versions v ON v.id=d.version_id WHERE d.effective<=? ORDER BY d.effective DESC,d.version_id DESC',[$on]) as $d) {
        $id=$d['plan_id'];
        if (($available[$id]['programme']??null)===$d['programme']) $out[$d['programme']]??=$id;
    }
    return $out;
}
function fp_append(int $id,array $d,string $state,string $date,?int $actor,bool $default=false,?string $source=null): int {
    if (!$id) {
        fa_query('INSERT INTO fee_plans(name,rates,created_by) VALUES(?,?,?)',[$d['name'],'{}',$actor??0]);
        $id=(int)db()->lastInsertId();
    }
    fa_query('INSERT INTO fee_plan_versions(plan_id,state,effective,programme,definition,actor_id,source_key) VALUES(?,?,?,?,?,?,?)',
        [$id,$state,$date,$d['programme'],fa_json($d),$actor,$source]);
    $vid=(int)db()->lastInsertId();
    if ($default) fa_query('INSERT INTO fee_plan_defaults VALUES(?,?,?)',[$d['programme'],$date,$vid]);
    return $id;
}
function fp_save(array $in,array $user,string $today): array {
    fa_check($user['role']==='admin','Administrator access required.');
    $id=fp_number($in['plan']??null,PHP_INT_MAX);
    $state=$in['op']??'';
    fa_check(in_array($state,['draft','published','archived'],true),'Unknown action.');
    $date=$in['effective']??'';
    fa_date($date);
    if ($id) {
        fa_query('SELECT id FROM fee_plans WHERE id=? FOR UPDATE',[$id]);
        $latest=fa_query('SELECT * FROM fee_plan_versions WHERE plan_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE',[$id])->fetch();
        fa_check($latest && (int)$latest['id']===(int)$in['last'] && $latest['state']!=='archived','This plan changed. Reload and review it.');
        $published=fa_query("SELECT * FROM fee_plan_versions WHERE plan_id=? AND state='published' ORDER BY id DESC LIMIT 1 FOR UPDATE",[$id])->fetch();
    }
    if ($state==='archived') {
        fa_check(!empty($latest) && isset($in['confirm']),'Confirm the archive.');
        $d=fa_decode($latest['definition']);
        $date=$today;
    } else {
        $d=fp_definition($in);
        if ($state==='published') {
            // A plan name may be reused across programmes, but never within one programme.
            foreach (fp_history() as $otherId=>$versions) {
                if ($id===$otherId || $versions[0]['state']==='archived') continue;
                foreach ($versions as $version) {
                    if ($version['state']!=='published') continue;
                    fa_check($version['programme']!==$d['programme'] || mb_strtolower($version['name'])!==mb_strtolower($d['name']),'Choose a different name for this programme.');
                    break;
                }
            }
        }
        if (!empty($published)) {
            $original=fa_decode($published['definition']);
            fa_check($original['programme']===$d['programme'] && $original['pack']===$d['pack'],'Duplicate the plan to change programme.');
        }
        if ($state==='published') {
            fa_check($date>=max($today,$published['effective']??'') && isset($in['confirm']),'Review the effective date and confirm publication.');
        }
    }
    $id=fp_append($id,$d,$state,$date,(int)$user['id'],$state==='published' && isset($in['default']));
    return ['?view=plans&focus='.$id,'Plan '.$state.'. Existing agreements are unchanged.'];
}

function fp_agreement(array $v,array $input,string $today,bool $switch=false): array {
    $d=fa_decode($v['definition']);
    $start=$input['start'];
    $care=$input['care']??'none';
    $frequency=$input['frequency']??'';
    $selected=$rates=$tuition=[];
    $rates=['grace'=>$d['grace'],'late'=>$d['late']];
    $admission=0;
    $reason='';
    $joining=!$switch && isset($input['joining']);
    foreach ($d['items'] as $i) {
        if ($i['binding']!=='') {
            $rates[$i['binding']]=$i['amount'];
            continue;
        }
        if ($i['type']==='tuition') {
            $tuition[]=$i['cycle'];
            if ($frequency!==$i['cycle']) continue;
            $rates[$frequency]=$i['amount'];
        } elseif ($i['optional'] && !in_array($i['id'],$input['selected']??[],true)) continue;
        if ($joining && $i['type']==='admission' && $i['cycle']==='once' && isset($input['exception'])) {
            $admission=fa_money_input($input,'admission');
            fa_check($admission<=$i['amount']*100,'Check the admission concession.');
            $reason=fa_text($input,'reason',250);
        }
        $selected[]=$i['id'];
    }
    fa_check(!isset($input['exception']) || $reason!=='','Select the admission charge before applying a concession.');
    fa_check(!$tuition || in_array($frequency,$tuition,true),'Choose the tuition frequency.');
    $allowDays=(bool)array_intersect(FP_DAYS,array_keys($rates)) && isset($input['allowDays']);
    $a=compact('start','care','frequency','selected','rates','allowDays','joining','admission','reason')+
        ['versionId'=>(int)$v['id'],'planId'=>(int)$v['plan_id'],'definition'=>$d,'plan'=>$d['name'],'pack'=>$d['pack'],
         'days'=>[],'changes'=>[],'ukg'=>false,'activated'=>$today];
    // Annual tuition begins with its own agreement, independently of admission.
    // Older snapshots retain their billing rules.
    if ($frequency==='annual') $a['annualTuitionStart']=$start;
    fa_check(in_array($care,fp_slots($a),true),'Choose an available care slot.');
    fa_check($selected || $allowDays || $care!=='none','Choose at least one service.');
    return $a;
}

function fp_switch(array $old,array $new,array $ledger,string $today): array {
    $on=$new['start'];
    // Future concessions have a charge identity and must never be silently reassigned.
    foreach ($old['adjustments']??[] as $key=>$adjustment) {
        if (preg_match('/-(\d{4}-\d{2})(?:-\d{2})?$/D',$key,$match))
            fa_check($match[1]<substr($on,0,7),'Choose a date after existing individual adjustments.');
    }
    fa_check($on>max($today,$old['start']) && substr($on,-2)==='01','Choose a future billing boundary after the current plan starts.');
    $before=fa_schedule($old,fa_day($on,'+3 months'));
    foreach ($before as $key=>$row) {
        if ($row['on']<$on && max($row['through'],$row['periodEnd']??'')>=$on) {
            throw new DomainException('This period runs through '.fa_short($row['periodEnd']??$row['through']).'. Choose the following month.');
        }
        if ($row['on']>=$on) fa_check(!isset($ledger[$key]) && !isset($old['adjustments'][$key]),'A charge is already issued or adjusted. Choose a later start.');
    }
    foreach ($ledger as $key=>$entry) fa_check($entry['issue_date']<$on,'Start after all issued charges.');
    foreach (['days','changes'] as $key) foreach (array_keys($old[$key]) as $day) fa_check($day<$on,'Start after existing care changes and bookings.');
    $new['anchor']=$old['anchor']??$old['start'];
    $new['activated']=$old['activated'];
    $new['past']=$old['past']??[];
    foreach (['days','extras','adjustments'] as $key) {
        $new[$key]=$old[$key]??[];
        unset($old[$key]);
    }
    unset($old['past']);
    $new['past'][]=$old+['end'=>$on];
    return $new;
}

// The review token binds the actual options, plan version and account revision.
function fp_review(array $in,int $sid,string $today,?array $record,array $ledger): array {
    $date=$in['start']??'';
    fa_date($date);
    fa_check($date<=fa_day($today,'+1 year'),'Choose a date within one year.');
    $id=(int)($in['planId']??0);
    $plan=fp_available(fp_history(),$date)[$id]??null;
    fa_check($plan && (int)$plan['id']===(int)($in['version']??0),'Plan changed or unavailable. Reload the choices.');
    $switch=!empty($record['active']);
    $a=fp_agreement($plan,$in,$today,$switch);
    if ($switch) $a=fp_switch(fa_decode($record['arrangement']),$a,$ledger,$today);
    else fa_check($date>=fa_day($today,'-1 year') && $date<=fa_day($today,'+1 year'),'Start within one year of today.');
    fa_check(strlen(fa_json($a))<60000,'This account needs an administrator review before adding another plan.');
    start_session_once();
    $_SESSION['fee_review_key']??=bin2hex(random_bytes(32));
    ksort($ledger);
    $token=hash_hmac('sha256',fa_json([$sid,$record['revision']??0,$a,$ledger]),$_SESSION['fee_review_key']);
    return [$a,$token];
}

function fp_assign(array $in,array $user,string $today): array {
    $sid=(int)$in['student_id'];
    $uid=(int)$user['id'];
    $draft=$in['op']==='selection';
    fa_check($draft || ($in['op']==='assign' && $user['role']==='admin'),'Administrator approval required.');
    fa_check((bool)fa_query("SELECT id FROM students WHERE id=? AND is_active=1 AND enrollment_status='enrolled' FOR UPDATE",[$sid])->fetchColumn(),'Choose an enrolled child.');
    $record=fa_query('SELECT * FROM fee_accounts WHERE student_id=? FOR UPDATE',[$sid])->fetch()?:null;
    $active=!empty($record['active']);
    if ($user['role']!=='admin') {
        fa_check(!isset($in['exception']) && (!$record || empty(fa_decode($record['arrangement'])['reason'])),'Administrator access required for concessions.');
    }
    fa_check(!$draft || !$active,'Only an administrator can change this agreement.');
    fa_query('SELECT id FROM fee_plans WHERE id=? FOR UPDATE',[(int)$in['planId']]);
    [$a,$token]=fp_review($in,$sid,$today,$record,fa_ledger($sid));
    fa_check(hash_equals($token,$in['token']??''),'Review the updated bill before confirming.');
    fa_check($draft || (isset($in['reviewed']) && (!fa_legacy($sid)['n'] || isset($in['legacy']))),'Review the charges and separate invoices.');
    fa_query('INSERT INTO fee_accounts(student_id,arrangement,active) VALUES(?,?,?) ON DUPLICATE KEY UPDATE arrangement=VALUES(arrangement), active=VALUES(active), revision=revision+1',[$sid,fa_json($a),(int)!$draft]);
    if (!$draft) {
        fa_query('INSERT INTO fee_plan_assignments(student_id,version_id,effective,snapshot,actor_id) VALUES(?,?,?,?,?)',[$sid,$a['versionId'],$a['start'],fa_json($a),$uid]);
    }
    $description=($draft?'Proposed ':($active?'Scheduled ':'Confirmed ')).$a['plan'].' · v'.$a['versionId'].' from '.fa_short($a['start']);
    fa_event($sid,$uid,$in['op'],$description.($a['reason']?' · '.$a['reason']:''));
    return ['?view='.($draft?'setup':'account').'&student_id='.$sid,$description.'. No invoice issued.'];
}

function fp_changes(array $prior,array $next): string {
    $changes=[];
    foreach (['name'=>'Name','programme'=>'Programme','dueDay'=>'Billing day','grace'=>'Grace days','lead'=>'Booking lead','late'=>'Late fee','effective'=>'Effective'] as $key=>$label) {
        if ($prior[$key]!==$next[$key]) $changes[]=$label.' '.$prior[$key].' → '.$next[$key];
    }
    $old=array_column($prior['items'],null,'id');
    foreach ($next['items'] as $item) {
        $prev=$old[$item['id']]??null;
        if (!$prev) $changes[]='Added '.$item['label'];
        elseif ($prev!=$item) {
            $changes[]=$item['label'].' · '.fp_price($prev).' '.FP_CYCLES[$prev['cycle']].' → '.fp_price($item).' '.FP_CYCLES[$item['cycle']];
        }
        unset($old[$item['id']]);
    }
    foreach ($old as $removed) $changes[]='Removed '.$removed['label'];
    return implode(' · ',$changes)?:'Same rates and rules';
}

// Run in a transaction from the administrator import or the CLI.
function fp_import(?int $admin): void {
    $cards=fa_plans();
    foreach ($cards as $id=>$card) {
        foreach (['school','external'] as $pack) {
            $key="legacy-$id-$pack";
            if (fa_query('SELECT id FROM fee_plan_versions WHERE source_key=?',[$key])->fetchColumn()) continue;
            $d=fp_seed($card,$pack);
            fp_append($id>0 && $pack==='school'?$id:0,$d,'published','2000-01-01',$admin,$id===-1,$key);
        }
    }
}
