<?php
declare(strict_types=1);

require_once __DIR__.'/cofee_api.php';
require_once __DIR__.'/cofee_sync.php';

// This is a current roster preview. It never supplies payment or invoice data.
function cf_live_members(string $branchId,callable $getPage): array {
    $members=[];
    $expected=null;
    $identities=$roster=[];
    for ($page=0;$page<30;$page++) {
        $res=$getPage($page);
        fa_check($res['ok']??false,in_array($res['status']??0,[401,403],true)
            ?'CoFee authorisation needs attention. Use the three group exports instead.'
            :'Could not retrieve all members. Use the three group exports instead.');
        $payload=$res['data']??null;
        $rows=$payload['data']??null;
        fa_check(is_array($rows) && array_is_list($rows),'Unexpected CoFee member response. Use the three group exports instead.');
        $total=$payload['total']??$payload['total_count']??null;
        if ($total!==null) {
            fa_check(ctype_digit((string)$total) && ($expected===null || $expected===(int)$total),'Member count changed. Retry the preview.');
            $expected=(int)$total;
        }
        foreach ($rows as $m) {
            $id=trim((string)($m['id']??''));
            $name=trim((string)($m['name']??''));
            fa_check($id!=='' && $name!=='' && !isset($members[$id]),'Incomplete or repeated CoFee page. Use the three group exports instead.');
            fa_check(($m['branch_id']??$branchId)===$branchId,'Member belongs to another branch.');
            $phone=preg_replace('/\D/','',(string)($m['mobile']??''));
            if (strlen($phone)===12 && str_starts_with($phone,'91')) $phone=substr($phone,2);
            $members[$id]=true;
            $row=['name'=>$name,'phone'=>$phone,'admission'=>cf_blank((string)($m['admission_number']??$m['admission_no']??''))];
            foreach (is_array($m['groups']??null)?$m['groups']:[] as $g) {
                $label=is_array($g)?($g['name']??''):$g;
                if (!is_string($label) || !($group=cf_group($label))) continue;
                // A group's own status or a branch-level flag cannot confirm membership.
                $flags=[];
                foreach (['membership_status','member_status','is_member_active'] as $field) {
                    if (is_array($g) && array_key_exists($field,$g)) $flags[]=cf_membership_status($g[$field]);
                }
                fa_check($flags && count(array_unique($flags))===1,'CoFee did not confirm group membership status. Use the three group exports.');
                $identity=cf_key($row);
                $identities[$identity][$id]=true;
                $roster[]=$row+['group'=>$group,'active'=>$flags[0]];
            }
        }
        if (!$rows || $expected===count($members)) {
            fa_check($members && ($expected===null || $expected===count($members)),'Empty or incomplete CoFee roster. Use the three group exports instead.');
            foreach ($roster as &$row) {
                if (count($identities[cf_key($row)])>1) $row['ambiguous']=true;
            }
            unset($row);
            return $roster;
        }
    }
    throw new DomainException('Too many pages. Use the three group exports instead.');
}

function cf_fetch_members(): array {
    fa_check(cofee_is_configured(),'No saved CoFee connection. Choose the three group exports.');
    $config=cofee_config();
    foreach (['org_id','branch_id'] as $key) {
        fa_check((bool)preg_match('/^[a-zA-Z0-9_-]+$/D',$config[$key]),'Check the CoFee organisation and branch settings.');
    }
    return cf_live_members($config['branch_id'],static fn(int $page)=>
        cofee_request('GET',cofee_branch_path().'/members?search=&page='.$page.'&limit=100'));
}
