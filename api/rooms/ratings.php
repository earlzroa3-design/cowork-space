<?php
// GET /api/rooms/ratings.php
// Average star rating and number of (visible) reviews for every active room. Used by the room cards.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('GET');
$pdo = db();
$out = [];
foreach (q_all($pdo, 'SELECT id FROM rooms WHERE is_active = 1 ORDER BY id') as $r) {
    $out[(string)$r['id']] = ['average' => 0, 'count' => 0];
}
foreach (q_all($pdo, "SELECT room_id, COUNT(*) AS n, AVG(rating) AS a FROM reviews
                      WHERE room_id IS NOT NULL AND status = 'visible' GROUP BY room_id") as $r) {
    $out[(string)$r['room_id']] = ['average' => round((float)$r['a'], 1), 'count' => (int)$r['n']];
}
ok(['ratings' => (object)$out]);
