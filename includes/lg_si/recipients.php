<?php
declare(strict_types=1);

// Legacy single-student links and individual academic records still use student.
function si_recipients(array $input, array $kids, ?array $kid, string $tool): array {
    if (!isset($input['students'])) return $kid ? [$kid['id']=>$kid] : [];
    si_require(!$kid && in_array($tool,['message','photo'],true) && is_array($input['students']));
    $selected=[];
    foreach ($input['students'] as $raw) {
        si_require(is_string($raw) && ctype_digit($raw) && isset($kids[(int)$raw]));
        $selected[(int)$raw]=$kids[(int)$raw];
    }
    return $selected;
}
function si_anonymise(string $text, array $students): string {
    foreach ($students as $student) {
        foreach (['first_name','last_name'] as $k) {
            foreach (preg_split('/\s+/u',trim($student[$k]??''),-1,PREG_SPLIT_NO_EMPTY) as $word) {
                if (mb_strlen($word)===1 && $k==='last_name') continue;
                $text=preg_replace('/(?<![\p{L}\p{M}])'.preg_quote($word,'/').'(?![\p{L}\p{M}])/iu','[Child]',$text);
            }
        }
    }
    return $text;
}
function si_recipient_copies(string $body,array $selected): array {
    if (!$selected) return [0=>$body];
    if (count($selected)>1) {
        si_check(si_anonymise($body,$selected)===$body,'Replace student names with [Child] before saving separate copies.');
    }
    $copies=[];
    foreach ($selected as $id=>$s) {
        $copies[$id]=str_replace('[Child]',trim($s['first_name']),$body);
        si_check(mb_strlen($copies[$id])<=4000,'Shorten the draft before personalising it.');
    }
    return $copies;
}
function si_save_copies(int $uid,string $tool,string $category,array $copies,bool $approved): void {
    db()->beginTransaction();
    try {
        foreach ($copies as $id=>$body) {
            si_query('INSERT INTO lg_si_drafts(author,student_id,feature,category,body,approved) VALUES(?,?,?,?,?,?)',
                [$uid,$id?:null,$tool,$category,$body,(int)$approved]);
            si_log($uid,$tool,$approved?'approved':'draft',(int)db()->lastInsertId());
        }
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
}
