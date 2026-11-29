<?php
// POST /api/auth/logout.php   (header: Authorization: Bearer <token>)
// Marks the session as revoked in the database, so the token cannot be used again.
require __DIR__ . '/../includes/bootstrap.php';
method('POST');
$pdo = db();
$u = current_user($pdo);
$pdo->prepare('UPDATE auth_sessions SET revoked = 1 WHERE session_id = :j')->execute([':j' => $u['session_id']]);
ok([], 'Logged out');
