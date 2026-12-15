<?php
declare(strict_types=1);
const SI_LAYOUTS=['birthday'=>'Happy Birthday','portrait'=>'Happy Birthday with photo','welcome'=>'Welcome to Little Graduates','congrats'=>'Congratulations','star'=>'Star of the Week','achievement'=>'Student Achievement','festival'=>'Festival Greetings','special'=>'World Special Days','event'=>'School Event','activity'=>'Classroom Highlights'];
const SI_FORMATS=['Instagram portrait'=>[1080,1350],'WhatsApp status'=>[1080,1920],'Square'=>[1080,1080]];
function si_layouts(array $settings): array {
    return array_intersect_key(SI_LAYOUTS,json_decode($settings['layouts']??'{}',true)?:[]);
}
function si_date(string $date): DateTimeImmutable {
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    si_check($d && $date===$d->format('Y-m-d') && $date>='1900-01-01' && $date<'2100-01-01','Check the date.');
    return $d;
}
function si_birthdays(array $kids,string $from,string $end): array {
    $out=[];
    foreach ($kids as $s) {
        if (!$s['dob'] || $s['dob']==='0000-00-00') continue;
        for ($year=(int)$from;$year<=(int)$end;$year++) {
            $day=$year.substr($s['dob'],4);
            if (!checkdate((int)substr($day,5,2),(int)substr($day,8,2),$year)) $day=$year.'-02-28';
            if ($day>=$from && $day<=$end && $day>=$s['dob']) $out[$day][$s['id']]=$s;
        }
    }
    ksort($out);
    return $out;
}
function si_media_allowed(array $row,array $kids,array $rights,int $uid): bool {
    $id=$row['student_id'];
    if (!isset($rights[$row['kind']]) || (!$id && (int)$row['author']!==$uid)) return false;
    if ($id && !isset($kids[$id])) return false;
    return !$row['uses_photo'] || ($id && si_consent($kids[$id]));
}
function si_media_row(int $id,array $kids,array $rights,int $uid,bool $content=false): array {
    $columns=$content?'m.*':'m.id,m.kind,m.author,m.student_id,m.approved,m.uses_photo,m.label';
    $row=si_query("SELECT $columns FROM lg_si_media m JOIN lg_si_settings s ON s.id=1
        WHERE m.id=? AND m.created_at>DATE_SUB(NOW(),INTERVAL s.retention_days DAY)",[$id])->fetch();
    si_require($row && si_media_allowed($row,$kids,$rights,$uid));
    return $row;
}
function si_image(string $bytes): array {
    si_check(strlen($bytes)>0 && strlen($bytes)<=3145728,'Choose an image up to 3 MB.');
    $info=@getimagesizefromstring($bytes);
    si_check($info && $info[0]*$info[1]<=16000000 && in_array($info['mime'],['image/png','image/jpeg','image/webp'],true)
        && (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)===$info['mime'],'Use a valid JPEG, PNG or WebP image up to 16 megapixels.');
    return $info;
}
function si_store(int $uid,?array $kid,string $kind,string $label,string $week,array $file): int {
    si_require(in_array($kind,['photo','poster'],true));
    if ($kind==='photo') si_require((bool)$kid);
    if ($kid) si_require(si_consent($kid));
    si_check(($file['error']??-1)===UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']) && $file['size']<=3145728,'Check your image size and upload again.');
    $bytes=file_get_contents($file['tmp_name']);
    $info=si_image($bytes);
    if ($kind==='poster') si_check(in_array([$info[0],$info[1]],SI_FORMATS,true),'Use a supported poster size.');
    si_query('INSERT INTO lg_si_media(author,student_id,kind,label,week_start,approved,uses_photo,mime,content) VALUES(?,?,?,?,?,?,?,?,?)',
        [$uid,$kid['id']??null,$kind,$label,$week,(int)($kind==='poster'),(int)(bool)$kid,$info['mime'],$bytes]);
    $id=(int)db()->lastInsertId();
    si_log($uid,$kind,'saved media',$id);
    return $id;
}
function si_media_action(int $uid,array $kids,array $rights,string $tool): void {
    $id=(int)$_POST['asset'];
    $row=si_query('SELECT id,student_id,kind,author,uses_photo FROM lg_si_media WHERE id=?',[$id])->fetch();
    si_require($row && $row['kind']===$tool && (!$row['student_id'] || isset($kids[$row['student_id']])));
    if (isset($_POST['delete'])) {
        si_require((int)$row['author']===$uid || isset($rights['admin']));
        si_query('DELETE FROM lg_si_media WHERE id=?',[$id]);
        si_log($uid,$tool,'deleted media',$id);
    } else {
        si_require($tool==='photo' && si_media_allowed($row,$kids,$rights,$uid) && !empty($_POST['approve']));
        si_query('UPDATE lg_si_media SET approved=1 WHERE id=?',[$id]);
        si_log($uid,$tool,'approved photo',$id);
    }
}
function si_gallery(array $rows,array $kids,array $rights,int $uid): void {
    foreach ($rows as $r) {
        $id=(int)$r['id'];
        $allowed=si_media_allowed($r,$kids,$rights,$uid);
        if (!$allowed && ($uid!==(int)$r['author'] && !isset($rights['admin']))) continue;
        $url='/lg_si/media.php?tool='.$r['kind'].'&amp;asset='.$id;
        ?>
        <article class="si-box">
        <?php if ($allowed): ?><img loading="lazy" src="<?= $url ?>" alt="Private preview" class="thumb"><strong><?= e($r['label']) ?></strong>
        <small><?= e($r['kind']==='photo'?'Week of '.$r['week_start']:$r['created_at']) ?> · <?= $r['approved']?'Approved':'Awaiting review' ?></small>
        <?php else: ?><small>Photo use blocked</small><?php endif; ?>
        <form method="post" class="si-row"><?php si_csrf(); ?><input type="hidden" name="asset" value="<?= $id ?>">
        <input type="hidden" name="student" value="<?= (int)$r['student_id'] ?>">
        <?php if ($allowed && $r['approved']): ?><a href="<?= $url ?>&amp;download=1">Download</a>
        <?php if ($r['kind']==='photo' && isset($rights['poster'])): ?><a href="?tool=poster&amp;student=<?= $r['student_id'] ?>&amp;photo=<?= $id ?>">Make poster</a><?php endif; ?>
        <?php elseif ($allowed): ?><button type="submit" name="approve" value="1">Approve photo</button><?php endif; ?>
        <?php if ($uid===(int)$r['author'] || isset($rights['admin'])): ?><button name="delete" value="1" data-confirm-delete>Delete</button><?php endif; ?>
        </form></article>
    <?php }
}

function si_missing(array $kids): int {
    $ids=si_query("SELECT DISTINCT student_id FROM lg_si_media WHERE kind='photo' AND week_start=? AND created_at>NOW()-INTERVAL ? DAY",
        [date('Y-m-d',strtotime('monday this week')),si_settings()['retention_days']])->fetchAll(PDO::FETCH_COLUMN);
    return count(array_diff(array_keys(array_filter($kids,'si_consent')),$ids));
}
