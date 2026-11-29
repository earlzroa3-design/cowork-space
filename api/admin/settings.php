<?php
// GET  /api/admin/settings.php                      -> current policies (+ defaults and allowed ranges)         (admin only)
// POST /api/admin/settings.php  {"settings":{"advance_days":60,"grace_minutes":10}}   -> saves them (US-CW-103)
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/policy.php';
method('GET', 'POST');
$pdo = db();
$admin = require_admin($pdo);
$RANGES = [
    'advance_days' => [1, 365, 'How far ahead a booking may be made (days)'],
    'grace_minutes' => [1, 120, 'Minutes after the start before an unclaimed booking is released'],
    'checkin_early_minutes' => [0, 120, 'Check-in opens this many minutes before the start'],
    'noshow_threshold' => [0, 20, 'No-shows that restrict booking (0 = rule off)'],
    'noshow_window_days' => [1, 365, 'Window (days) in which no-shows are counted'],
    'max_hours_Boardroom' => [1, 12, 'Longest booking for a Boardroom (hours)'],
    'max_hours_Training' => [1, 12, 'Longest booking for a Training room (hours)'],
    'max_hours_Huddle' => [1, 12, 'Longest booking for a Huddle room (hours)'],
    'max_hours_Desk' => [1, 12, 'Longest booking for a Hot desk (hours)'],
];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = body()['settings'] ?? null;
    if (!is_array($in) || !$in) { err(422, 'INVALID_SETTINGS', 'Send {"settings":{"key":value}}.'); }
    $before = settings_all($pdo);
    foreach ($in as $k => $v) {
        if (!isset($RANGES[$k])) { err(422, 'UNKNOWN_SETTING', "Unknown setting \"$k\"."); }
        if (!is_numeric($v) || (int)$v != $v) { err(422, 'INVALID_VALUE', "\"$k\" must be a whole number."); }
        if ((int)$v < $RANGES[$k][0] || (int)$v > $RANGES[$k][1]) { err(422, 'OUT_OF_RANGE', "\"$k\" must be from {$RANGES[$k][0]} to {$RANGES[$k][1]}."); }
    }
    foreach ($in as $k => $v) {
        $pdo->prepare('INSERT INTO settings (k, v, updated_by) VALUES (:k, :v, :u) ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by)')
            ->execute([':k' => $k, ':v' => (string)(int)$v, ':u' => $admin['id']]);
    }
    audit($pdo, (int)$admin['id'], 'settings.updated', 'settings', null, ['before' => array_intersect_key($before, $in), 'after' => $in]);
}
$now = settings_all($pdo, true);
$list = [];
foreach ($RANGES as $k => [$min, $max, $label]) { $list[] = ['key' => $k, 'value' => (int)$now[$k], 'default' => policy_defaults()[$k], 'min' => $min, 'max' => $max, 'label' => $label]; }
ok(['settings' => $list], $_SERVER['REQUEST_METHOD'] === 'POST' ? 'Policies saved' : 'OK');
