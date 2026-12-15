<?php
declare(strict_types=1);
require_once __DIR__.'/fee_schedule.php';
require_once __DIR__.'/xlsx.php';
require_once __DIR__.'/cofee_schedule.php';

// Use the ungrouped Collection Report. A payment, invoice and settlement
// can fall into three different financial years.
const CF_FILES = ['members'=>'Group member lists','paid'=>'Paid Date','due'=>'Due Date',
    'generated'=>'Payment Link Generated Date','settled'=>'Settled Date'];
const CF_DATE_COLUMNS = ['paid'=>'paid on','due'=>'due on','generated'=>'payment link generated date','settled'=>'settled on'];

function cf_start(string $asOf): string {
    $day=fa_date($asOf);
    return ((int)$day->format('Y')-($day->format('m')<'04'?1:0)).'-04-01';
}
function cf_normal(string $value): string {
    return mb_strtolower(trim(preg_replace('/\s+/u',' ',$value)));
}
// Only a per-group membership can establish eligibility for these reports.
const CF_GROUPS = [
    'yearly'=>'Yearly 2026–2027',
    'aftercare'=>'Aftercare 26–27',
    'joining'=>'Joining Group 2026–27',
];
function cf_group(string $label): ?string {
    $normal=static fn(string $s)=>preg_replace('/\s*[-‐‑‒–—−]\s*/u','-',cf_normal($s));
    foreach (CF_GROUPS as $group) if ($normal($label)===$normal($group)) return $group;
    return null;
}

function cf_membership_status(mixed $status): bool {
    if (is_bool($status)) return $status;
    return match (is_scalar($status)?cf_normal((string)$status):'') {
        'active','1','true'=>true,
        'inactive','in-active','deactivated','archived','deleted','0','false'=>false,
        default=>throw new DomainException('Missing or unknown membership status. Export Status from each group’s Members tab.')
    };
}

function cf_read_rosters(array|string $paths,string $start,string $end,string $branch): array {
    $paths=(array)$paths;
    fa_check(count($paths)>=1 && count($paths)<=count(CF_GROUPS),'Select the three group exports or one combined roster.');
    $rows=[];
    foreach ($paths as $path) {
        $rows=array_merge($rows,cf_read($path,'members',$start,$end,$branch));
    }
    return $rows;
}

