<?php
// Open in the browser: http://localhost/CoworkSpace/selftest.php
// Calls the real API like Postman does (register, login, book, cancel, logout...) and shows PASS / FAIL for each step.
// It creates a temporary test account and removes it at the end.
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
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'ignore_errors' => true, 'timeout' => 20,
        'content' => $body !== null ? json_encode($body) : '']]);
    $raw = @file_get_contents($base . $path, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) { $status = (int)$m[1]; }
    $json = $raw !== false ? json_decode($raw, true) : null;
    return [$status, is_array($json) ? $json : [], $raw === false ? 'no response' : substr($raw, 0, 200)];
}

$results = [];
function check(string $name, bool $pass, string $detail = ''): void {
    global $results;
    $results[] = [$name, $pass, $detail];
}

$email = 'selftest_' . time() . '@example.test';
$pass = 'SelfTest@123';
$token = null;
$ref = null;
$date = (new DateTime('now', app_tz()))->modify('+3 days')->format('Y-m-d');

[$s, $j, $raw] = call('GET', 'health.php');
check('Health: PHP can reach MySQL', $s === 200 && ($j['success'] ?? false), "HTTP $s " . ($j['message'] ?? $raw));

[$s, $j] = call('POST', 'auth/register.php', ['name' => 'Self Test', 'email' => $email, 'password' => $pass]);
check('Register a new account (saved in the database)', $s === 201 && ($j['success'] ?? false), "HTTP $s " . ($j['message'] ?? ''));
$token = $j['data']['token'] ?? null;

[$s, $j] = call('POST', 'auth/register.php', ['name' => 'Self Test', 'email' => $email, 'password' => $pass]);
check('Registering the same email again is refused (409)', $s === 409, "HTTP $s " . ($j['error_code'] ?? ''));

[$s, $j] = call('POST', 'auth/login.php', ['email' => $email, 'password' => 'wrong-password']);
check('Login with a wrong password is refused (401)', $s === 401, "HTTP $s " . ($j['error_code'] ?? ''));

[$s, $j] = call('POST', 'auth/login.php', ['email' => $email, 'password' => $pass]);
check('Login with the right password', $s === 200 && !empty($j['data']['token']), "HTTP $s " . ($j['message'] ?? ''));
$token = $j['data']['token'] ?? $token;

[$s, $j] = call('GET', 'auth/me.php', null, $token);
check('Current user (token accepted)', $s === 200 && ($j['data']['user']['email'] ?? '') === $email, "HTTP $s " . ($j['data']['user']['email'] ?? ($j['message'] ?? '')));

[$s, $j] = call('GET', 'rooms/list.php');
check('Rooms list comes from the database', $s === 200 && ($j['data']['count'] ?? 0) >= 1, "HTTP $s rooms: " . ($j['data']['count'] ?? 0));

[$s, $j] = call('GET', "rooms/list.php?date=$date&time=10:00&hours=2&guests=4");
check('Rooms list with date, time and guests (availability)', $s === 200 && isset($j['data']['rooms'][0]['available']), "HTTP $s rooms: " . ($j['data']['count'] ?? 0));

[$s, $j] = call('GET', 'stats.php');
check('Homepage stats', $s === 200 && isset($j['data']['rooms']), "HTTP $s");

[$s, $j] = call('GET', 'reviews/index.php');
check('Reviews list', $s === 200 && isset($j['data']['reviews']), "HTTP $s reviews: " . ($j['data']['count'] ?? 0));

[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => 6, 'date' => $date, 'time' => '10:00', 'hours' => 2, 'guests' => 4]);
check('Booking without logging in is refused (401)', $s === 401, "HTTP $s " . ($j['error_code'] ?? ''));

[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => 6, 'date' => $date, 'time' => '10:00', 'hours' => 2, 'guests' => 4, 'notes' => 'selftest'], $token);
check('Create a booking (saved in the database)', $s === 201 && !empty($j['data']['booking']['booking_ref']), "HTTP $s " . ($j['data']['booking']['booking_ref'] ?? ($j['message'] ?? '')));
$ref = $j['data']['booking']['booking_ref'] ?? null;

