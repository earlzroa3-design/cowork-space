<?php
// POST /api/auth/register.php   {"name":"...","email":"...","password":"...(8+ chars)"}
require __DIR__ . '/../includes/bootstrap.php';
method('POST');
$pdo = db();
$b = body();
$name  = trim((string)($b['name'] ?? ''));
$email = trim((string)($b['email'] ?? ''));
$pass  = (string)($b['password'] ?? '');

if (mb_strlen($name) < 2 || mb_strlen($name) > 100) { err(422, 'INVALID_NAME', 'Enter your full name.'); }
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) { err(422, 'INVALID_EMAIL', 'Enter a valid email address, like you@gmail.com.'); }
if (strlen($pass) < 8) { err(422, 'WEAK_PASSWORD', 'Use a password with at least 8 characters.'); }

$key = email_key($email);
$st = $pdo->prepare('SELECT 1 FROM users WHERE email_key = :k');
$st->execute([':k' => $key]);
if ($st->fetchColumn()) { err(409, 'EMAIL_EXISTS', 'An account with this email exists. Log in instead.'); }

$pdo->prepare("INSERT INTO users (name, email, email_key, password_hash, provider) VALUES (:n, :e, :k, :p, 'password')")
    ->execute([':n' => $name, ':e' => strtolower($email), ':k' => $key, ':p' => password_hash($pass, PASSWORD_DEFAULT)]);
$user = ['id' => (int)$pdo->lastInsertId(), 'name' => $name, 'email' => strtolower($email), 'role' => 'user'];

ok(['token' => token_issue($pdo, $user), 'user' => public_user($user)], 'Account created', 201);
