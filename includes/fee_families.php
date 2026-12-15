<?php
declare(strict_types=1);
require_once __DIR__.'/cofee_sync.php';
require_once __DIR__.'/fee_summary.php';

// A payer is a reporting group only. A contact number alone is never a link.
// CoFee drops phone numbers after matching, retaining the hashed identity.
function fi_payers(array $report,array $phones): array {
    $payers=[];
    foreach ($report['people']??[] as $key=>$person) {
        $id=$person['student'];
        if (!$id || ($report['reviews'][$key]['basis']??'')!=='confirmed' ||
            !in_array(CF_GROUPS['yearly'],$person['groups'],true) ||
            !preg_match('/\s+[-–—]\s+(.+)$/u',$person['name'],$parts)) continue;
        foreach ($phones[$id]??[] as $phone) {
            if (cf_key($person+['phone'=>$phone])===$key) {
                $payers[$id]='payer:'.hash('sha256',$phone.'|'.cf_normal($parts[1]));
                break;
            }
        }
    }
    return $payers;
}

function fi_stamp(array $row): string {
    return hash('sha256',cf_json([$row['tx'],$row['person'],$row['childId'],$row['group'],$row['paid'],$row['invoice'],$row['amount']]));
}

function fi_state(PDO $db,string $scope,array $children,?array $report): array {
    $records=$db->prepare('SELECT id,kind,payload FROM fee_family_events WHERE branch_key=? ORDER BY id');
    $records->execute([cf_scope($scope)]);
    $revision=0;
    $links=$splits=$crm=$phones=[];
    foreach ($records as $event) {
        $revision=(int)$event['id'];
        $data=fa_decode($event['payload']);
        if ($event['kind']==='split') $splits[$data['stamp']]=$data['shares'];
        else foreach ($data['ids'] as $id) $links[$id]='manual:'.$revision;
    }
    foreach ($db->query('SELECT promoted_student_id,MIN(family_id) AS family_id FROM inquiry_children
        WHERE promoted_student_id IS NOT NULL GROUP BY promoted_student_id HAVING COUNT(DISTINCT family_id)=1') as $row) {
        if (isset($children[$row['promoted_student_id']])) $crm[$row['promoted_student_id']]='admission:'.$row['family_id'];
    }
    foreach ($db->query('SELECT student_id,phone FROM student_parents') as $row) {
        if (isset($children[$row['student_id']]) && preg_match('/^(?:91)?(\d{10})$/D',preg_replace('/\D/','',(string)$row['phone']),$m))
            $phones[$row['student_id']][$m[1]]=$m[1];
    }
    $review=$report?cf_family_review($report,$children):[];
    $payers=fi_payers($report??[],$phones);
    $keys=[];
    foreach ($children as $id=>$child) {
        $keys[$id]=$links[$id]??$crm[$id]??$payers[$id]??'child:'.$id;
    }
    // Keep established admission families together. Allow singleton CRM entries
    // to appear together under a separately verified shared payer.
    $counts=array_count_values($keys);
    foreach ($payers as $id=>$payer) {
        if (isset($keys[$id]) && !isset($links[$id]) && $counts[$keys[$id]]===1) $keys[$id]=$payer;
    }
    foreach ($review as $id=>$pair) $keys[$id]='shared:'.$pair['owner'];
    $members=[];
    foreach ($keys as $id=>$key) $members[$key][]=$id;
    ksort($keys);
    $token=hash('sha256',cf_json([$scope,$revision,$report['id']??0,$keys]));
    return compact('members','keys','review','splits','revision','token');
}

function fi_families(array $state,array $rows,array $requests,array $positions): array {
    $groups=[];
    foreach ($state['members'] as $key=>$ids) {
        $local=array_intersect_key($positions,array_flip($ids));
        $groups[$key]=['ids'=>$ids,'paid'=>0,'pending'=>0,'shares'=>array_fill_keys($ids,0),
            'due'=>$local?array_sum(array_column($local,'due')):null,'requests'=>[],'rows'=>[]];
        foreach ($requests as $date=>$amounts) {
            $amount=array_sum(array_intersect_key($amounts,array_flip($ids)));
            if ($amount) $groups[$key]['requests'][$date]=$amount;
        }
    }
    foreach ($rows as $row) {
        $id=$row['childId'];
        if (!isset($state['keys'][$id])) continue;
        $group=&$groups[$state['keys'][$id]];
        $group['paid']+=$row['amount'];
        $shared=($state['review'][$id]['owner']??null)===$id && $row['group']===CF_GROUPS['aftercare'];
        $shares=$shared?($state['splits'][fi_stamp($row)]??[]):[$id=>$row['amount']];
        if (array_sum($shares)!==$row['amount'] || array_diff_key($shares,$group['shares']) ||
            ($shared && array_diff_key($group['shares'],$shares))) {
            $shares=[];
            $group['pending']+=$row['amount'];
        }
        foreach ($shares as $child=>$value) $group['shares'][$child]+=$value;
        $group['rows'][]=$row+compact('shared','shares');
        unset($group);
    }
    return $groups;
}

// The caller checks admin access and CSRF. Re-read the source under the sync
// lock and reject a stale form even if the receipt amount stayed the same.
function fi_save(PDO $db,string $scope,string $today,int $actor,array $children,array $input): void {
    cf_run_transaction($db,$scope,true,static function() use($db,$scope,$today,$actor,$children,$input): array {
        $report=cf_previous($db,$scope,cf_start($today));
        $state=fi_state($db,$scope,$children,$report);
        $id=(int)($input['family']??0);
        fa_check($actor>0 && isset($state['keys'][$id]) && hash_equals($state['token'],$input['version']??''),
            'The family or payment data changed. Reload and review the statement.');
        $ids=$state['members'][$state['keys'][$id]];
        $kind=$input['action']??'';
        if ($kind==='split') {
            fa_check(isset($state['review'][$id]) && count($ids)===2,'Check the shared payer and sibling.');
            $match=null;
            foreach (cf_fee_activity($report??['rows'=>[]],$children)['rows'] as $row) {
                $owner=$row['childId'];
                if ($row['group']===CF_GROUPS['aftercare'] && in_array($owner,$ids,true) &&
                    ($state['review'][$owner]['owner']??null)===$owner && fi_stamp($row)===($input['stamp']??'')) $match=$row;
            }
            fa_check($match!==null,'Choose a shared Aftercare payment.');
            $shares=$input['shares']??[];
            fa_check(is_array($shares) && count($shares)===count($ids) && !array_diff($ids,array_keys($shares)),
                'Enter an amount for each sibling.');
            $shares=array_map('fa_amount',$shares);
            fa_check(array_sum($shares)===$match['amount'],'The shares must add up to '.fa_rupees($match['amount']).'.');
            $data=['stamp'=>fi_stamp($match),'shares'=>$shares];
        } else {
            $other=(int)($input['other']??0);
            fa_check(!isset($state['review'][$id]) && isset($children[$other]),'Choose an enrolled child.');
            if ($kind==='join') {
                fa_check(!in_array($other,$ids,true) && count($state['members'][$state['keys'][$other]])===1,
                    'Choose a child who is not already grouped.');
                $ids[]=$other;
            } else {
                fa_check($kind==='detach' && count($ids)>1 && in_array($other,$ids,true),'Choose a member of this family.');
                $ids=[$other];
            }
            $data=['ids'=>$ids];
        }
        $db->prepare('INSERT INTO fee_family_events(branch_key,prior_id,actor_id,kind,payload) VALUES(?,?,?,?,?)')
            ->execute([cf_scope($scope),$state['revision'],$actor,$kind,cf_json($data)]);
        return [];
    });
}
