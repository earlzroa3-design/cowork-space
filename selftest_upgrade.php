<?php
// Open in the browser: http://localhost/CoworkSpace/selftest_upgrade.php
// Tests the UPGRADE like Postman does: admin login, admin-only protection, two accounts booking the same slot,
// suspension, penalties, reviews, auto-flagging and moderation. It uses temporary accounts and removes them at the end.
// Needs database/upgrade.sql to be imported first.
require __DIR__ . '/api/includes/bootstrap.php';
require __DIR__ . '/api/includes/extras.php';
header_remove('Content-Type');
header('Content-Type: text/html; charset=utf-8');

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/api/';
function call(string $method, string $path, ?array $body = null, ?string $token = null): array {
    global $base;
    $h = "Accept: application/json\r\n";
    if ($body !== null) { $h .= "Content-Type: application/json\r\n"; }
    if ($token) { $h .= "Authorization: Bearer $token\r\n"; }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $h, 'ignore_errors' => true, 'timeout' => 20, 'content' => $body !== null ? json_encode($body) : '']]);
    $raw = @file_get_contents($base . $path, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) { $status = (int)$m[1]; }
    $j = $raw !== false ? json_decode($raw, true) : null;
    return [$status, is_array($j) ? $j : [], $raw === false ? 'no response' : substr($raw, 0, 160)];
}
$results = [];
function check(string $n, bool $ok, string $d = ''): void { global $results; $results[] = [$n, $ok, $d]; }

$pdo = db();
$stamp = time();
$pw = 'SelfTest@123';
$date = (new DateTime('now', app_tz()))->modify('+4 days')->format('Y-m-d');
$room = 7;

// --- admin
[$s, $j] = call('POST', 'auth/login.php', ['email' => 'admin@coworkspace.com', 'password' => 'Admin@123']);
check('Seeded admin can log in (role = admin)', $s === 200 && ($j['data']['user']['role'] ?? '') === 'admin', "HTTP $s " . ($j['message'] ?? ''));
$admin = $j['data']['token'] ?? null;

// --- two normal accounts
[$s, $j] = call('POST', 'auth/register.php', ['name' => 'Test Alpha', 'email' => "alpha_$stamp@example.test", 'password' => $pw]);
$A = $j['data']['token'] ?? null; $aId = $j['data']['user']['id'] ?? 0;
[$s, $j] = call('POST', 'auth/register.php', ['name' => 'Test Beta', 'email' => "beta_$stamp@example.test", 'password' => $pw]);
$B = $j['data']['token'] ?? null; $bId = $j['data']['user']['id'] ?? 0;
check('Two normal accounts created', $A && $B);

// --- admin-only protection
[$s, $j] = call('GET', 'admin/overview.php', null, $A);
check('Normal user is refused by admin API (403)', $s === 403, "HTTP $s " . ($j['error_code'] ?? ''));
[$s, $j] = call('GET', 'admin/overview.php');
check('No login is refused by admin API (401)', $s === 401, "HTTP $s");
[$s, $j] = call('GET', 'admin/overview.php', null, $admin);
check('Admin sees the dashboard numbers', $s === 200 && isset($j['data']['stats']['users']), "HTTP $s " . ($j['message'] ?? ''));
[$s, $j] = call('GET', 'admin/database.php?table=users', null, $admin);
$leak = strpos(json_encode($j), 'password_hash') !== false;
check('Database viewer works and never shows password hashes', $s === 200 && !$leak && ($j['data']['read_only'] ?? false), "HTTP $s");
[$s, $j] = call('GET', 'admin/database.php?table=auth_sessions', null, $admin);
check('Database viewer refuses tables that are not whitelisted (404)', $s === 404, "HTTP $s");