function cf_header(string $field): string {
    $k=cf_normal(preg_replace('/[^a-zA-Z0-9]+/',' ',$field));
    return match ($k) {
        'member name','customer name','student name'=>'name',
        'mobile no','mobile number','primary number','mobile','phone'=>'phone number',
        'admission no','admission id'=>'admission number',
        'group','groups','group names'=>'group name',
        'paid date'=>'paid on','due date'=>'due on','settled date'=>'settled on',
        'link generated date'=>'payment link generated date',
        'payment mode'=>'paid via',
        'transaction id no'=>'transaction id',default=>$k
    };
}
function cf_blank(string $value): string {
    return in_array(strtolower(trim($value)),['','-','—','n/a','na','null'],true)?'':trim($value);
}
function cf_date(string $value): ?string {
    $value=cf_blank($value);
    if ($value==='') return null;
    if (preg_match('/^[0-9]{5}(?:\.\d+)?$/D',$value)) {
        return (new DateTimeImmutable('1899-12-30'))->modify('+'.(int)$value.' days')->format('Y-m-d');
    }
    $value=preg_replace('/[ T,]+\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:\s*(?:am|pm|IST|Z|[+-]\d{2}:?\d{2}))?$/i','',$value);
    $value=preg_replace('/[\s,\/.\-]+/',' ',trim($value));
    foreach (['Y m d','d m Y','d M Y','M d Y','d M y','d m y'] as $format) {
        $d=DateTimeImmutable::createFromFormat('!'.$format,$value);
        $err=DateTimeImmutable::getLastErrors();
        if ($d && (!$err || (!$err['warning_count'] && !$err['error_count'])) && $d->format('Y')>='2000' && $d->format('Y')<='2100') return $d->format('Y-m-d');
    }
    throw new DomainException('Unrecognised date. Use YYYY-MM-DD.');
}
function cf_amount(string $value): ?int {
    $value=cf_blank($value);
    if ($value==='') return null;
    $v=preg_replace('/^(?:INR|₹|Rs\.?)\s*/iu','',$value);
    fa_check((bool)preg_match('/^-?(?:\d+|\d{1,3}(?:,\d{3})+|\d{1,2}(?:,\d{2})+,\d{3})(?:\.\d{1,2})?$/D',$v),'Invalid rupee amount.');
    return ($v[0]==='-'?-1:1)*fa_amount(str_replace([',','-'],'',$v));
}
function cf_sheet(string $path): array {
    fa_check(is_file($path) && is_readable($path) && filesize($path)>0 && filesize($path)<=8388608,'Expected a non-empty CSV or XLSX under 8 MB.');
    $stream=fopen($path,'rb');
    $magic=fread($stream,4);
    if ($magic==="PK\x03\x04") {
        fclose($stream);
        fa_check(class_exists('ZipArchive'),'Enable PHP zip for Excel files or use UTF-8 CSV.');
        $zip=new ZipArchive();
        fa_check($zip->open($path)===true,'Invalid workbook.');
        $size=0;
        $sheets=0;
        for ($i=0;$i<$zip->numFiles;$i++) {
            $entry=$zip->statIndex($i);
            $size+=$entry['size'];
            fa_check($size<=24000000 && $zip->numFiles<=200,'Workbook is too large.');
            if (preg_match('~^xl/worksheets/[^/]+\.xml$~',$entry['name'])) $sheets++;
            if (str_ends_with($entry['name'],'.xml')) {
                $xml=$zip->getFromIndex($i);
                fa_check($xml!==false && !preg_match('/<!DOCTYPE|<!ENTITY|<f[ >]/i',$xml),'Use a values-only workbook.');
            }
        }
        $zip->close();
        fa_check($sheets===1,'Export a single ungrouped sheet.');
        $prior=libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $sheet=xlsx_read($path);
            fa_check(!libxml_get_errors(),'Check workbook XML.');
            return [$sheet['headers'],$sheet['rows']];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prior);
        }
    }
    rewind($stream);
    $headers=fgetcsv($stream,0,',','"','');
    fa_check(is_array($headers),'Missing CSV header.');
    $rows=[];
    while (($row=fgetcsv($stream,0,',','"',''))!==false) {
        if ($row===[null]) continue;
        fa_check(count($row)===count($headers),'Wrong column count on CSV record '.(count($rows)+2).'.');
        $rows[]=$row;
        fa_check(count($rows)<=15000,'Too many rows.');
    }
    fclose($stream);
    return [$headers,$rows];
}
function cf_read(string $path,string $kind,string $start,string $end,string $branch): array {
    [$headers,$rows]=cf_sheet($path);
    $headers=array_map('cf_header',$headers);
    if ($kind==='members') {
        $headers=array_map(static fn($field)=>match ($field) {
            'member status','membership status','group member status','is active'=>'status',default=>$field
        },$headers);
    } else {
        $headers=array_map(static fn($field)=>$field==='payment status'?'status':$field,$headers);
    }
    fa_check(count($headers)===count(array_unique($headers)),'Duplicate report columns.');
    $required=['name','phone number','group name','admission number'];
    if ($kind==='members') $required[]='status';
    else {
        $required=array_merge($required,['currency','total amount','amount paid','status','invoice id',
            'transaction id','remaining amount','branch name'],array_values(CF_DATE_COLUMNS));
    }
    $missing=array_diff($required,$headers);
    fa_check(!$missing,'Missing columns · '.implode(', ',$missing));
    fa_check(count($rows)<=15000 && ($rows || $kind!=='members'),'Empty roster or too many rows.');
    $out=[];
    foreach ($rows as $i=>$cells) {
        try {
            $r=array_combine($headers,array_map('cf_blank',$cells));
            fa_check(mb_check_encoding($r,'UTF-8'),'Use UTF-8.');
            $phone=preg_replace('/\D/','',$r['phone number']);
            if (strlen($phone)===12 && str_starts_with($phone,'91')) $phone=substr($phone,2);
            $item=['name'=>$r['name'],'phone'=>$phone,'admission'=>$r['admission number'],'group'=>$r['group name']];
            if ($kind==='members') {
                fa_check($item['name']!=='','Missing member name.');
                fa_check(cf_group($item['group'])!==null,'Expected one of the three selected groups per row. Export from Groups → Members.');
                $item['active']=cf_membership_status($r['status']);
                $item['review_child']=$r['reviewed child']??'';
                $item['review_basis']=$r['match basis']??'';
                $item['fee_fields']=cf_schedule_fields($r);
                $item['family_review']=$r['family allocation review']??'';
            } else {
                fa_check(cf_normal($r['branch name'])===cf_normal($branch),'Wrong branch.');
                fa_check(in_array(strtoupper($r['currency']),['INR','₹'],true),'Expected INR.');
                foreach (CF_DATE_COLUMNS as $k=>$field) $item[$k]=cf_date($r[$field]);
                fa_check($item[$kind]!==null && $item[$kind]>=$start && $item[$kind]<=$end,
                    'Date outside the selected financial year or wrong filter.');
                $item+=['invoice'=>$r['invoice id'],'tx'=>$r['transaction id'],'status'=>$r['status'],
                    'method'=>$r['paid via']??'','type'=>$r['type']??'','head'=>$r['fee head']??'',
                    'utr'=>$r['utr']??'','total'=>cf_amount($r['total amount']),'amount'=>cf_amount($r['amount paid']),
                    'balance'=>cf_amount($r['remaining amount']),'paid_to_date'=>cf_amount($r['amount paid till date']??''),
                    'settlement'=>cf_amount($r['total amount settled']??'')];
            }
            $out[]=$item;
        } catch (DomainException $e) {
            throw new DomainException('Row '.($i+2).' · '.$e->getMessage());
        }
    }
    return $out;
}
