<?php
/**
 * includes/parent_page.php — one private page per family (/parent.php?t=…).
 *
 * Parents have no login. The 64-character token is the only key, so:
 *   - an admin chooses which children a link shows. Shared phone numbers and
 *     fee families only suggest brothers and sisters, they never add them;
 *   - a child who leaves the school drops off the page by themselves;
 *   - turning a link off stops it at once, for good.
 */
declare(strict_types=1);

require_once __DIR__ . '/child_leave.php';
require_once __DIR__ . '/transport.php';

function parent_page_url(string $token): string
{
    return app_base_url() . '/parent.php?t=' . $token;
}

/** The number behind "Message the school". Falls back to the cab contact. */
function parent_page_whatsapp(): string
{
    $phone = trim((string)app_setting('parent_page_whatsapp', ''));
    return $phone !== '' ? $phone : transport_contact_phone();
}

/** Fees stay hidden until an admin says the amounts in MTT are the right ones. */
function parent_page_shows_fees(): bool
{
    return app_setting('parent_page_fees', '0') === '1';
}

// ---------- Links -------------------------------------------------------------

const PARENT_PAGE_CHILD_OK = "COALESCE(s.is_active, 1) = 1 AND COALESCE(s.enrollment_status, 'enrolled') = 'enrolled'";

/** Children this token may show, or [] when the link is off or unknown. */
function parent_page_open(string $token): array
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !school_calendar_ready()) return [];
    $stmt = db()->prepare('SELECT l.id AS link_id, s.id, s.first_name, s.last_name, s.grade, s.section, s.teacher_id
        FROM parent_page_links l JOIN parent_page_children c ON c.link_id = l.id JOIN students s ON s.id = c.student_id
        WHERE l.token = :t AND l.revoked_at IS NULL AND ' . PARENT_PAGE_CHILD_OK . ' ORDER BY s.dob, s.id');
    $stmt->execute([':t' => $token]);
    $children = $stmt->fetchAll();
    if ($children && parent_page_is_parent()) {
        db()->prepare('UPDATE parent_page_links SET last_opened_at = NOW() WHERE id = :id')->execute([':id' => (int)$children[0]['link_id']]);
    }
    return $children;
}

/**
 * Was the page opened by the family? Staff trying a link and the previews that
 * chat apps fetch must not make it look as if a parent has seen it.
 */
