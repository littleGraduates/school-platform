<?php
declare(strict_types=1);
require_once __DIR__.'/fee_batches.php';

// Lock in the same order as the planner. A charge and its job commit together.
function fj_issue(int $student,int $draft,string $today): void {
    db()->beginTransaction();
    try {
        $child=fa_query('SELECT * FROM students WHERE id=? FOR UPDATE',[$student])->fetch();
        fa_query('SELECT student_id FROM fee_accounts WHERE student_id=? FOR UPDATE',[$student]);
        $job=fa_query("SELECT j.approved_by,d.bill_on,d.open_slot,d.item_key FROM fee_invoice_jobs j
            JOIN fee_invoice_drafts d ON d.id=j.draft_id
            WHERE d.student_id=? AND d.id=? AND j.state='armed' AND d.bill_on<=? FOR UPDATE",
            [$student,$draft,$today])->fetch();
        if (!$job) { db()->rollBack(); return; }
        db()->exec('SAVEPOINT before_charge');
        try {
            $uid=(int)$job['approved_by'];
            fa_check($child && $child['is_active'] && $child['enrollment_status']==='enrolled','Enrolment changed');
            fa_check((bool)fa_query("SELECT id FROM users WHERE id=? AND active=1 AND role='admin' FOR UPDATE",[$uid])->fetchColumn(),
                'Administrator access changed');
            $preview=fb_preview(fb_options(['mode'=>'saved'],$today),$today,[$student=>$child],'worker');
            $items=array_column($preview['lines'][$student]??[],null,'draftId');
            $item=$items[$draft]??null;
            fa_check($job['open_slot'] && $item && $item['automation']==='armed','Already issued or draft closed');
            fa_check($item['state']==='Ready to issue' && $item['automatic'] && $item['line']['on']===$job['bill_on'],
                'Review the plan and prior coverage');
            fa_check(!fa_query("SELECT 1 FROM fee_invoices i LEFT JOIN fee_account_items m ON m.invoice_id=i.id
                WHERE i.student_id=? AND m.invoice_id IS NULL AND i.status NOT IN ('waived','cancelled')
                AND i.issue_date BETWEEN ? AND ? LIMIT 1",[$student,$item['line']['from']??$job['bill_on'],
                    $item['line']['through']??$job['bill_on']])->fetchColumn(),'Review other invoices for these dates');
            fb_issue_selected($student,$uid,$today,[$job['item_key']=>$item['line']]);
            $invoice=fa_query('SELECT invoice_id FROM fee_account_items WHERE student_id=? AND item_key=?',
                [$student,$job['item_key']])->fetchColumn();
            fa_check((bool)$invoice,'Check the ledger before scheduling again');
            fa_query("UPDATE fee_invoice_jobs SET state='issued',invoice_id=? WHERE draft_id=?",[$invoice,$draft]);
        } catch (DomainException $ex) {
            db()->exec('ROLLBACK TO SAVEPOINT before_charge');
            fa_query("UPDATE fee_invoice_jobs SET state='held',reason=?,whatsapp='off',email='off' WHERE draft_id=?",
                [mb_substr($ex->getMessage(),0,160),$draft]);
        }
        db()->commit();
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();
        throw $ex;
    }
}

// Claim before external I/O. Never retry an uncertain provider response.
// Neither a timeout nor a configuration change can roll back an invoice.
function fj_deliver(int $draft,string $channel,callable $send): void {
    fa_check(in_array($channel,['whatsapp','email'],true),'Unknown channel');
    $claim=fa_query("UPDATE fee_invoice_jobs SET $channel='sending'
        WHERE draft_id=? AND state='issued' AND $channel='waiting'",[$draft]);
    if (!$claim->rowCount()) return;
    $status='skipped';
    try {
        $job=fa_query("SELECT j.revision,i.id,i.amount,i.due_date,d.snapshot FROM fee_invoice_jobs j
            JOIN fee_delivery_settings s ON s.id=1 AND s.revision=j.revision AND s.owner_id=j.approved_by
            JOIN users u ON u.id=j.approved_by AND u.active=1 AND u.role='admin'
            JOIN fee_invoices i ON i.id=j.invoice_id JOIN fee_invoice_drafts d ON d.id=j.draft_id
            WHERE j.draft_id=? AND i.status='open' AND i.student_id=d.student_id
            AND NOT EXISTS(SELECT 1 FROM fee_payments p WHERE p.invoice_id=i.id)
            AND NOT EXISTS(SELECT 1 FROM fee_invoice_adjustments a WHERE a.invoice_id=i.id)",[$draft])->fetch();
        if ($job) {
            $line=fa_decode($job['snapshot']);
            if ($line['amount']===fa_amount($job['amount']) && $line['until']===$job['due_date']) {
                $message=fd_message('LG-'.$job['id'],$line['amount'],$line['until']);
                $status=$send($channel,(int)$job['revision'],$message)?'accepted':'check';
            }
        }
    } catch (Throwable $ex) {
        $status='check';
    }
    fa_query("UPDATE fee_invoice_jobs SET $channel=? WHERE draft_id=? AND $channel='sending'",[$status,$draft]);
}

function fj_run(string $today,callable $send): void {
    $lock='fees-'.sha1((string)db()->query('SELECT DATABASE()')->fetchColumn());
    if (!fa_query('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()) return;
    try {
        $due=fa_query("SELECT d.student_id,d.id FROM fee_invoice_drafts d JOIN fee_invoice_jobs j ON j.draft_id=d.id
            WHERE j.state='armed' AND d.bill_on<=? ORDER BY d.bill_on,d.id LIMIT 100",[$today])->fetchAll();
        $failed=0;
        foreach ($due as $job) {
            try {
                fj_issue((int)$job['student_id'],(int)$job['id'],$today);
            } catch (Throwable $ex) {
                error_log('Fee scheduler error on draft '.(int)$job['id'].' ('.get_class($ex).')');
                $failed++;
            }
        }
        $waiting=fa_query("SELECT draft_id,whatsapp,email FROM fee_invoice_jobs
            WHERE state='issued' AND (whatsapp='waiting' OR email='waiting') ORDER BY draft_id LIMIT 30")->fetchAll();
        foreach ($waiting as $job) foreach (['whatsapp','email'] as $channel) {
            if ($job[$channel]==='waiting') fj_deliver((int)$job['draft_id'],$channel,$send);
        }
        if ($failed) throw new RuntimeException('Some scheduled invoices could not be processed.');
        fa_query('UPDATE fee_delivery_settings SET heartbeat=NOW() WHERE id=1');
    } finally {
        fa_query('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
