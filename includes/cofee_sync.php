<?php
declare(strict_types=1);
require_once __DIR__.'/cofee_collections.php';
require_once __DIR__.'/cofee_links.php';
require_once __DIR__.'/cofee_pending.php';

function cf_json(array $data): string {
    return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
}
function cf_scope(string $branch): string {
    return hash('sha256',cf_normal($branch));
}
function cf_child(string $name): string {
    // The enrolment wizard formats names as "Child - Guardian".
    return cf_normal(preg_split('/\s+[-–—]\s+/u',$name,2)[0]);
}
function cf_local(PDO $db): array {
    $children=[];
    foreach ($db->query('SELECT s.id,s.first_name,s.last_name,s.admission_number,s.is_active,s.enrollment_status,p.phone
        FROM students s LEFT JOIN student_parents p ON p.student_id=s.id ORDER BY s.id,p.id') as $s) {
        $id=(int)$s['id'];
        $children[$id]??=['name'=>trim($s['first_name'].' '.$s['last_name']),
            'admission'=>trim((string)$s['admission_number']),'phones'=>[],
            'active'=>(bool)$s['is_active'] && $s['enrollment_status']==='enrolled'];
        $phone=preg_replace('/\D/','',(string)$s['phone']);
        if (preg_match('/^(?:91)?(\d{10})$/D',$phone,$m)) $children[$id]['phones'][]=$m[1];
    }
    $payments=[];
    // Collect can split a single reference across several local invoices.
    foreach ($db->query("SELECT i.student_id,p.reference_no,p.amount,p.paid_on FROM fee_payments p
        JOIN fee_invoices i ON i.id=p.invoice_id WHERE p.method='cofee' AND p.reference_no IS NOT NULL") as $p) {
        $key=trim($p['reference_no']);
        $payments[$key][$p['student_id']][$p['paid_on']]=($payments[$key][$p['student_id']][$p['paid_on']]??0)+cf_amount((string)$p['amount']);
    }
    return [$children,$payments];
}
function cf_match(array $person,array $children): array {
    $name=cf_child($person['name']);
    $number=cf_normal($person['admission']);
    $sameName=$sameNumber=$samePhone=[];
    foreach ($children as $id=>$child) {
        if (!$child['active']) continue;
        if ($name!=='' && $name===cf_normal($child['name'])) $sameName[]=$id;
        if ($number!=='' && $number===cf_normal($child['admission'])) $sameNumber[]=$id;
        if (strlen($person['phone'])===10 && in_array($person['phone'],$child['phones'],true)) $samePhone[]=$id;
    }
    $possible=array_values(array_unique(array_merge($sameName,$sameNumber,$samePhone)));
    $exact=array_values(array_intersect($sameName,$number!==''?$sameNumber:$samePhone));
    if (count($exact)!==1 || count($sameNumber)>1 || ($samePhone && !in_array($exact[0],$samePhone,true))) {
        return [null,$possible?'Conflicting or insufficient identifiers':'No school match',$possible];
    }
    $id=$exact[0];
    return [$id,$number!==''?'Name and admission number':'Name and parent phone',$possible];
}
function cf_key(array $row): string {
    return hash('sha256',cf_json([cf_normal($row['name']),$row['phone'],cf_normal($row['admission'])]));
}
function cf_person(array $row): array {
    return array_intersect_key($row,array_flip(['name','phone','admission']))+
        ['groups'=>[],'activity'=>[],'issues'=>[],'received'=>0,'due'=>0,'roster'=>false];
}
function cf_collect(array $sets,array $children,array $payments,string $start,string $end,array $reviews=[]): array {
    $people=$rows=$transactions=$invoices=$roster=[];
    $counts=array_fill_keys(array_values(CF_GROUPS),0);
    $inactive=0;
    foreach ($sets['members'] as $r) {
        $group=cf_group($r['group']);
        if (!$group) continue;
        fa_check(is_bool($r['active']??null),'Missing group membership status.');
        $key=cf_key($r);
        fa_check(!isset($roster[$group][$key]) || $roster[$group][$key]['active']===$r['active'],
            'Conflicting active and inactive entries in '.$group.'. Check the group export.');
        $repeated=isset($roster[$group][$key]);
        $roster[$group][$key]=$r;
        if (!$r['active']) {
            if (!$repeated) $inactive++;
            continue;
        }
        if (!$repeated) $counts[$group]++;
        $people[$key]??=cf_person($r);
        $people[$key]['roster']=true;
        $people[$key]['groups'][$group]=true;
        if ($repeated || !empty($r['ambiguous'])) $people[$key]['issues'][]='Repeated roster identity';
    }
    foreach ($counts as $group=>$count) fa_check($count>0,'Missing active members for '.$group.'. Include all three group files.');
    $collections=isset($sets['collections']);
    $unassigned=[];
    $byName=[];
    if ($collections) {
        // Include inactive records when checking for ambiguous names. Never guess
        // a school identity from the report. Only the roster can supply it.
        foreach ($roster as $group=>$members) foreach ($members as $key=>$r) {
            $byName[$group][cf_normal($r['name'])][]=$key;
        }
    }
    foreach (CF_DATE_COLUMNS as $kind=>$_) {
        foreach ($sets[$kind]??[] as $r) {
            $group=cf_group($r['group']);
            if (!$group || (!$collections && str_contains(cf_normal($r['type']),'quick'))) continue;
            $r['group']=$group;
            $key=cf_key($r);
            if ($collections) {
                $keys=$byName[$group][cf_normal($r['name'])]??[];
                if (count($keys)!==1 || !empty($roster[$group][$keys[0]]['ambiguous'])) {
                    $unassigned[$group][$key]=true;
                    continue;
                }
                $key=$keys[0];
            } elseif (!isset($roster[$group][$key])) {
                // Inactive members still disambiguate siblings but cannot receive rows.
                $possible=[];
                foreach ($roster[$group] as $k=>$p) {
                    if (cf_child($r['name'])!==cf_child($p['name']) || !$r['name']) continue;
                    $shared=false;
                    foreach (['phone','admission'] as $field) {
                        if (!$p[$field] || !$r[$field]) continue;
                        if (cf_normal($p[$field])!==cf_normal($r[$field])) continue 2;
                        if ($field==='admission' || strlen($p[$field])===10) $shared=true;
                    }
                    if ($shared) $possible[]=$k;
                }
                if (count($possible)!==1) {
                    $unassigned[$group][$key]=true;
                    continue;
                }
                $key=$possible[0];
            }
            if (!$roster[$group][$key]['active']) continue;
            $hash=hash('sha256',cf_json($r));
            $rows[$hash]??=$r+['person'=>$key,'sources'=>[],'issues'=>[]];
            $rows[$hash]['sources'][$kind]=($rows[$hash]['sources'][$kind]??0)+1;
            if ($r['tx']!=='') $transactions[$r['tx']][$hash]=true;
            if ($r['invoice']!=='') $invoices[$r['invoice']][$hash]=true;
        }
    }
    $linked=[];
    foreach ($people as $key=>&$person) {
        [$id,$reason,$possible]=cf_match($person,$children);
        if (isset($reviews[$key])) {
            $link=$reviews[$key];
            fa_check(!$id || $id===$link['student'],'An exact match conflicts with the review.');
            $id=$link['student'];
            $reason=$link['basis']==='phone'?'Reviewed parent phone':'Confirmed by administrator';
        }
        if (!isset($reviews[$key]) && $id && $person['phone']!=='' && $children[$id]['phones'] &&
            !in_array($person['phone'],$children[$id]['phones'],true)) $person['issues'][]='Check parent phone';
        if ($id===null) $person['issues'][]=$reason;
        else $linked[$id][]=$key;
        $person+=['student'=>$id,'reason'=>$reason,'possible'=>$possible];
    }
    unset($person);
    foreach ($linked as $id=>$keys) {
        if (!cf_check_aliases($keys,$people,$reviews) && count($keys)>1) foreach ($keys as $k) $people[$k]['issues'][]='Several CoFee identities for one child';
        foreach ($keys as $k) if ($people[$k]['issues']) $people[$k]['student']=null;
    }
    $stats=['active_groups'=>$counts,'inactive'=>$inactive,'unassigned'=>array_sum(array_map('count',$unassigned)),
        'members'=>count($people),'roster_rows'=>array_sum($counts),'matched'=>0,'review'=>0,
        'invoices'=>count($invoices),'transactions'=>count($transactions),'received'=>0,'due'=>0,
        'by_link'=>0,'missing_views'=>0,'local_confirmed'=>0,'unrecorded'=>0,'flagged_rows'=>0,'rows'=>count($rows)];
    $groups=[];
    foreach ($rows as $hash=>&$row) {
        $key=$row['person'];
        $p=&$people[$key];
        $tx=$row['tx'];
        $label=$row['group']?:($row['type']?:'No group');
        $groups[$label]??=['people'=>[],'received'=>0,'due'=>0];
        $groups[$label]['people'][$key]=true;
        $p['activity'][$label]=true;
        $status=cf_normal($row['status']);
        $row['reconciliation']='—';
        foreach ($collections?[]:CF_DATE_COLUMNS as $kind=>$_) {
            if ($row[$kind]>=$start && $row[$kind]<=$end && !isset($row['sources'][$kind])) {
                $row['issues'][]='Missing from '.CF_FILES[$kind];
                $stats['missing_views']++;
            }
        }
        if (max($row['sources'])>1) $row['issues'][]='Repeated source row';
        if (!$row['invoice'] && !str_contains(cf_normal($row['type']),'quick')) $row['issues'][]='Missing invoice ID';
        if (in_array($status,['refunded','reversed','chargeback','partially refunded','cancelled','canceled','failed','waived'],true)) {
            $row['issues'][]='Review '.$status;
        } elseif (!in_array($status,['paid','partially paid','partial','success','successful','settled','pending','unpaid','overdue'],true)) {
            $row['issues'][]='Unknown status';
        }
        $verified=$tx!=='' && count($transactions[$tx])===1 && $row['amount']>0 && $row['paid'] && $row['paid']<=$end &&
            in_array($status,['paid','partially paid','partial','success','successful','settled'],true);
        if (isset($row['sources']['generated']) && $verified) $stats['by_link']+=$row['amount'];
        if (isset($row['sources']['paid'])) {
            if (!$verified) {
                $row['issues'][]='Unverified payment or conflicting transaction ID';
            } else {
                $value=$row['amount'];
                $p['received']+=$value;
                $groups[$label]['received']+=$value;
                $stats['received']+=$value;
                $local=$payments[$tx]??[];
                if (!$local) {
                    $row['reconciliation']='No local reference';
                    $stats['unrecorded']++;
                } elseif ($p['student'] && count($local)===1 && ($local[$p['student']]??[])===[$row['paid']=>$value]) {
                    $row['reconciliation']='Matched receipt';
                    $stats['local_confirmed']++;
                } else {
                    $row['issues'][]='Local receipt conflict';
                    $row['reconciliation']='Check receipt';
                }
            }
        } elseif ($row['amount']>0 && !$row['paid']) $row['issues'][]='Missing payment date';
        unset($p);
    }
    unset($row);
    foreach ($invoices as $keys) {
        $checks=[];
        foreach ($keys as $hash=>$_) {
            $r=$rows[$hash];
            $checks[cf_json([$r['person'],$r['group'],$r['due'],$r['total'],$r['balance']])]=true;
        }
        if (count($checks)>1) {
            foreach ($keys as $hash=>$_) $rows[$hash]['issues'][]='Inconsistent invoice details';
            continue;
        }
        $hash=array_key_first($keys);
        $r=$rows[$hash];
        if (!isset($r['sources']['due'])) continue;
        if ($r['balance']===null || $r['balance']<0 || $r['total']===null || $r['balance']>$r['total']
            || ($r['balance']>0 && !in_array(cf_normal($r['status']),['partial','partially paid','pending','overdue','unpaid'],true))) {
            $rows[$hash]['issues'][]='Check remaining amount';
            continue;
        }
        $stats['due']+=$r['balance'];
        $people[$r['person']]['due']+=$r['balance'];
        $groups[$r['group']?:($r['type']?:'No group')]['due']+=$r['balance'];
    }
    $schoolOnly=$children;
    foreach ($people as &$p) {
        $stats[$p['student']?'matched':'review']++;
        if ($p['student']) unset($schoolOnly[$p['student']]);
        ksort($p['groups']); ksort($p['activity']);
        $p['groups']=array_keys($p['groups']);
        $p['activity']=array_keys($p['activity']);
        unset($p['phone']);
    }
    unset($p);
    foreach ($groups as &$group) $group['people']=count($group['people']);
    unset($group);
    foreach ($rows as &$row) {
        if ($row['issues']) $stats['flagged_rows']++;
        unset($row['phone'],$row['name'],$row['admission']);
    }
    unset($row);
    $schoolOnly=array_keys(array_filter($schoolOnly,static fn($s)=>$s['active']));
    $stats['school_only']=count($schoolOnly);
    if ($collections) {
        $stats['collections']=$sets['collections'];
        $stats['due']=null;
        $stats['by_link']=null;
        foreach ($people as &$member) $member['due']=null;
        unset($member);
        foreach ($groups as &$g) $g['due']=null;
        unset($g);
    }
    ksort($people); ksort($rows); ksort($groups);
    $report=compact('stats','people','rows','groups','schoolOnly','start','end');
    if ($collections && isset($sets['unpaidRequests'])) {
        $report['unpaidRequests']=[];
        foreach ($sets['unpaidRequests'] as $notice) {
            $group=$notice['group'];
            $keys=$byName[$group][cf_normal($notice['name'])]??[];
            if (count($keys)!==1) continue;
            $key=$keys[0];
            $member=$roster[$group][$key];
            if (!$member['active'] || !empty($member['ambiguous']) || empty($people[$key]['student'])) continue;
            $report['unpaidRequests'][$key][$group][]=['tx'=>$notice['tx'],'notes'=>$notice['notes']];
        }
        ksort($report['unpaidRequests']);
    }
    return $report;
}

function cf_previous(PDO $db,string $branch,string $start,?int $id=null): ?array {
    $query=$db->prepare('SELECT * FROM fee_cofee_runs WHERE branch_key=? AND fy_start=?'.
        ($id===null?'':' AND id=?').' ORDER BY id DESC LIMIT 1');
    $args=[cf_scope($branch),$start];
    if ($id!==null) $args[]=$id;
    $query->execute($args);
    $result=$query->fetch();
    if (!$result) return null;
    return json_decode($result['snapshot'],true,32,JSON_THROW_ON_ERROR)+
        ['id'=>(int)$result['id'],'digest'=>$result['digest'],'created'=>$result['created_at']];
}
function cf_coverage(array $report,?array $before,array $members=[]): array {
    $issues=[];
    if ($report['stats']['missing_views']) $issues[]='Some rows are missing from a required date filter. Refresh all four exports together.';
    if (!$before) return $issues;
    if ($before['end']>$report['end']) $issues[]='A newer report already exists.';
    // Earlier branch-wide comparisons have a different scope. Preserve their history.
    if (array_keys($before['stats']['active_groups']??[])!==array_values(CF_GROUPS)) return $issues;
    $inactive=[];
    foreach ($members as $r) {
        if ($r['active']===false) $inactive[cf_key($r)][cf_group($r['group'])]=true;
    }
    $missing=0;
    foreach ($before['people'] as $key=>$p) {
        $now=$report['people'][$key]['groups']??[];
        $missing+=count(array_diff($p['groups'],$now,array_keys($inactive[$key]??[])));
    }
    if ($missing) $issues[]=$missing.' active memberships missing or changed. Export all members with Status to verify deactivations.';
    $prior=array_filter($before['rows'],static fn($r)=>!isset($inactive[$r['person']][$r['group']]));
    if (isset($report['stats']['collections'])) {
        $previous=array_column($prior,null,'tx');
        foreach ($report['rows'] as $row) {
            $old=$previous[$row['tx']]??null;
            if (!$old) continue;
            foreach (['items','amount','invoice','group','person','paid'] as $key) {
                if ($row[$key]!==$old[$key]) {
                    $issues[]='A previous payment changed. Check its items, group, member and payment date.';
                    break 2;
                }
            }
        }
    }
    foreach (['invoice','tx'] as $field) {
        $old=array_unique(array_column($prior,$field));
        $missing=array_diff($old,array_column($report['rows'],$field),['']);
        if ($missing) $issues[]=count($missing).' previously seen '.($field==='tx'?'transactions':'invoices').' missing.';
    }
    return $issues;
}
function cf_sync(PDO $db,array $paths,string $branch,string $end,bool $apply=false,?int $actor=null,array $checks=[]): array {
    $start=cf_start($end);
    fa_check($end<=date('Y-m-d'),'Choose a date no later than today.');
    fa_check(trim($branch)!=='' && mb_strlen($branch)<=150,'Check the branch name.');
    $sets=[];
    $collections=isset($paths['collections']);
    if ($collections) {
        fa_check(isset($paths['members']) && count($paths)===2,'Choose a roster and one collections report.');
        $sets=cf_collections($paths['collections'],$start,$end);
        $sets['members']=cf_read_rosters($paths['members'],$start,$end,$branch);
    }
    foreach ($collections?[]:CF_FILES as $kind=>$label) {
        fa_check(isset($paths[$kind]),'Missing report · '.$label);
        try {
            $sets[$kind]=$kind==='members'
                ?cf_read_rosters($paths[$kind],$start,$end,$branch)
                :cf_read($paths[$kind],$kind,$start,$end,$branch);
        } catch (DomainException $e) {
            throw new DomainException($label.' · '.$e->getMessage());
        }
    }
    fa_check($sets['paid'] || $sets['due'] || $sets['generated'] || $sets['settled'],'No collection records.');
    $scope=$collections?cf_collection_scope($branch):$branch;
    return cf_run_transaction($db,$scope,$apply,static function() use ($db,$scope,$start,$end,$sets,$collections,$checks,$actor,$branch,$apply) {
        [$children,$payments]=cf_local($db);
        $before=cf_previous($db,$scope,$start);
        $reviews=cf_reviews($sets['members'],$children,$before['reviews']??[],
            $collections && $actor && !empty($checks['reviewed']));
        $result=cf_collect($sets,$children,$payments,$start,$end,$reviews);
        if ($collections) {
            cf_add_schedules($result,$sets['members'],$before);
            cf_family_notes($result,$sets['members'],$children,$before,$actor && !empty($checks['reviewed']));
        }
        if ($reviews) $result['reviews']=$reviews;
        fa_check((bool)$result['rows'],'No collection records matched active members in the selected groups. Check the exports.');
        $result['branch']=trim($branch);
        if ($collections) cf_restore_periods($result,$before);
        $json=cf_json($result);
        fa_check(strlen($json)<12000000,'Report exceeds the snapshot limit.');
        $digest=hash('sha256',$json);
        $result['blocks']=cf_coverage($result,$before,$sets['members']);
        unset($sets);
        unset($checks['reviewed']);
        foreach ($checks as $field=>$expected) {
            $label=['members'=>'roster size','received'=>'paid date','by_link'=>'link generated date'][$field];
            if ($result['stats'][$field]!==$expected) $result['blocks'][]='Control total mismatch · '.$label;
        }
        $result['action']='Preview';
        if (!$result['blocks'] && $before && $before['digest']===$digest) {
            $result['action']='Already synced';
            $result['id']=$before['id'];
        } elseif ($apply && !$result['blocks']) {
            $q=$db->prepare('SELECT id FROM fee_cofee_runs WHERE branch_key=? AND fy_start=? AND as_of=? AND digest=?');
            $q->execute([cf_scope($scope),$start,$end,$digest]);
            fa_check(!$q->fetchColumn(),'This older revision has already been superseded.');
            $insert=$db->prepare('INSERT INTO fee_cofee_runs(branch_key,fy_start,as_of,digest,actor_id,summary,snapshot) VALUES (?,?,?,?,?,?,?)');
            $insert->execute([cf_scope($scope),$start,$end,$digest,$actor,cf_json($result['stats']),$json]);
            $result['id']=(int)$db->lastInsertId();
            $result['action']='Saved';
        }
        return $result;
    });
}

function cf_run_transaction(PDO $db,string $scope,bool $apply,callable $operation): array {
    $lock='cofee_'.substr(cf_scope($scope),0,48);
    $mysql=$apply && $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    if ($mysql) fa_check((int)$db->query("SELECT GET_LOCK('$lock', 0)")->fetchColumn()===1,'Sync already running.');
    try {
        $db->beginTransaction();
        $result=$operation();
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        if ($mysql) $db->query("SELECT RELEASE_LOCK('$lock')");
    }
}