// --- two accounts, same slot
[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => $room, 'date' => $date, 'time' => '10:00', 'hours' => 2, 'guests' => 4], $A);
check('Account A books the room', $s === 201, "HTTP $s " . ($j['message'] ?? ''));
$refA = $j['data']['booking']['booking_ref'] ?? '';
[$s, $j] = call('GET', "rooms/slots.php?room_id=$room&date=$date", null, $B);
$booked = array_filter($j['data']['slots'] ?? [], fn($x) => in_array($x['time'], ['10:00', '11:00'], true) && $x['state'] === 'booked');
check('Account B sees 10:00 and 11:00 as Booked', $s === 200 && count($booked) === 2, "HTTP $s booked slots: " . count($booked));
[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => $room, 'date' => $date, 'time' => '11:00', 'hours' => 1, 'guests' => 2], $B);
check('Account B cannot book the same time (409)', $s === 409, "HTTP $s " . ($j['error_code'] ?? ''));
[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => $room, 'date' => $date, 'time' => '12:00', 'hours' => 1, 'guests' => 2], $B);
check('Account B can book the next free hour', $s === 201, "HTTP $s " . ($j['message'] ?? ''));

// --- history, penalties, suspension
[$s, $j] = call('GET', 'bookings/history.php', null, $A);
check('Bigger My Bookings data (history.php) shows the booking as CONFIRMED', $s === 200 && ($j['data']['bookings'][0]['status'] ?? '') === 'CONFIRMED', "HTTP $s");
[$s, $j] = call('POST', 'admin/booking_action.php', ['booking_ref' => $refA, 'action' => 'no_show'], $admin);
check('Admin cannot mark a future booking as no-show (409)', $s === 409, "HTTP $s " . ($j['error_code'] ?? ''));
[$s, $j] = call('POST', 'admin/penalty_action.php', ['action' => 'issue', 'user_id' => $bId, 'type' => 'MISCONDUCT', 'reason' => 'Self test penalty', 'points' => 3], $admin);
check('Admin issues a penalty (3 points, suggests suspension)', $s === 201 && ($j['data']['suggest_suspend'] ?? false), "HTTP $s " . ($j['message'] ?? ''));
$penId = $j['data']['penalty_id'] ?? 0;
[$s, $j] = call('POST', 'admin/user_action.php', ['user_id' => $bId, 'action' => 'suspend', 'reason' => 'Self test'], $admin);
check('Admin suspends account B', $s === 200, "HTTP $s " . ($j['message'] ?? ''));
[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => $room, 'date' => $date, 'time' => '15:00', 'hours' => 1, 'guests' => 2], $B);
check('Suspended account B cannot book (403 ACCOUNT_SUSPENDED)', $s === 403 && ($j['error_code'] ?? '') === 'ACCOUNT_SUSPENDED', "HTTP $s " . ($j['error_code'] ?? ''));
[$s, $j] = call('GET', 'account/status.php', null, $B);
check('Account B can read its own suspended status', $s === 200 && ($j['data']['account']['suspended'] ?? false), "HTTP $s");
[$s, $j] = call('POST', 'admin/penalty_action.php', ['action' => 'waive', 'penalty_id' => $penId, 'note' => 'test'], $admin);
check('Admin waives the penalty', $s === 200, "HTTP $s " . ($j['message'] ?? ''));
[$s, $j] = call('POST', 'admin/user_action.php', ['user_id' => $bId, 'action' => 'unsuspend'], $admin);
check('Admin reactivates account B', $s === 200, "HTTP $s");
[$s, $j] = call('GET', "admin/users.php?id=$aId", null, $admin);
check('Admin sees the full history of account A', $s === 200 && count($j['data']['bookings'] ?? []) >= 1, "HTTP $s");

