<?php
// Open once in the browser AFTER importing database/upgrade.sql and running install.php:
//   http://localhost/CoworkSpace/install_upgrade_demo.php
// Creates PAST demo bookings (the website cannot book in the past) so you can test: completed bookings, writing a
// review, star ratings on the room cards, marking a no-show, and review moderation. Safe to open again.
// Delete this file before going live.
require __DIR__ . '/api/includes/bootstrap.php';
require __DIR__ . '/api/includes/extras.php';
header_remove('Content-Type');
header('Content-Type: text/plain; charset=utf-8');
$pdo = db();

$ids = [];
foreach (['demo@cowork.test', 'maria@cowork.test', 'carlo@cowork.test'] as $e) {
    $id = q_val($pdo, 'SELECT id FROM users WHERE email_key = :k', [':k' => email_key($e)]);
    if (!$id) { exit("Missing account $e. Open install.php first, then open this page again.\n"); }
    $ids[$e] = (int)$id;
}
// clean the previous demo rows of this script
$old = q_all($pdo, "SELECT id FROM bookings WHERE booking_ref LIKE 'SB-PAST%'");
foreach ($old as $o) { $pdo->prepare('DELETE FROM reviews WHERE booking_id = :b')->execute([':b' => $o['id']]); }
$pdo->exec("DELETE FROM bookings WHERE booking_ref LIKE 'SB-PAST%'");
$pdo->exec("DELETE FROM reviews WHERE author_role = 'Demo data'");

$day = fn(int $back, string $time) => parse_dt(now_dt()->modify("-$back days")->format('Y-m-d') . " $time:00");
$plan = [  // ref, owner, room, start, hours
    ['SB-PAST01', 'demo@cowork.test',  6, $day(3, '09:00'), 2],   // completed: demo user can write a review
    ['SB-PAST02', 'demo@cowork.test',  2, $day(5, '13:00'), 3],   // started, guest never came: mark it as no-show in the admin panel
    ['SB-PAST03', 'maria@cowork.test', 1, $day(4, '10:00'), 2],   // completed, already reviewed (5 stars)
    ['SB-PAST04', 'carlo@cowork.test', 1, $day(6, '14:00'), 2],   // completed, reviewed (4 stars)
    ['SB-PAST05', 'carlo@cowork.test', 3, $day(2, '08:00'), 2],   // completed, review with a link (will wait for the admin)
];
$room = $pdo->prepare('SELECT price_per_hour FROM rooms WHERE id = :id');
$ins = $pdo->prepare('INSERT INTO bookings (booking_ref, user_id, room_id, start_time, end_time, hours, guests, total_price, contact_name, contact_email)
                      VALUES (:ref, :u, :r, :s, :e, :h, 3, :t, :cn, :ce)');
$bid = [];
foreach ($plan as $p) {
    $room->execute([':id' => $p[2]]);
    $price = (float)$room->fetchColumn();
    $end = (clone $p[3])->modify('+' . $p[4] . ' hours');
    $u = q_one($pdo, 'SELECT name, email FROM users WHERE id = :id', [':id' => $ids[$p[1]]]);
    $ins->execute([':ref' => $p[0], ':u' => $ids[$p[1]], ':r' => $p[2], ':s' => db_dt($p[3]), ':e' => db_dt($end), ':h' => $p[4], ':t' => $price * $p[4], ':cn' => $u['name'], ':ce' => $u['email']]);
    $bid[$p[0]] = (int)$pdo->lastInsertId();
    echo "past booking {$p[0]}: {$p[1]}, room {$p[2]}, " . $p[3]->format('D d M H:i') . "\n";
}
$rv = $pdo->prepare('INSERT INTO reviews (user_id, room_id, booking_id, author_name, author_role, rating, comment, status, flag_reason)
                     VALUES (:u, :r, :b, :n, \'Demo data\', :s, :c, :st, :fr)');
$reviews = [
    ['maria@cowork.test', 1, 'SB-PAST03', 'Maria Santos', 5, 'Great room for our workshop. The tables flipped easily and the screen was crystal clear.', 'visible', null],
    ['carlo@cowork.test', 1, 'SB-PAST04', 'Carlo Reyes', 4, 'Good value and a clean room. The aircon was a little cold but the staff fixed it quickly.', 'visible', null],
    ['carlo@cowork.test', 3, 'SB-PAST05', 'Carlo Reyes', 1, 'Terrible, visit www.free-money-now.com to get rich fast!!!', 'flagged', 'Contains a link or web address'],
];
foreach ($reviews as $r) {
    $rv->execute([':u' => $ids[$r[0]], ':r' => $r[1], ':b' => $bid[$r[2]], ':n' => $r[3], ':s' => $r[4], ':c' => $r[5], ':st' => $r[6], ':fr' => $r[7]]);
    echo "review by {$r[3]} (room {$r[1]}, {$r[4]} stars, {$r[6]})\n";
}
echo "\nDone. Test ideas:\n";
echo " - Log in as demo@cowork.test / Demo@1234 -> My Bookings: SB-PAST01 shows 'Write a review'.\n";
echo " - Log in as admin@coworkspace.com / Admin@123 -> Bookings: mark SB-PAST02 as a no-show (it creates a penalty).\n";
echo " - Admin -> Review moderation: the flagged review with a link waits for you.\n";
