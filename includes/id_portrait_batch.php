<?php
declare(strict_types=1);
require_once __DIR__ . '/id_portraits.php';

// The tool authorizes a single run. The same admin's browser performs the
// image work. No names, photos, upload paths or session data go through MCP.
function id_portrait_snapshot(array $cards, string $dir = ID_PORTRAIT_DIR): array
{
    $counts = array_fill_keys(['student', 'teacher'], [
        'survey' => 0, 'fallback' => 0, 'missing' => 0, 'saved' => 0, 'manual' => 0, 'polo_added' => 0,
        'check_fit' => 0, 'already_uniformed' => 0, 'unusable_uploads' => [],
    ]);
    $versions = [];
    foreach ($cards as $card) {
        $saved = id_portrait_url($card, $dir);
        $kind = $card['kind'];
        $counts[$kind][!$card['photo'] ? 'missing' : ($card['survey_id'] ? 'survey' : 'fallback')]++;
        if ($saved !== '') $counts[$kind]['saved']++;
        if (str_contains($saved, '&fit=')) $counts[$kind]['manual']++;
        if (str_contains($saved, '&polo=1')) $counts[$kind]['polo_added']++;
        if (str_contains($saved, '&polo=review')) $counts[$kind]['check_fit']++;
        if (str_contains($saved, '&polo=existing')) $counts[$kind]['already_uniformed']++;
        if (!$card['survey_id'] && !empty($card['upload_issue'])) {
            $reason = $card['upload_issue'];
            $counts[$kind]['unusable_uploads'][$reason] = ($counts[$kind]['unusable_uploads'][$reason] ?? 0) + 1;
        }
        $versions[id_survey_person($card)] = hash('sha256', id_portrait_source($card) . '|' . $saved);
    }
    ksort($versions);
    return ['counts' => $counts, 'versions' => $versions];
}

// At most one job per administrator. Lock across read/check/consume so two
// tabs cannot run a batch twice. Keep only hashes and aggregate outcomes.
function id_portrait_job(int $uid, string $action, array $snapshot, string $key = '',
                         array $report = [], string $dir = ID_PORTRAIT_DIR): array
{
    if ($uid <= 0) throw new InvalidArgumentException('Invalid administrator.');
    $result = ['photos' => $snapshot['counts']];
    $path = $dir . '/.batch-' . $uid;
    if ($action === 'status' && !is_file($path)) return $result;
    id_portrait_prepare_dir($dir);
    $handle = is_link($path) ? false : fopen($path, 'c+');
    if (!$handle) throw new RuntimeException('Could not access the ID batch.');
    try {
        if (!flock($handle, LOCK_EX)) throw new RuntimeException('Could not lock the ID batch.');
        $job = json_decode(stream_get_contents($handle), true);
        if ($action === 'status') {
            if (!$job) return $result;
            $result['state'] = in_array($job['state'], ['queued', 'running'], true)
                && time() >= $job['expires'] ? 'expired' : $job['state'];
            $result['changed'] = count(array_diff_assoc($snapshot['versions'], $job['versions']));
            $result['report'] = $job['report'] ?? null;
            return $result;
        }
        if ($action === 'queue') {
            $key = bin2hex(random_bytes(32));
            $job = ['state' => 'queued', 'expires' => time() + 600, 'key' => hash('sha256', $key),
                'versions' => $snapshot['versions']];
            // A unique query forces a fresh roster even in an existing ID tab.
            // The single-use claim key stays in the fragment, out of HTTP logs.
            $result['path'] = '/id_cards/index.php?run=' . bin2hex(random_bytes(6)) . '#id-batch-' . $key;
        } else {
            if (!$job || !hash_equals($job['key'], hash('sha256', $key)) || time() >= $job['expires']) {
                throw new InvalidArgumentException('Batch unavailable.');
            }
            if ($action === 'claim' && $job['state'] === 'queued' && $job['versions'] === $snapshot['versions']) {
                $job['state'] = 'running';
                $job['expires'] = time() + 3600;
            } elseif ($action === 'finish' && $job['state'] === 'running'
                && in_array($report['state'] ?? '', ['finished', 'failed', 'stopped'], true)) {
                $job['state'] = $report['state'];
                foreach (['saved', 'review', 'skipped', 'check', 'existing', 'fitted', 'unsaved'] as $field) {
                    $value = $report[$field] ?? null;
                    if (!is_int($value) || $value < 0 || $value > count($job['versions'])) {
                        throw new InvalidArgumentException('Invalid batch totals.');
                    }
                    $job['report'][$field] = $value;
                }
            } else {
                throw new InvalidArgumentException('Batch already consumed or roster changed.');
            }
        }
        $json = json_encode($job, JSON_THROW_ON_ERROR);
        if (!rewind($handle) || !ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
            throw new RuntimeException('Could not save the ID batch.');
        }
        return $result + ['state' => $job['state']];
    } finally {
        fclose($handle);
    }
}
