<?php
// Open once in the browser: http://localhost/CoworkSpace/install.php
// Creates 3 sample accounts and a few demo bookings (so some rooms show as booked right now).
// You can open it again any time to refresh the demo bookings. Delete it before you go live.
require __DIR__ . '/api/includes/bootstrap.php';
header_remove('Content-Type');
header('Content-Type: text/plain; charset=utf-8');
$pdo = db();

$accounts = [
    ['Demo Member',  'demo@cowork.test'],
    ['Maria Santos', 'maria@cowork.test'],
    ['Carlo Reyes',  'carlo@cowork.test'],
];
$password = 'Demo@1234';
$ids = [];
foreach ($accounts as $a) {
    $st = $pdo->prepare('SELECT id FROM users WHERE email_key = :k');
    $st->execute([':k' => email_key($a[1])]);
    $id = $st->fetchColumn();
    if ($id) { echo "exists:  {$a[1]}\n"; }
    else {
        $pdo->prepare("INSERT INTO users (name, email, email_key, password_hash, provider) VALUES (:n, :e, :k, :p, 'password')")
            ->execute([':n' => $a[0], ':e' => $a[1], ':k' => email_key($a[1]), ':p' => password_hash($password, PASSWORD_DEFAULT)]);
        $id = $pdo->lastInsertId();
        echo "created: {$a[1]}   password: $password\n";
    }
    $ids[$a[1]] = (int)$id;
}

// Demo bookings are owned by Maria and Carlo, so they never appear in the demo member's own list
$pdo->exec("DELETE FROM bookings WHERE booking_ref LIKE 'SB-DEMO%'");
$now = now_dt();
$hourStart = parse_dt($now->format('Y-m-d H') . ':00:00');
$tomorrow10 = parse_dt($now->format('Y-m-d') . ' 10:00:00')->modify('+1 day');
$plan = [
    // ref,        owner,            room, start,        hours
    ['SB-DEMO01', 'maria@cowork.test', 1, $hourStart,   2],   // booked now
    ['SB-DEMO02', 'carlo@cowork.test', 3, $hourStart,   3],   // booked now
    ['SB-DEMO03', 'maria@cowork.test', 4, $hourStart,   2],   // booked now
    ['SB-DEMO04', 'carlo@cowork.test', 2, $tomorrow10,  3],   // tomorrow
];
$room = $pdo->prepare('SELECT price_per_hour, seats FROM rooms WHERE id = :id');
$ins = $pdo->prepare('INSERT INTO bookings (booking_ref, user_id, room_id, start_time, end_time, hours, guests, total_price, contact_name, contact_email)
                      VALUES (:ref, :u, :r, :s, :e, :h, :g, :t, :cn, :ce)');
foreach ($plan as $p) {
    $room->execute([':id' => $p[2]]);
    $r = $room->fetch();
    $end = (clone $p[3])->modify('+' . $p[4] . ' hours');
    $owner = $accounts[array_search($p[1], array_column($accounts, 1))];
    $ins->execute([':ref' => $p[0], ':u' => $ids[$p[1]], ':r' => $p[2], ':s' => db_dt($p[3]), ':e' => db_dt($end), ':h' => $p[4],
                   ':g' => min(3, (int)$r['seats']), ':t' => (float)$r['price_per_hour'] * $p[4], ':cn' => $owner[0], ':ce' => $p[1]]);
    echo "demo booking: room {$p[2]}  " . $p[3]->format('D H:i') . ' to ' . $end->format('H:i') . "\n";
}
echo "\nDatabase connection OK.\nNext: open http://localhost/CoworkSpace/selftest.php to run the automatic check,\nthen open http://localhost/CoworkSpace/\n";
