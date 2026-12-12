<?php
// Both the admin home and app directory use the existing staff attendance action.
if (!$inStaffRoster) return;
$homeIn = $todayAttendance['check_in'] ?? null;
$homeOut = $todayAttendance['check_out'] ?? null;
?>
<section class="home-checkin" aria-label="My attendance">
    <?php if ($homeIn && $homeOut): ?>
        <a class="btn" href="/staff/attendance.php"><?= $navIcon('check') ?> My attendance</a>
    <?php else: ?>
        <form method="post" action="/staff/attendance.php">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="return_to" value="/index.php">
            <input type="hidden" name="op" value="<?= $homeIn ? 'self_out' : 'self_in' ?>">
            <button class="btn<?= $homeIn ? '' : ' btn-primary' ?>" type="submit">
                <?= $navIcon('clock') ?> <?= $homeIn ? 'Check out' : 'Check in' ?>
            </button>
        </form>
    <?php endif; ?>
    <?php if ($homeIn): ?>
        <span>In <?= e(substr($homeIn, 0, 5)) ?><?= $homeOut ? ' · Out ' . e(substr($homeOut, 0, 5)) : '' ?></span>
    <?php endif; ?>
</section>
