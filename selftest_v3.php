<?php
// Open in the browser: http://localhost/CoworkSpace/selftest_v3.php   (after importing database/upgrade2.sql)
// Calls the real API for the UPGRADE 2 features and shows PASS / FAIL. It uses two temporary accounts and removes them at the end.
require __DIR__ . '/api/includes/bootstrap.php';
header_remove('Content-Type');
header('Content-Type: text/html; charset=utf-8');

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/api/';

function call(string $method, string $path, ?array $body = null, ?string $token = null): array {
    global $base;
    $headers = "Accept: application/json\r\n";
    if ($body !== null) { $headers .= "Content-Type: application/json\r\n"; }
    if ($token) { $headers .= "Authorization: Bearer $token\r\n"; }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'ignore_errors' => true, 'timeout' => 20, 'content' => $body !== null ? json_encode($body) : '']]);
    $raw = @file_get_contents($base . $path, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) { $status = (int)$m[1]; }
    $json = $raw !== false ? json_decode($raw, true) : null;
    return [$status, is_array($json) ? $json : [], $raw === false ? '' : $raw];
}
$results = [];
function check(string $name, bool $pass, string $detail = ''): void { global $results; $results[] = [$name, $pass, $detail]; }

$pdo = db();
$tag = 'selftest3_' . time();
$pass = 'SelfTest@123';
$day = fn(int $n) => (new DateTime('now', app_tz()))->modify("+$n days")->format('Y-m-d');
$mk = function (string $who) use ($tag, $pass) {
    [$s, $j] = call('POST', 'auth/register.php', ['name' => "Test $who", 'email' => "{$tag}_$who@example.test", 'password' => $pass]);
    return $j['data']['token'] ?? null;
};

[$s, $j] = call('GET', 'health.php');
check('Health: PHP can reach MySQL', $s === 200, "HTTP $s");
$tableOk = true;
try { $pdo->query('SELECT 1 FROM settings LIMIT 1'); $pdo->query('SELECT checked_in_at FROM bookings LIMIT 1'); } catch (Throwable $t) { $tableOk = false; }
check('upgrade2.sql was imported (settings table + bookings.checked_in_at exist)', $tableOk, $tableOk ? '' : 'Import database/upgrade2.sql in phpMyAdmin first');

$tA = $mk('a'); $tB = $mk('b');
check('Two test accounts created', $tA && $tB);

[$s, $j] = call('GET', 'rooms/floorplan.php?date=' . $day(6) . '&time=09:00&hours=1&guests=1');
$spaces = $j['data']['spaces'] ?? [];
$desks = array_values(array_filter($spaces, fn($x) => $x['type'] === 'Desk'));
check('Floor plan lists hot desks and rooms on 2 floors', $s === 200 && count($desks) >= 12 && count($j['data']['floors'] ?? []) >= 2, "HTTP $s, desks " . count($desks));

[$s, $j] = call('GET', 'rooms/list.php');
$hasDesk = false; foreach (($j['data']['rooms'] ?? []) as $r) { if ($r['type'] === 'Desk') { $hasDesk = true; } }
check('Homepage room list does not include hot desks', $s === 200 && !$hasDesk);

$deskId = $desks[0]['id'] ?? 0;
[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => 1, 'date' => $day(400), 'time' => '09:00', 'hours' => 1, 'guests' => 1], $tA);
check('BR-CW-02 advance window blocks a date 400 days away', $s === 422 && ($j['error_code'] ?? '') === 'BEYOND_WINDOW', "HTTP $s " . ($j['error_code'] ?? ''));

[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => 1, 'date' => $day(7), 'time' => '09:00', 'hours' => 11, 'guests' => 1], $tA);
check('BR-CW-03 duration limit blocks 11 hours in a Training room', $s === 422 && ($j['error_code'] ?? '') === 'INVALID_HOURS', "HTTP $s " . ($j['error_code'] ?? ''));

[$s, $j] = call('POST', 'bookings/auto_assign.php', ['space_type' => 'hot_desk', 'date' => $day(6), 'time' => '09:00', 'hours' => 2, 'attendees' => 1], $tA);
$ref1 = $j['data']['booking']['booking_ref'] ?? null; $assigned = $j['data']['booking']['space_id'] ?? 0;
check('Auto-assign books a hot desk (201, booking_ref, space_id, calendar_event_id)', $s === 201 && $ref1 && $assigned && !empty($j['calendar_event_id']), "HTTP $s " . ($j['message'] ?? ''));