[$s, $j] = call('POST', 'bookings/create.php', ['room_id' => 6, 'date' => $date, 'time' => '11:00', 'hours' => 1, 'guests' => 2], $token);
check('Booking an already-booked slot is refused (409)', $s === 409, "HTTP $s " . ($j['error_code'] ?? ''));

[$s, $j] = call('GET', 'bookings/mine.php', null, $token);
$found = false;
foreach (($j['data']['bookings'] ?? []) as $b) { if (($b['booking_ref'] ?? '') === $ref) { $found = true; } }
check('My bookings shows the new booking', $s === 200 && $found, "HTTP $s bookings: " . ($j['data']['count'] ?? 0));

[$s, $j] = call('POST', 'bookings/cancel.php', ['booking_ref' => (string)$ref], $token);
check('Cancel the booking', $s === 200 && ($j['data']['status'] ?? '') === 'CANCELLED', "HTTP $s " . ($j['message'] ?? ''));

[$s, $j] = call('POST', 'reviews/index.php', ['rating' => 5, 'comment' => 'Automatic self test review.'], $token);
check('Add a review', $s === 201, "HTTP $s " . ($j['message'] ?? ''));

[$s, $j] = call('POST', 'auth/logout.php', [], $token);
check('Log out', $s === 200 && ($j['success'] ?? false), "HTTP $s " . ($j['message'] ?? ''));

[$s, $j] = call('GET', 'auth/me.php', null, $token);
check('Token stops working after logout (401)', $s === 401, "HTTP $s " . ($j['error_code'] ?? ''));

// ---- cleanup: remove the temporary test data
try {
    $pdo = db();
    $st = $pdo->prepare('SELECT id FROM users WHERE email = :e');
    $st->execute([':e' => $email]);
    $uid = $st->fetchColumn();
    if ($uid) {
        $pdo->prepare('DELETE FROM bookings WHERE user_id = :u')->execute([':u' => $uid]);
        $pdo->prepare('DELETE FROM reviews WHERE user_id = :u')->execute([':u' => $uid]);
        $pdo->prepare('DELETE FROM users WHERE id = :u')->execute([':u' => $uid]);   // sessions are removed automatically
    }
    $cleanup = 'Test data removed.';
} catch (Throwable $t) { $cleanup = 'Cleanup failed: ' . $t->getMessage(); }

$passed = count(array_filter($results, fn($r) => $r[1]));
$total = count($results);
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>CoWorkSpace self test</title>
<style>
body{font-family:Arial,sans-serif;max-width:860px;margin:32px auto;padding:0 16px;color:#14192b}
table{border-collapse:collapse;width:100%} td,th{border:1px solid #e3e6ef;padding:8px 10px;text-align:left;font-size:14px}
th{background:#f6f7fb} .pass{color:#137a45;font-weight:700} .fail{color:#b3261e;font-weight:700}
.banner{padding:14px 18px;border-radius:10px;font-weight:700;margin:16px 0}
.good{background:#e6f7ee;color:#137a45} .bad{background:#fdeceb;color:#b3261e}
</style></head><body>
<h1>CoWorkSpace self test</h1>
<p>API base: <code><?= htmlspecialchars($base) ?></code></p>
<div class="banner <?= $passed === $total ? 'good' : 'bad' ?>"><?= $passed ?> of <?= $total ?> checks passed. <?= $passed === $total ? 'Everything works.' : 'See the FAIL rows below.' ?></div>
<table><tr><th>#</th><th>Check</th><th>Result</th><th>Details</th></tr>
<?php foreach ($results as $i => $r): ?>
<tr><td><?= $i + 1 ?></td><td><?= htmlspecialchars($r[0]) ?></td><td class="<?= $r[1] ? 'pass' : 'fail' ?>"><?= $r[1] ? 'PASS' : 'FAIL' ?></td><td><?= htmlspecialchars($r[2]) ?></td></tr>
<?php endforeach; ?>
</table>
<p><?= htmlspecialchars($cleanup) ?></p>
<?php if ($passed !== $total): ?><p>If the first check fails, MySQL is not running or the database was not imported (see README steps 3 and 4).</p><?php endif; ?>
</body></html>
