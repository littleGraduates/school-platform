<?php
declare(strict_types=1);

// The only permitted destinations are the two test settings. Deliberately
// accept no student, parent, request recipient or arbitrary message body.
function fd_settings(): array {
    return fa_query('SELECT * FROM fee_delivery_settings WHERE id=1')->fetch();
}

function fd_phone(string $raw): string {
    $phone=preg_replace('/[ ()-]/','',trim($raw));
    if ($phone==='') return '';
    if (preg_match('/^[6-9][0-9]{9}$/D',$phone)) $phone='91'.$phone;
    fa_check((bool)preg_match('/^\+?[1-9][0-9]{9,14}$/D',$phone),'Enter one WhatsApp number with country code.');
    return ltrim($phone,'+');
}

function fd_email(string $email): string {
    $email=trim($email);
    fa_check($email==='' || (strlen($email)<=254 && !preg_match('/[\r\n,;]/',$email) && filter_var($email,FILTER_VALIDATE_EMAIL)),
        'Enter a single valid test email.');
    return $email;
}

function fd_save(array $input,array $user): void {
    fa_check($user['role']==='admin' && !empty($input['personal']),'Confirm your personal test details.');
    $phone=fd_phone((string)($input['test_phone']??''));
    $email=fd_email((string)($input['test_email']??''));
    fa_check($phone!=='' || $email!=='' || !empty(fd_settings()['owner_id']),'Enter your phone number or email to set up tests.');
    $n=fa_query('UPDATE fee_delivery_settings SET owner_id=?,test_phone=?,test_email=?,revision=revision+1
        WHERE id=1 AND (owner_id IS NULL OR owner_id=?) AND revision=?',
        [$user['id'],$phone,$email,$user['id'],(int)($input['settings_version']??-1)])->rowCount();
    fa_check($n===1,'Only the test owner can change destinations. Refresh and check the settings.');
}

function fd_ready(string $channel,array $settings): bool {
    if ($channel==='email') return !empty($settings['test_email']) && function_exists('mail');
    return $channel==='whatsapp' && !empty($settings['test_phone']) && function_exists('curl_init')
        && str_starts_with(external_app_url('wacrm'),'https://') && app_setting('wacrm_sso_secret','')!=='';
}

function fd_message(string $number,int $amount,string $due): array {
    $vars=['invoice'=>$number,'amount'=>fa_rupees($amount),'due'=>fa_short($due)];
    $text="Little Graduates test only. Invoice {$vars['invoice']} for {$vars['amount']} is due on {$vars['due']}. No payment is requested.";
    return compact('vars','text');
}

function fd_send(string $channel,int $revision,array $message): bool {
    $s=fd_settings();
    if ((int)$s['revision']!==$revision || !fd_ready($channel,$s)) return false;
    if ($channel==='whatsapp') {
        // Force the template path even during the 24-hour conversation window.
        return wacrm_send_to_lead(fd_phone($s['test_phone']),'','lg_fee_invoice_test','en_US',$message['vars'])['ok'];
    }
    $from=fd_email((string)app_setting('email_from_address','no-reply@thelittlegraduates.in'));
    if (!$from) return false;
    return mail(fd_email($s['test_email']),'[TEST] Little Graduates fee invoice',$message['text'],
        ['From'=>$from,'MIME-Version'=>'1.0','Content-Type'=>'text/plain; charset=UTF-8']);
}

function fd_sample(array $input,array $user,string $today): void {
    $s=fd_settings();
    $channel=$input['sample']??'';
    fa_check($user['role']==='admin' && (int)$s['owner_id']===(int)$user['id'] && fd_ready($channel,$s),'Check the test owner and channel settings.');
    fa_check(fd_send($channel,(int)($input['settings_version']??-1),fd_message('DEMO-001',820000,fa_day($today,'+7 days'))),
        'Test acceptance unconfirmed. Check the destination, email service or approved WhatsApp template before retrying.');
}

function fd_running(array $settings): bool {
    return !empty($settings['heartbeat']) && strtotime($settings['heartbeat'])>=time()-3600;
}

function fd_options(array $input,int $uid): array {
    $s=fd_settings();
    fa_check(fd_running($s),'The scheduler has not checked in recently. Save drafts until it is running.');
    $channels=[];
    foreach (['whatsapp','email'] as $key) {
        $enabled=isset($input['notify_'.$key]);
        if ($enabled) {
            fa_check((int)$s['owner_id']===$uid && (int)$s['revision']===(int)($input['settings_version']??-1)
                && fd_ready($key,$s),'Review your saved test destinations and channel settings.');
        }
        $channels[]=$enabled?'waiting':'off';
    }
    return [(int)$s['revision'],...$channels];
}

function fd_arm(int $draftId,int $uid,array $options): void {
    fa_query("INSERT INTO fee_invoice_jobs(draft_id,approved_by,state,revision,whatsapp,email)
        VALUES(?,?,'armed',?,?,?) ON DUPLICATE KEY UPDATE approved_by=VALUES(approved_by),approved_at=NOW(),
        state='armed',reason=NULL,revision=VALUES(revision),whatsapp=VALUES(whatsapp),email=VALUES(email)",
        [$draftId,$uid,...$options]);
}

function fd_stop(int $draftId,string $state): void {
    fa_query("UPDATE fee_invoice_jobs SET state=?,reason=NULL,whatsapp='off',email='off'
        WHERE draft_id=? AND invoice_id IS NULL",[$state,$draftId]);
}
