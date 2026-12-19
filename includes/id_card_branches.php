<?php
declare(strict_types=1);
require_once __DIR__ . '/id_cards.php';

const ID_CARD_HOME_BRANCH = 1;

function id_card_branches(PDO $pdo): array
{
    $rows = $pdo->query('SELECT id, name, phone FROM id_card_branches ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    return array_column($rows, null, 'id');
}

function id_card_branch_details(string $name, string $phone): array
{
    $name = trim($name);
    if (!preg_match('/^[^\p{C}]{1,32}$/uD', $name) || !preg_match('/[\p{L}\p{N}]/u', $name)) {
        throw new InvalidArgumentException('Enter a branch name of up to 32 characters.');
    }
    $phone = trim($phone);
    $digits = preg_replace('/[ ().-]/', '', $phone);
    if (!preg_match('/^(?:\+[1-9]\d{7,14}|[1-9]\d{9}|0[1-9]\d{8,10}|91[1-9]\d{9})$/D', $digits)
        || (str_starts_with($digits, '+91') && !preg_match('/^\+91[1-9]\d{9}$/D', $digits))) {
        throw new InvalidArgumentException('Enter one valid branch phone number, including the area code for landlines.');
    }
    return [$name, id_card_phones($phone)[0]];
}

/** Only accept typed keys from the current active roster. No changes to IDs or photo sources. */
function id_card_assign_branch(PDO $pdo, array $viewer, int $branchId, array $people): void
{
    if (($viewer['role'] ?? '') !== 'admin' || !$people || !isset(id_card_branches($pdo)[$branchId])) {
        throw new InvalidArgumentException('Select a branch and at least one card.');
    }
    $eligible = array_fill_keys(array_map('id_survey_person', id_card_roster($pdo, $viewer)), true);
    foreach ($people as $person) {
        if (!is_string($person) || !isset($eligible[$person])) {
            throw new InvalidArgumentException('The roster changed. Refresh the cards and select again.');
        }
        unset($eligible[$person]);
    }

    $pdo->beginTransaction();
    try {
        $save = $pdo->prepare('INSERT INTO id_card_branch_assignments (person_key, branch_id)
            VALUES (?, ?) ON DUPLICATE KEY UPDATE branch_id = VALUES(branch_id)');
        foreach ($people as $person) $save->execute([$person, $branchId]);
        $pdo->commit();
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}