function parent_page_is_parent(): bool
{
    static $parent = null;
    if ($parent !== null) return $parent;
    if (preg_match('/whatsapp|facebookexternalhit|telegrambot|bot\b|crawler|spider|preview/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) return $parent = false;
    // Only a browser that already has a staff cookie is asked who it is.
    $staffCookie = isset($_COOKIE[app_config()['app']['session_name']]) || isset($_COOKIE[REMEMBER_COOKIE]);
    return $parent = !($staffCookie && current_user());
}

/** Working links by child: [student id => link row with `children` ids]. */
function parent_page_links_by_child(): array
{
    if (!school_calendar_ready()) return [];
    $links = $out = [];
    foreach (db()->query('SELECT l.*, c.student_id FROM parent_page_links l JOIN parent_page_children c ON c.link_id = l.id
        WHERE l.revoked_at IS NULL ORDER BY l.id')->fetchAll() as $row) {
        $links[(int)$row['id']] ??= array_diff_key($row, ['student_id' => 0]) + ['children' => []];
        $links[(int)$row['id']]['children'][] = (int)$row['student_id'];
    }
    foreach ($links as $link) foreach ($link['children'] as $sid) $out[$sid] = $link;
    return $out;
}

/**
 * Make a page for these children, or change which children an existing page
 * shows. The address stays the same when children are added or removed.
 *
 * $joining: the child whose family is being changed. A brother or sister who
 * is on another page brings everyone there along, and the two pages become
 * one. The caller must have asked an admin, because this shows children to
 * whoever has the link.
 * @throws InvalidArgumentException with a message for the admin.
 */
function parent_page_save(array $studentIds, int $userId, int $joining = 0): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds), static fn(int $id): bool => $id > 0)));
    if (!$ids) throw new InvalidArgumentException('Choose at least one child.');
    if (count($ids) > 6) throw new InvalidArgumentException('Choose only brothers and sisters. A page can show up to 6 children.');
    sort($ids);
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT s.id FROM students s WHERE s.id IN ($marks) AND " . PARENT_PAGE_CHILD_OK . ' ORDER BY s.id FOR UPDATE');
        $stmt->execute($ids);
        if (count($stmt->fetchAll()) !== count($ids)) throw new InvalidArgumentException('Only children who are enrolled now can have a parent page.');
        $stmt = $pdo->prepare("SELECT l.id, GROUP_CONCAT(c.student_id) AS children FROM parent_page_links l JOIN parent_page_children c ON c.link_id = l.id
            WHERE l.revoked_at IS NULL AND l.id IN (SELECT link_id FROM parent_page_children WHERE student_id IN ($marks))
            GROUP BY l.id, l.last_opened_at, l.sent_at ORDER BY l.last_opened_at IS NULL, l.sent_at IS NULL, l.id");
        $stmt->execute($ids);
        $links = array_map(static fn(string $list): array => array_map('intval', explode(',', $list)), $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        if ($links) {
            // Two pages become one. Keep the address a parent already uses.
            $linkId = (int)array_key_first($links);
            foreach ($links as $id => $there) {
                // The page this child is on is changed to what was ticked.
                // Any other page brings along everyone who is on it.
                if (!in_array($joining ?: $ids[0], $there, true)) $ids = array_values(array_unique(array_merge($ids, $there)));
                if ($id !== $linkId) parent_page_turn_off($id);
            }
            if (count($ids) > 6) throw new InvalidArgumentException('A page can show up to 6 children.');
            $pdo->prepare('DELETE FROM parent_page_children WHERE link_id = :l')->execute([':l' => $linkId]);
        } else {
            $pdo->prepare('INSERT INTO parent_page_links (token, created_by_user_id) VALUES (:t, :u)')
                ->execute([':t' => bin2hex(random_bytes(32)), ':u' => $userId]);
            $linkId = (int)$pdo->lastInsertId();
        }
        $add = $pdo->prepare('INSERT INTO parent_page_children (link_id, student_id) VALUES (:l, :s)');
        foreach ($ids as $sid) $add->execute([':l' => $linkId, ':s' => $sid]);
        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own) $pdo->rollBack();
        throw $e;
    }
    foreach ($ids as $sid) parent_page_cab_link($sid, $userId);
    $stmt = $pdo->prepare('SELECT * FROM parent_page_links WHERE id = :id');
    $stmt->execute([':id' => $linkId]);
    return $stmt->fetch();
}

function parent_page_turn_off(int $linkId): void
{
    db()->prepare('UPDATE parent_page_links SET revoked_at = NOW() WHERE id = :id AND revoked_at IS NULL')->execute([':id' => $linkId]);
}

