<?php
declare(strict_types=1);

// A review belongs to one CoFee identity (full label, phone and admission
// number) in the current branch, report type and financial year. Never link
// siblings by a shared number, or use a contact as the child identifier.
function cf_reviews(array $members,array $school,array $prior,bool $allow): array {
    $byName=$byPhone=$reviews=$specified=[];
    foreach ($school as $id=>$child) {
        if (!$child['active']) continue;
        $byName[cf_normal($child['name'])][]=$id;
        foreach ($child['phones'] as $phone) $byPhone[$phone][$id]=true;
    }
    foreach ($members as $row) {
        if (!$row['active']) continue;
        $key=cf_key($row);
        $name=cf_normal($row['review_child']??'');
        $basis=cf_normal($row['review_basis']??'');
        $old=$prior[$key]??null;
        if ($name!=='' || $basis!=='') {
            fa_check($allow,'Enable reviewed links to import the review columns.');
            fa_check(in_array($basis,['phone','confirmed'],true) && count($byName[$name]??[])===1,
                'Use phone or confirmed and a unique, enrolled school name for '.$row['name'].'.');
            $link=['student'=>$byName[$name][0],'basis'=>$basis];
            fa_check(!$old || $old['student']===$link['student'],'A previous link points to another child. Review '.$row['name'].'.');
        } else $link=$old;
        if (array_key_exists($key,$specified)) {
            fa_check($specified[$key]===$link,'Use the same review on all memberships for '.$row['name'].'.');
        }
        $specified[$key]=$link;
        if (!$link) continue;
        $id=$link['student'];
        $child=$school[$id]??null;
        fa_check($child && $child['active'],'The reviewed child is no longer enrolled. Check '.$row['name'].'.');
        $phoneIds=array_keys($byPhone[$row['phone']]??[]);
        if ($link['basis']==='phone') {
            fa_check(strlen($row['phone'])===10 && $phoneIds===[$id],
                'The parent phone must match only the selected child. Check '.$row['name'].'.');
        }
        fa_check(!$phoneIds || in_array($id,$phoneIds,true),'Phone points to another child for '.$row['name'].'.');
        fa_check(!$row['admission'] || cf_normal($row['admission'])===cf_normal($child['admission']),
            'Admission number conflicts for '.$row['name'].'.');
        $same=$byName[cf_child($row['name'])]??[];
        fa_check(!$same || in_array($id,$same,true),'Child name conflicts for '.$row['name'].'.');
        $reviews[$key]=$link;
    }
    ksort($reviews);
    return $reviews;
}

// A parent may use different labels for different groups. One child must
// never acquire two members in the same group through a reviewed link.
function cf_check_aliases(array $keys,array $people,array $reviews): bool {
    if (!array_intersect_key($reviews,array_flip($keys))) return false;
    $seen=[];
    foreach ($keys as $key) {
        $person=$people[$key];
        fa_check(!$person['issues'] && $person['roster'],'Resolve repeated or conflicting members before linking.');
        foreach ($person['groups'] as $group=>$_) {
            fa_check(!isset($seen[$group]),'Two members would link to one child in '.$group.'. Check the roster.');
            $seen[$group]=true;
        }
    }
    return true;
}

// Aggregate labels within one snapshot only. Never add the same receipts
// across imports, or combine these amounts with the school ledger.
function cf_by_student(array $report): array {
    $out=[];
    foreach ($report['people'] as $key=>$p) {
        $id=$p['student'];
        if (!$id) continue;
        $out[$id]??=['received'=>0,'labels'=>[],'groups'=>[],'payments'=>0,'latest'=>null,'reviewed'=>false];
        $out[$id]['received']+=$p['received'];
        $out[$id]['labels'][]=$p['name'];
        $out[$id]['reviewed']=$out[$id]['reviewed'] || isset($report['reviews'][$key]);
        foreach ($p['groups'] as $g) $out[$id]['groups'][$g]=0;
    }
    foreach ($report['rows'] as $row) {
        $id=$report['people'][$row['person']]['student'];
        if (!$id || !isset($row['sources']['paid']) || $row['amount']<=0 ||
            in_array('Unverified payment or conflicting transaction ID',$row['issues'],true)) continue;
        $out[$id]['payments']++;
        $out[$id]['latest']=max($out[$id]['latest'],$row['paid']);
        $out[$id]['groups'][$row['group']]=($out[$id]['groups'][$row['group']]??0)+$row['amount'];
    }
    return $out;
}