[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => $assigned, 'date' => $day(6), 'time' => '09:00', 'hours' => 1, 'guests' => 1], $tB);
check('Same desk, same time, other user: 409 with up to 3 alternatives (ERR-CW-102)', $s === 409 && ($j['error_code'] ?? '') === 'ROOM_UNAVAILABLE' && !empty($j['alternatives']) && count($j['alternatives']) <= 3, "HTTP $s alt " . count($j['alternatives'] ?? []));

[$s, $j] = call('POST', 'bookings/auto_assign.php', ['space_type' => 'meeting_room', 'date' => $day(6), 'time' => '09:00', 'hours' => 1, 'attendees' => 500], $tA);
check('Auto-assign with no matching space: 409 ERR-CW-101', $s === 409 && ($j['error_code'] ?? '') === 'ERR-CW-101', "HTTP $s " . ($j['error_code'] ?? ''));

[$s, $j] = call('POST', 'waitlist/join.php', ['room_id' => $assigned, 'date' => $day(6), 'time' => '09:00', 'hours' => 1, 'guests' => 1], $tB);
$wid = $j['data']['waitlist_id'] ?? 0;
check('User B joins the waiting list for the taken desk', $s === 201 && $wid > 0, "HTTP $s " . ($j['message'] ?? ''));

[$s, $j, $raw] = call('GET', 'bookings/ics.php?booking_ref=' . urlencode((string)$ref1), null, $tA);
check('Calendar file (.ics) is generated', $s === 200 && str_contains($raw, 'BEGIN:VCALENDAR') && str_contains($raw, 'DTSTART'), "HTTP $s");

[$s, $j] = call('POST', 'bookings/checkin.php', ['booking_ref' => $ref1], $tA);
check('Check-in before it opens is refused (409 TOO_EARLY)', $s === 409 && ($j['error_code'] ?? '') === 'TOO_EARLY', "HTTP $s " . ($j['error_code'] ?? ''));

[$s, $j] = call('POST', 'bookings/invite.php', ['booking_ref' => $ref1, 'emails' => ['guest@example.test']], $tA);
$link = $j['data']['guests'][0]['invite_link'] ?? '';
$gOk = false;
if ($link) { $r = @file_get_contents($link); $gOk = $r !== false && str_contains($r, 'BEGIN:VCALENDAR'); }
check('Guest invite link works without an account (US-CW-104)', $s === 200 && $gOk, "HTTP $s");

[$s, $j] = call('POST', 'bookings/reschedule.php', ['booking_ref' => $ref1, 'date' => $day(8), 'time' => '10:00', 'hours' => 2], $tA);
check('Reschedule keeps the booking reference', $s === 200 && ($j['data']['booking']['booking_ref'] ?? '') === $ref1, "HTTP $s " . ($j['message'] ?? ''));

[$s, $j] = call('GET', 'bookings/manage.php', null, $tB);
$notified = false; foreach (($j['data']['waitlist'] ?? []) as $w) { if ((int)$w['id'] === (int)$wid && $w['status'] === 'NOTIFIED') { $notified = true; } }
check('Rescheduling freed the desk and User B on the waiting list is NOTIFIED', $s === 200 && $notified, "HTTP $s");

[$s, $j] = call('POST', 'bookings/recurring.php', ['room_id' => $assigned, 'date' => $day(12), 'time' => '13:00', 'hours' => 1, 'guests' => 1, 'repeat' => 'weekly', 'count' => 3], $tA);
check('Recurring: 3 weekly bookings in one series', $s === 201 && count($j['data']['created'] ?? []) === 3, "HTTP $s " . ($j['message'] ?? ''));

// admin: blackout dates
[$s, $j] = call('POST', 'auth/login.php', ['email' => 'admin@coworkspace.com', 'password' => 'Admin@123']);
$adm = $j['data']['token'] ?? null;
if ($adm) {
    [$s, $j] = call('POST', 'admin/blackouts.php', ['action' => 'add', 'date_from' => $day(20), 'date_to' => $day(20), 'reason' => 'Selftest closure', 'room_id' => $assigned], $adm);
    $bid = $j['data']['id'] ?? 0;
    check('Admin adds a blackout date', $s === 201 && $bid > 0, "HTTP $s");
    [$s, $j] = call('POST', 'bookings/create.php', ['room_id' => $assigned, 'date' => $day(20), 'time' => '09:00', 'hours' => 1, 'guests' => 1], $tA);
    check('Booking on a blackout date is refused (409 BLACKOUT_DATE)', $s === 409 && ($j['error_code'] ?? '') === 'BLACKOUT_DATE', "HTTP $s " . ($j['error_code'] ?? ''));
    call('POST', 'admin/blackouts.php', ['action' => 'delete', 'id' => $bid], $adm);
    [$s, $j] = call('GET', 'admin/audit.php?per=5', null, $adm);
    check('Admin audit log has entries', $s === 200 && !empty($j['data']['rows']), "HTTP $s");
    [$s, $j] = call('GET', 'admin/settings.php', null, $tA);
    check('A normal user cannot open admin settings (403)', $s === 403, "HTTP $s");
} else {
    check('Admin login (skipped checks: blackout, audit)', false, 'Admin password changed? Edit selftest_v3.php');
}

