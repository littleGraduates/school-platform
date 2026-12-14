<?php
declare(strict_types=1);

require_once __DIR__.'/cofee_api.php';
require_once __DIR__.'/cofee_sync.php';

// This is a current roster preview. It never supplies payment or invoice data.
function cf_live_members(string $branchId,callable $getPage): array {
    $members=[];
    $expected=null;
    $identities=[];
    for ($page=0;$page<30;$page++) {
        $res=$getPage($page);
        fa_check($res['ok']??false,in_array($res['status']??0,[401,403],true)
            ?'CoFee authorisation needs attention. Use Members List instead.'
            :'Could not retrieve all members. Use Members List instead.');
        $payload=$res['data']??null;
        $rows=$payload['data']??null;
        fa_check(is_array($rows) && array_is_list($rows),'Unexpected CoFee member response. Use Members List instead.');
        $total=$payload['total']??$payload['total_count']??null;
        if ($total!==null) {
            fa_check(ctype_digit((string)$total) && ($expected===null || $expected===(int)$total),'Member count changed. Retry the preview.');
            $expected=(int)$total;
        }
        foreach ($rows as $m) {
            $id=trim((string)($m['id']??''));
            $name=trim((string)($m['name']??''));
            fa_check($id!=='' && $name!=='' && !isset($members[$id]),'Incomplete or repeated CoFee page. Use Members List instead.');
            fa_check(($m['branch_id']??$branchId)===$branchId,'Member belongs to another branch.');
            $phone=preg_replace('/\D/','',(string)($m['mobile']??''));
            if (strlen($phone)===12 && str_starts_with($phone,'91')) $phone=substr($phone,2);
            $groups=[];
            foreach (is_array($m['groups']??null)?$m['groups']:[] as $g) {
                $label=is_array($g)?($g['name']??''):$g;
                if (is_string($label) && trim($label)!=='') $groups[]=trim($label);
            }
            $row=['name'=>$name,'phone'=>$phone,'admission'=>cf_blank((string)($m['admission_number']??$m['admission_no']??'')),
                'group'=>implode('|',$groups)];
            $identity=cf_key($row);
            if (isset($identities[$identity])) {
                $row['ambiguous']=true;
                $members[$identities[$identity]]['ambiguous']=true;
            }
            $identities[$identity]=$id;
            $members[$id]=$row;
        }
        if (!$rows || $expected===count($members)) {
            fa_check($members && ($expected===null || $expected===count($members)),'Empty or incomplete CoFee roster. Use Members List instead.');
            return array_values($members);
        }
    }
    throw new DomainException('Too many pages. Use Members List instead.');
}

function cf_fetch_members(): array {
    fa_check(cofee_is_configured(),'No saved CoFee connection. Choose a Members List export.');
    $config=cofee_config();
    foreach (['org_id','branch_id'] as $key) {
        fa_check((bool)preg_match('/^[a-zA-Z0-9_-]+$/D',$config[$key]),'Check the CoFee organisation and branch settings.');
    }
    return cf_live_members($config['branch_id'],static fn(int $page)=>
        cofee_request('GET',cofee_branch_path().'/members?search=&page='.$page.'&limit=100'));
}
