<?php
// GET  /api/reviews/room.php?room_id=1&page=1&per=5      (login optional)
//      -> rating summary + visible reviews of that room. With a token it also says whether YOU can review it.
// POST /api/reviews/room.php   {"room_id":1,"booking_ref":"SB-XXXXXX","rating":5,"comment":"10+ characters"}   (login required)
//      -> only for a COMPLETED booking of that room that belongs to you, one review per booking.
// Reviews with links or bad words are saved as "flagged" and wait for an admin (they are not shown publicly).
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
$m = method('GET', 'POST');
$pdo = db();
$nowDb = db_dt(now_dt());

if ($m === 'POST') {
    $user = current_user($pdo);
    $b = body();
    $roomId = (int)($b['room_id'] ?? 0);
    $ref = trim((string)($b['booking_ref'] ?? ''));
    $rating = (int)($b['rating'] ?? 0);
    $comment = trim((string)($b['comment'] ?? ''));
    if ($roomId < 1 || $ref === '') { err(422, 'MISSING_FIELDS', 'Send room_id and booking_ref.'); }
    if ($rating < 1 || $rating > 5) { err(422, 'INVALID_RATING', 'Choose a rating from 1 to 5.'); }
    if (mb_strlen($comment) < 10 || mb_strlen($comment) > 500) { err(422, 'INVALID_COMMENT', 'Write 10 to 500 characters.'); }

    $bk = q_one($pdo, 'SELECT id, room_id, status, end_time FROM bookings WHERE booking_ref = :r AND user_id = :u', [':r' => $ref, ':u' => (int)$user['id']]);
    if (!$bk) { err(404, 'BOOKING_NOT_FOUND', 'Booking not found.'); }
    if ((int)$bk['room_id'] !== $roomId) { err(422, 'WRONG_ROOM', 'This booking is for a different room.'); }
    if (eff_status($bk, $nowDb) !== 'COMPLETED') { err(403, 'NOT_COMPLETED', 'You can review a room only after your booking is completed.'); }
    if (q_val($pdo, 'SELECT COUNT(*) FROM reviews WHERE booking_id = :b', [':b' => (int)$bk['id']]) > 0) { err(409, 'ALREADY_REVIEWED', 'You already reviewed this booking.'); }

    $flag = review_auto_flag($comment);
    $status = $flag ? 'flagged' : 'visible';
    try {
        $pdo->prepare('INSERT INTO reviews (user_id, room_id, booking_id, author_name, author_role, rating, comment, status, flag_reason)
                       VALUES (:u, :r, :b, :n, :ro, :s, :c, :st, :fr)')
            ->execute([':u' => $user['id'], ':r' => $roomId, ':b' => $bk['id'], ':n' => $user['name'], ':ro' => 'Verified guest',
                       ':s' => $rating, ':c' => $comment, ':st' => $status, ':fr' => $flag]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') { err(409, 'ALREADY_REVIEWED', 'You already reviewed this booking.'); }
        throw $e;
    }
    $id = (int)$pdo->lastInsertId();
    $msg = $flag ? 'Thanks! Your review was sent to our moderators and will appear once approved.' : 'Thank you for your review';
    ok(['review_id' => $id, 'status' => $status, 'review' => [
        'id' => $id, 'author_name' => $user['name'], 'rating' => $rating, 'comment' => $comment, 'created_at' => $nowDb]], $msg, 201);
}

$roomId = (int)($_GET['room_id'] ?? 0);
if ($roomId < 1) { err(422, 'INVALID_ROOM', 'Choose a room.'); }
$room = q_one($pdo, 'SELECT id, name FROM rooms WHERE id = :id', [':id' => $roomId]);
if (!$room) { err(404, 'ROOM_NOT_FOUND', 'Room not found.'); }
[$page, $per, $off] = paging(5, 20);

$sum = q_one($pdo, "SELECT COUNT(*) AS n, AVG(rating) AS a FROM reviews WHERE room_id = :r AND status = 'visible'", [':r' => $roomId]);
$dist = ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5' => 0];
foreach (q_all($pdo, "SELECT rating, COUNT(*) AS n FROM reviews WHERE room_id = :r AND status = 'visible' GROUP BY rating", [':r' => $roomId]) as $d) {
    $dist[(string)(int)$d['rating']] = (int)$d['n'];
}
$rows = q_all($pdo, "SELECT id, author_name, rating, comment, created_at FROM reviews
                     WHERE room_id = :r AND status = 'visible' ORDER BY id DESC", [':r' => $roomId], $per, $off);
foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['rating'] = (int)$r['rating']; }
unset($r);

$out = [
    'room' => ['id' => (int)$room['id'], 'name' => $room['name']],
    'average_rating' => (int)$sum['n'] ? round((float)$sum['a'], 1) : 0,
    'count' => (int)$sum['n'],
    'distribution' => $dist,
    'page' => page_meta((int)$sum['n'], $page, $per),
    'reviews' => $rows,
];
$me = current_user($pdo, false);
if ($me) {
    $el = q_all($pdo, "SELECT b.booking_ref, b.start_time, b.end_time FROM bookings b
                       WHERE b.user_id = :u AND b.room_id = :r AND b.status = 'CONFIRMED' AND b.end_time < :n
                         AND NOT EXISTS (SELECT 1 FROM reviews rv WHERE rv.booking_id = b.id)
                       ORDER BY b.start_time DESC", [':u' => (int)$me['id'], ':r' => $roomId, ':n' => $nowDb]);
    $out['can_review'] = count($el) > 0;
    $out['eligible_bookings'] = $el;
}
ok($out);
