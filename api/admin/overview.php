<?php
// GET /api/admin/overview.php   (admin only)  -> numbers and recent activity for the dashboard
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('GET');
$pdo = db();
require_admin($pdo);
$now = db_dt(now_dt());
$today = now_dt()->format('Y-m-d');

$c = fn(string $sql, array $p = []) => (int)q_val($pdo, $sql, $p);
$stats = [
    'users'            => $c("SELECT COUNT(*) FROM users WHERE role = 'user'"),
    'admins'           => $c("SELECT COUNT(*) FROM users WHERE role = 'admin'"),
    'suspended_users'  => $c("SELECT COUNT(*) FROM users WHERE status = 'suspended'"),
    'rooms'            => $c('SELECT COUNT(*) FROM rooms WHERE is_active = 1'),
    'bookings_total'   => $c('SELECT COUNT(*) FROM bookings'),
    'bookings_today'   => $c("SELECT COUNT(*) FROM bookings WHERE status = 'CONFIRMED' AND DATE(start_time) = :d", [':d' => $today]),
    'upcoming'         => $c("SELECT COUNT(*) FROM bookings WHERE status = 'CONFIRMED' AND end_time >= :n", [':n' => $now]),
    'completed'        => $c("SELECT COUNT(*) FROM bookings WHERE status = 'CONFIRMED' AND end_time < :n", [':n' => $now]),
    'cancelled'        => $c("SELECT COUNT(*) FROM bookings WHERE status = 'CANCELLED'"),
    'no_shows'         => $c("SELECT COUNT(*) FROM bookings WHERE status = 'NO_SHOW'"),
    'active_penalties' => $c("SELECT COUNT(*) FROM penalties WHERE status = 'ACTIVE'"),
    'penalty_points'   => $c("SELECT COALESCE(SUM(points),0) FROM penalties WHERE status = 'ACTIVE'"),
    'reviews_total'    => $c('SELECT COUNT(*) FROM reviews'),
    'reviews_flagged'  => $c("SELECT COUNT(*) FROM reviews WHERE status = 'flagged'"),
    'reviews_hidden'   => $c("SELECT COUNT(*) FROM reviews WHERE status = 'hidden'"),
];
$stats['revenue_completed'] = (float)q_val($pdo, "SELECT COALESCE(SUM(total_price),0) FROM bookings WHERE status = 'CONFIRMED' AND end_time < :n", [':n' => $now]);

$recent = q_all($pdo, 'SELECT b.booking_ref, b.start_time, b.end_time, b.total_price, ' . eff_sql('b', ':n1') . ' AS display_status,
                              u.name AS user_name, r.name AS room_name
                       FROM bookings b JOIN users u ON u.id = b.user_id JOIN rooms r ON r.id = b.room_id
                       ORDER BY b.id DESC', [':n1' => $now], 8, 0);
$flagged = q_all($pdo, "SELECT id, author_name, rating, comment, flag_reason, created_at FROM reviews WHERE status = 'flagged' ORDER BY id DESC", [], 5, 0);
ok(['stats' => $stats, 'recent_bookings' => $recent, 'flagged_reviews' => $flagged]);
