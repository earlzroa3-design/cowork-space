<?php
// GET /api/auth/me.php   (header: Authorization: Bearer <token>)
require __DIR__ . '/../includes/bootstrap.php';
method('GET');
$pdo = db();
ok(['user' => public_user(current_user($pdo))]);
