<?php
// GET  /api/reviews/index.php            -> latest reviews + average rating
// POST /api/reviews/index.php            -> {"rating":5,"comment":"...(10+ chars)","role":"optional"} (login required)
require __DIR__ . '/../includes/bootstrap.php';
$m = method('GET', 'POST');
$pdo = db();

if ($m === 'POST') {
    $user = current_user($pdo);
    $b = body();
    $rating = (int)($b['rating'] ?? 0);
    $comment = trim((string)($b['comment'] ?? ''));
    $role = substr(trim((string)($b['role'] ?? '')), 0, 100) ?: 'Member';
    if ($rating < 1 || $rating > 5) { err(422, 'INVALID_RATING', 'Choose a rating from 1 to 5.'); }
    if (mb_strlen($comment) < 10 || mb_strlen($comment) > 500) { err(422, 'INVALID_COMMENT', 'Write 10 to 500 characters.'); }
    require_once __DIR__ . '/../includes/extras.php';   // UPGRADE: links / bad words are flagged for the admin
    $flag = review_auto_flag($comment);
    $pdo->prepare('INSERT INTO reviews (user_id, author_name, author_role, rating, comment, status, flag_reason) VALUES (:u, :n, :r, :s, :c, :st, :fr)')
        ->execute([':u' => $user['id'], ':n' => $user['name'], ':r' => $role, ':s' => $rating, ':c' => $comment,
                   ':st' => $flag ? 'flagged' : 'visible', ':fr' => $flag]);
    ok(['review_id' => (int)$pdo->lastInsertId(), 'status' => $flag ? 'flagged' : 'visible'],
       $flag ? 'Thanks! Your review was sent to our moderators and will appear once approved.' : 'Thank you for your review', 201);
}

$rows = $pdo->query('SELECT id, author_name, author_role, rating, comment, created_at FROM reviews WHERE status = \'visible\' ORDER BY id DESC LIMIT 12')->fetchAll();
foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['rating'] = (int)$r['rating']; }
unset($r);
$avg = $pdo->query('SELECT AVG(rating) FROM reviews WHERE status = \'visible\'')->fetchColumn();
ok(['count' => count($rows), 'average_rating' => $avg === null ? 0 : round((float)$avg, 1), 'reviews' => $rows]);