// automatic no-show restriction (BR-CW-04): 3 NO_SHOW bookings in the window block new bookings
$uidA = (int)$pdo->query("SELECT id FROM users WHERE email = '{$tag}_a@example.test'")->fetchColumn();
for ($i = 0; $i < 3; $i++) {
    $pdo->prepare("INSERT INTO bookings (booking_ref, user_id, room_id, start_time, end_time, hours, guests, total_price, contact_name, contact_email, status)
                   VALUES (:r, :u, 4, :s, :e, 1, 1, 0, 'x', 'x@example.test', 'NO_SHOW')")
        ->execute([':r' => 'ST-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)), ':u' => $uidA, ':s' => date('Y-m-d H:i:s', time() - 86400 * ($i + 1)), ':e' => date('Y-m-d H:i:s', time() - 86400 * ($i + 1) + 3600)]);
}
[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => 4, 'date' => $day(30), 'time' => '09:00', 'hours' => 1, 'guests' => 1], $tA);
check('BR-CW-04: 3 no-shows in 30 days restrict booking (403)', $s === 403 && ($j['error_code'] ?? '') === 'NOSHOW_RESTRICTED', "HTTP $s " . ($j['error_code'] ?? ''));

[$s, $j] = call('GET', 'bookings/sweep.php');
check('Sweep endpoint runs (release + calendar retry)', $s === 200 && ($j['success'] ?? false), "HTTP $s");

// cleanup
try {
    foreach (["{$tag}_a@example.test", "{$tag}_b@example.test"] as $em) {
        $st = $pdo->prepare('SELECT id FROM users WHERE email = :e'); $st->execute([':e' => $em]);
        $uid = $st->fetchColumn();
        if ($uid) {
            $pdo->prepare('DELETE FROM penalties WHERE user_id = :u')->execute([':u' => $uid]);
            $pdo->prepare('DELETE FROM bookings WHERE user_id = :u')->execute([':u' => $uid]);
            $pdo->prepare('DELETE FROM users WHERE id = :u')->execute([':u' => $uid]);
        }
    }
    $cleanup = 'Test data removed.';
} catch (Throwable $t) { $cleanup = 'Cleanup failed: ' . $t->getMessage(); }

$passed = count(array_filter($results, fn($r) => $r[1])); $total = count($results);
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>CoWorkSpace self test (upgrade 2)</title>
<style>
body{font-family:Arial,sans-serif;max-width:900px;margin:32px auto;padding:0 16px;color:#14192b}
table{border-collapse:collapse;width:100%} td,th{border:1px solid #e3e6ef;padding:8px 10px;text-align:left;font-size:14px}
th{background:#f6f7fb} .pass{color:#137a45;font-weight:700} .fail{color:#b3261e;font-weight:700}
.banner{padding:14px 18px;border-radius:10px;font-weight:700;margin:16px 0}.good{background:#e6f7ee;color:#137a45}.bad{background:#fdeceb;color:#b3261e}
</style></head><body>
<h1>CoWorkSpace self test: upgrade 2</h1>
<div class="banner <?= $passed === $total ? 'good' : 'bad' ?>"><?= $passed ?> of <?= $total ?> checks passed.</div>
<table><tr><th>#</th><th>Check</th><th>Result</th><th>Details</th></tr>
<?php foreach ($results as $i => $r): ?>
<tr><td><?= $i + 1 ?></td><td><?= htmlspecialchars($r[0]) ?></td><td class="<?= $r[1] ? 'pass' : 'fail' ?>"><?= $r[1] ? 'PASS' : 'FAIL' ?></td><td><?= htmlspecialchars($r[2]) ?></td></tr>
<?php endforeach; ?>
</table>
<p><?= htmlspecialchars($cleanup) ?></p>
</body></html>
