<?php
// GET /api/account/status.php   (login required)
// Is my account active or suspended, and how many penalty points do I have?
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('GET');
$pdo = db();
$user = current_user($pdo);
ok(['account' => account_info($pdo, (int)$user['id'])]);
