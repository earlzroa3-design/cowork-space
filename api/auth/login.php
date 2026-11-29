<?php
// POST /api/auth/login.php   {"email":"...","password":"..."}
require __DIR__ . '/../includes/bootstrap.php';
method('POST');
$pdo = db();
$b = body();
$email = trim((string)($b['email'] ?? ''));
$pass  = (string)($b['password'] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '') { err(422, 'MISSING_FIELDS', 'Enter your email and password.'); }

$st = $pdo->prepare('SELECT * FROM users WHERE email_key = :k');
$st->execute([':k' => email_key($email)]);
$u = $st->fetch();
if (!$u) { err(404, 'NO_ACCOUNT', 'No account found. Sign up to get started.'); }
if ($u['password_hash'] === null) { err(400, 'GOOGLE_ACCOUNT', 'This account uses Google. Choose Continue with Google.'); }
if (!password_verify($pass, $u['password_hash'])) { err(401, 'WRONG_PASSWORD', 'Wrong password. Try again.'); }

ok(['token' => token_issue($pdo, $u), 'user' => public_user($u)], 'Logged in');