/** Stop a link and give the same children a new one, for a link that got out. */
function parent_page_replace(int $linkId, int $userId): void
{
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('UPDATE parent_page_links SET revoked_at = NOW() WHERE id = :id AND revoked_at IS NULL');
        $stmt->execute([':id' => $linkId]);
        if ($stmt->rowCount()) {
            $stmt = $pdo->prepare('SELECT s.id FROM parent_page_children c JOIN students s ON s.id = c.student_id WHERE c.link_id = :l AND ' . PARENT_PAGE_CHILD_OK);
            $stmt->execute([':l' => $linkId]);
            if ($ids = $stmt->fetchAll(PDO::FETCH_COLUMN)) parent_page_save($ids, $userId);
        }
        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Give every enrolled child a page, so that nobody has to make them. Children
 * who may be brothers and sisters wait until an admin says yes or no, because
 * a wrong guess would show one family another family's child.
 * @return array the families, as parent_page_families() gives them.
 */
function parent_pages_ensure(int $userId): array
{
    $families = parent_page_families();
    $made = false;
    foreach ($families as $family) {
        if ($family['link'] || $family['sibling'] || count($family['children']) !== 1) continue;
        parent_page_save([(int)$family['children'][0]['id']], $userId);
        $made = true;
    }
    return $made ? parent_page_families() : $families;
}

function parent_page_mark_sent(int $linkId): void
{
    db()->prepare('UPDATE parent_page_links SET sent_at = NOW() WHERE id = :id AND revoked_at IS NULL')->execute([':id' => $linkId]);
}

/** A cab rider gets a tracking link too, unless the school once turned it off. */
function parent_page_cab_link(int $studentId, int $userId): void
{
    try {
        if (!child_leave_rides_cab($studentId)) return;
        $stmt = db()->prepare('SELECT 1 FROM transport_parent_links WHERE student_id = :s LIMIT 1');
        $stmt->execute([':s' => $studentId]);
        if (!$stmt->fetchColumn()) transport_parent_link_ensure($studentId, $userId);
    } catch (Throwable $e) { log_caught($e); }
}

/**
 * Enrolled children grouped into likely families, for an admin to confirm.
 * Children on the same working link are always together. The rest are put
 * together when a parent has the same phone number. A number shared by more
 * than four children is somebody's office number, so it is ignored.
 *
 * `sibling` is a child with a working page whose parent has the same number.
 *
 * @return array<int, array{children: array, link: ?array, parent: ?array, sibling: ?array}>
 */
function parent_page_families(): array
{
    $children = db()->query('SELECT s.id, s.first_name, s.last_name, s.grade, s.section FROM students s WHERE ' . PARENT_PAGE_CHILD_OK
        . ' ORDER BY ' . grade_sql_order('s.grade') . ', s.first_name, s.last_name')->fetchAll(PDO::FETCH_UNIQUE);
    $parents = $byPhone = [];
    foreach (db()->query("SELECT student_id, name, relation, phone FROM student_parents WHERE phone IS NOT NULL AND phone <> ''
        ORDER BY is_primary DESC, id")->fetchAll() as $p) {
        $digits = transport_phone_digits($p['phone']);
        $sid = (int)$p['student_id'];
        if ($digits === '' || !isset($children[$sid])) continue;
        $parents[$sid] ??= $p;
        $byPhone[$digits][$sid] = $sid;
    }
    $links = parent_page_links_by_child();
    $group = [];
    foreach (array_keys($children) as $sid) $group[$sid] = isset($links[$sid]) ? 'link' . $links[$sid]['id'] : 'child' . $sid;
    $sibling = [];
    foreach ($byPhone as $sids) {
        if (count($sids) > 4) continue;
        $free = array_values(array_filter($sids, static fn(int $sid): bool => !isset($links[$sid])));
        $linked = array_values(array_diff($sids, $free));
        if ($linked) foreach ($free as $sid) $sibling[$sid] ??= $linked[0];
        // Mother and father may each join a different pair, so merge whole groups.
        foreach (array_slice($free, 1) as $sid) {
            $old = $group[$sid];
            foreach ($group as $k => $g) if ($g === $old) $group[$k] = $group[$free[0]];
        }
    }
    $out = [];
    foreach ($group as $sid => $key) {
        $out[$key] ??= ['children' => [], 'link' => $links[$sid] ?? null, 'parent' => null, 'sibling' => null];
        $out[$key]['children'][] = ['id' => $sid] + $children[$sid];
        $out[$key]['parent'] ??= $parents[$sid] ?? null;
        if (isset($sibling[$sid])) $out[$key]['sibling'] ??= ['id' => $sibling[$sid]] + $children[$sibling[$sid]];
    }
    return array_values($out);
}

/** Children whose parent has the same number as one of this child's parents. */
function parent_page_likely_siblings(int $studentId): array
{
    foreach (parent_page_families() as $family) {
        $ids = array_column($family['children'], 'id');
        if (!in_array($studentId, $ids, true)) continue;
        if ($family['sibling']) $ids[] = $family['sibling']['id'];
        return array_values(array_diff($ids, [$studentId]));
    }
    return [];
}

/** The WhatsApp message an admin sends by hand with the link. */
function parent_page_invite(string $parentName, array $childNames, string $url): string
{
    $names = count($childNames) > 1
        ? implode(', ', array_slice($childNames, 0, -1)) . ' and ' . end($childNames) : (string)($childNames[0] ?? 'your child');
    return 'Hi' . (trim($parentName) !== '' ? ' ' . trim($parentName) : '') . ', this is the ' . app_name() . ' page for ' . $names . ': ' . $url
        . "\n\nOur messages, attendance and school dates are there, and you can tell us when your child will be away."
        . "\n\nThis link is only for your family, so please do not forward it.";
}

// ---------- What the page shows -------------------------------------------------

/** One month of attendance: [date => status], and how many days were attended. */
function parent_page_attendance(int $studentId, string $month): array
{
    $stmt = db()->prepare('SELECT attendance_date, status FROM attendance
        WHERE student_id = :s AND attendance_date BETWEEN :f AND :t ORDER BY attendance_date');
    $stmt->execute([':s' => $studentId, ':f' => $month . '-01', ':t' => date('Y-m-t', strtotime($month . '-01'))]);
    $days = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $school = array_filter($days, static fn(string $s): bool => $s !== 'holiday');
    return [
        'days' => $days,
        'recorded' => count($school),
        'attended' => count(array_filter($school, static fn(string $s): bool => $s === 'present' || $s === 'late')),
    ];
}

/** One plain sentence about today, and a tone for its colour. */
function parent_page_today(array $child, array $holidays, ?string $leave, ?string $status, string $today): array
{
    $name = (string)$child['first_name'];
    $holiday = school_holiday_for($holidays, (string)$child['grade']);
    // What the teacher saved comes first: some children come in on a holiday.
    if ($status === 'present') return ['good', $name . ' is at school today.'];
    if ($status === 'late') return ['good', $name . ' is at school today and came in late.'];
    if ($holiday !== null) return ['calm', 'School is closed today for ' . $holiday . '.'];
    if ($status === 'holiday') return ['calm', 'School is closed today.'];
    if ($leave !== null) return ['calm', $name . ' is on leave today.' . ($leave !== '' ? ' You told us: ' . $leave . '.' : '')];
    if ($status === 'excused') return ['calm', $name . ' is away today, and we know about it.'];
    if ($status === 'absent') return ['warn', $name . ' was marked absent today.'];
    if (date('N', strtotime($today)) === '7') return ['calm', 'No school today. It is Sunday.'];
    return ['calm', 'Attendance has not been marked yet today.'];
}

/** Today's cab in one line for a cab rider, or null. */
function parent_page_cab(int $studentId): ?array
{
    try {
        if (!transport_tables_ready() || !child_leave_rides_cab($studentId)) return null;
        $link = transport_parent_link_active($studentId);
        $status = transport_parent_status($studentId);
        return ['phrase' => (string)$status['phrase'], 'url' => $link ? '/transport/track.php?t=' . $link['token'] : null];
    } catch (Throwable $e) {
        log_caught($e);
        return null;
    }
}

/** Dues and the latest receipts, in paise, or null when fees are not shown. */
function parent_page_fees(int $studentId, string $today): ?array
{
    if (!parent_page_shows_fees()) return null;
    try {
        require_once __DIR__ . '/fee_accounts.php';
        require_once __DIR__ . '/fee_summary.php';
        $position = fa_positions(db(), $today, [$studentId])[$studentId] ?? null;
        $receipts = [];
        $stmt = db()->prepare('SELECT snapshot, receipt_key FROM fee_account_events
            WHERE student_id = :s AND receipt_key IS NOT NULL ORDER BY id DESC LIMIT 6');
        $stmt->execute([':s' => $studentId]);
        foreach ($stmt->fetchAll() as $row) {
            $r = fa_decode($row['snapshot']);
            $receipts[] = ['date' => (string)$r['date'], 'amount' => (int)$r['total'], 'url' => '/fees/receipt.php?t=' . $row['receipt_key']];
        }
        // Payments on ordinary invoices. Fee account payments are above.
        $stmt = db()->prepare("SELECT p.paid_on, p.amount, p.receipt_token FROM fee_payments p JOIN fee_invoices i ON i.id = p.invoice_id
            LEFT JOIN fee_account_entries e ON e.payment_id = p.id
            WHERE i.student_id = :s AND e.payment_id IS NULL AND p.receipt_token IS NOT NULL ORDER BY p.paid_on DESC, p.id DESC LIMIT 6");
        $stmt->execute([':s' => $studentId]);
        foreach ($stmt->fetchAll() as $row) {
            $receipts[] = ['date' => (string)$row['paid_on'], 'amount' => (int)round(100 * (float)$row['amount']), 'url' => '/receipt.php?t=' . $row['receipt_token']];
        }
        usort($receipts, static fn(array $a, array $b): int => strcmp($b['date'], $a['date']));
        return ['due' => (int)($position['due'] ?? 0), 'overdue' => (int)($position['overdue'] ?? 0), 'receipts' => array_slice($receipts, 0, 6)];
    } catch (Throwable $e) {
        log_caught($e);
        return null;
    }
}

/** The progress report, once a teacher has shared it. */
function parent_page_report(int $studentId): ?string
{
    $stmt = db()->prepare('SELECT token FROM student_report_tokens WHERE student_id = :s AND revoked_at IS NULL ORDER BY id DESC LIMIT 1');
    $stmt->execute([':s' => $studentId]);
    $token = $stmt->fetchColumn();
    return $token ? '/assessment/report_share.php?token=' . $token : null;
}