// --- reviews (a PAST booking is inserted directly because the website cannot book in the past)
$pastStart = (new DateTime('now', app_tz()))->modify('-2 days')->setTime(9, 0);
$pastEnd = (clone $pastStart)->modify('+2 hours');
$pdo->prepare('INSERT INTO bookings (booking_ref, user_id, room_id, start_time, end_time, hours, guests, total_price, contact_name, contact_email)
               VALUES (:r, :u, 5, :s, :e, 2, 2, 7600, \'Test Alpha\', :ce)')
    ->execute([':r' => 'SB-TST' . substr((string)$stamp, -4), ':u' => $aId, ':s' => db_dt($pastStart), ':e' => db_dt($pastEnd), ':ce' => "alpha_$stamp@example.test"]);
$pastRef = 'SB-TST' . substr((string)$stamp, -4);
[$s, $j] = call('POST', 'reviews/room.php', ['room_id' => $room, 'booking_ref' => $refA, 'rating' => 5, 'comment' => 'This should not be allowed yet.'], $A);
check('Review before the booking is completed is refused (403)', $s === 403, "HTTP $s " . ($j['error_code'] ?? ''));
[$s, $j] = call('POST', 'reviews/room.php', ['room_id' => 5, 'booking_ref' => $pastRef, 'rating' => 5, 'comment' => 'Wonderful hall, the microphones worked perfectly.'], $B);
check('Another account cannot review someone else\'s booking (404)', $s === 404, "HTTP $s");
[$s, $j] = call('POST', 'reviews/room.php', ['room_id' => 5, 'booking_ref' => $pastRef, 'rating' => 5, 'comment' => 'Wonderful hall, the microphones worked perfectly.'], $A);
check('Review after a completed booking is saved and visible', $s === 201 && ($j['data']['status'] ?? '') === 'visible', "HTTP $s " . ($j['message'] ?? ''));
[$s, $j] = call('POST', 'reviews/room.php', ['room_id' => 5, 'booking_ref' => $pastRef, 'rating' => 4, 'comment' => 'Trying to review the same booking twice.'], $A);
check('Second review for the same booking is refused (409)', $s === 409, "HTTP $s " . ($j['error_code'] ?? ''));
[$s, $j] = call('GET', 'reviews/room.php?room_id=5');
$mine = array_filter($j['data']['reviews'] ?? [], fn($r) => strpos($r['comment'], 'Wonderful hall') !== false);
check('The new review shows in the room\'s reviews and average', $s === 200 && count($mine) === 1 && ($j['data']['count'] ?? 0) >= 1, "HTTP $s count " . ($j['data']['count'] ?? 0));
[$s, $j] = call('GET', 'rooms/ratings.php');
check('Room ratings (for the room cards) include room 5', $s === 200 && ($j['data']['ratings']['5']['count'] ?? 0) >= 1, "HTTP $s");

// auto-flag: a second past booking with a spammy review
$pdo->prepare('INSERT INTO bookings (booking_ref, user_id, room_id, start_time, end_time, hours, guests, total_price, contact_name, contact_email)
               VALUES (:r, :u, 4, :s, :e, 2, 2, 1800, \'Test Alpha\', :ce)')
    ->execute([':r' => 'SB-TSU' . substr((string)$stamp, -4), ':u' => $aId, ':s' => db_dt($pastStart), ':e' => db_dt($pastEnd), ':ce' => "alpha_$stamp@example.test"]);
[$s, $j] = call('POST', 'reviews/room.php', ['room_id' => 4, 'booking_ref' => 'SB-TSU' . substr((string)$stamp, -4), 'rating' => 1, 'comment' => 'Visit www.free-money-now.com to get rich'], $A);
check('Review with a link is auto-flagged and not public', $s === 201 && ($j['data']['status'] ?? '') === 'flagged', "HTTP $s " . ($j['data']['status'] ?? ''));
$flaggedId = $j['data']['review_id'] ?? 0;
[$s, $j] = call('GET', 'reviews/room.php?room_id=4');
check('Flagged review is not in the public list', $s === 200 && count(array_filter($j['data']['reviews'] ?? [], fn($r) => (int)$r['id'] === (int)$flaggedId)) === 0, "HTTP $s");
[$s, $j] = call('GET', 'admin/reviews.php?status=flagged', null, $admin);
check('Admin sees the flagged review in moderation', $s === 200 && count(array_filter($j['data']['reviews'] ?? [], fn($r) => (int)$r['id'] === (int)$flaggedId)) === 1, "HTTP $s");
[$s, $j] = call('POST', 'admin/review_action.php', ['review_id' => $flaggedId, 'action' => 'restore'], $admin);
[$s2, $j2] = call('GET', 'reviews/room.php?room_id=4');
check('Admin restores it and it becomes public', $s === 200 && count(array_filter($j2['data']['reviews'] ?? [], fn($r) => (int)$r['id'] === (int)$flaggedId)) === 1, "HTTP $s");
[$s, $j] = call('POST', 'admin/review_action.php', ['review_id' => $flaggedId, 'action' => 'hide', 'reason' => 'spam'], $admin);
[$s2, $j2] = call('GET', 'reviews/room.php?room_id=4');
check('Admin hides it: gone from the public list and the average', $s === 200 && ($j2['data']['count'] ?? 1) === 0, "HTTP $s count " . ($j2['data']['count'] ?? '?'));
[$s, $j] = call('POST', 'admin/review_action.php', ['review_id' => $flaggedId, 'action' => 'delete'], $admin);
check('Admin deletes the review', $s === 200, "HTTP $s");

// no-show on the past booking
[$s, $j] = call('POST', 'admin/booking_action.php', ['booking_ref' => 'SB-TSU' . substr((string)$stamp, -4), 'action' => 'no_show', 'points' => 1], $admin);
check('Admin marks a started booking as no-show (+1 penalty)', $s === 200 && ($j['data']['status'] ?? '') === 'NO_SHOW' && isset($j['data']['penalty_id']), "HTTP $s " . ($j['message'] ?? ''));
[$s, $j] = call('GET', 'admin/penalties.php?status=ACTIVE&q=Test', null, $admin);
check('Penalties list shows the no-show penalty', $s === 200 && count($j['data']['penalties'] ?? []) >= 1, "HTTP $s");

// --- cleanup
try {
    foreach ([$aId, $bId] as $uid) {
        if (!$uid) { continue; }
        $pdo->prepare('DELETE FROM reviews WHERE user_id = :u')->execute([':u' => $uid]);
        $pdo->prepare('DELETE FROM penalties WHERE user_id = :u')->execute([':u' => $uid]);
        $pdo->prepare('DELETE FROM bookings WHERE user_id = :u')->execute([':u' => $uid]);
        $pdo->prepare('DELETE FROM users WHERE id = :u')->execute([':u' => $uid]);
    }
    $cleanup = 'Test data removed.';
} catch (Throwable $t) { $cleanup = 'Cleanup failed: ' . $t->getMessage(); }
$passed = count(array_filter($results, fn($r) => $r[1]));
$total = count($results);
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>CoWorkSpace upgrade self test</title>
<style>
body{font-family:Arial,sans-serif;max-width:900px;margin:32px auto;padding:0 16px;color:#14192b}
table{border-collapse:collapse;width:100%} td,th{border:1px solid #e3e6ef;padding:8px 10px;text-align:left;font-size:14px}
th{background:#f6f7fb} .pass{color:#137a45;font-weight:700} .fail{color:#b3261e;font-weight:700}
.banner{padding:14px 18px;border-radius:10px;font-weight:700;margin:16px 0}.good{background:#e6f7ee;color:#137a45}.bad{background:#fdeceb;color:#b3261e}
</style></head><body>
<h1>CoWorkSpace upgrade self test</h1>
<p>API base: <code><?= htmlspecialchars($base) ?></code></p>
<div class="banner <?= $passed === $total ? 'good' : 'bad' ?>"><?= $passed ?> of <?= $total ?> checks passed. <?= $passed === $total ? 'Everything works.' : 'See the FAIL rows below.' ?></div>
<table><tr><th>#</th><th>Check</th><th>Result</th><th>Details</th></tr>
<?php foreach ($results as $i => $r): ?>
<tr><td><?= $i + 1 ?></td><td><?= htmlspecialchars($r[0]) ?></td><td class="<?= $r[1] ? 'pass' : 'fail' ?>"><?= $r[1] ? 'PASS' : 'FAIL' ?></td><td><?= htmlspecialchars($r[2]) ?></td></tr>
<?php endforeach; ?>
</table>
<p><?= htmlspecialchars($cleanup) ?></p>
<?php if ($passed !== $total): ?><p>If the first checks fail: import database/upgrade.sql in phpMyAdmin first (and keep Apache + MySQL running).</p><?php endif; ?>
</body></html>
