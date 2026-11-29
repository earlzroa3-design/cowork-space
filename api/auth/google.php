<?php
// POST /api/auth/google.php   {"credential":"<Google ID token>"}
// Verifies the token Google gave the browser, then logs the person in (or creates their account).
// Works after you paste your Google client ID into config.php.
require __DIR__ . '/../includes/bootstrap.php';
method('POST');
$pdo = db();

$clientId = trim((string)cfg('google_client_id'));
if ($clientId === '') { err(503, 'GOOGLE_NOT_CONFIGURED', 'Add your Google client ID in config.php to turn on Google sign-in.'); }
$cred = trim((string)(body()['credential'] ?? ''));
if ($cred === '') { err(422, 'MISSING_FIELDS', 'Missing Google credential.'); }

// Ask Google to check the token's signature and expiry. Returns [httpStatus, decodedJson|null].
function google_tokeninfo(string $cred): array {
    $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($cred);
    $raw = false; $status = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 6]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
        $raw = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m)) { $status = (int)$m[1]; }
    }
    return [$status, ($raw !== false && $raw !== '') ? json_decode($raw, true) : null];
}

[$status, $g] = google_tokeninfo($cred);
if ($status === 0) {
    err(502, 'GOOGLE_UNREACHABLE', 'The server could not reach Google to check your sign-in. Check the internet connection (XAMPP: see the SSL note in GOOGLE-SETUP.md).');
}
if ($status !== 200 || !is_array($g)) {
    err(401, 'GOOGLE_FAILED', 'Google sign-in failed. Try again.');
}

// The token must be for OUR app, issued by Google, unexpired, with a verified email.
$issuerOk   = in_array($g['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true);
$audienceOk = hash_equals($clientId, (string)($g['aud'] ?? ''));
$verified   = in_array($g['email_verified'] ?? '', ['true', true, 1, '1'], true);
$notExpired = (int)($g['exp'] ?? 0) > time();
if (!$issuerOk || !$audienceOk || !$verified || !$notExpired || empty($g['email']) || !filter_var($g['email'], FILTER_VALIDATE_EMAIL)) {
    err(401, 'GOOGLE_FAILED', 'Google sign-in failed. Try again.');
}

$email = strtolower(trim($g['email']));
$key   = email_key($email);

$find = $pdo->prepare('SELECT * FROM users WHERE email_key = :k');
$find->execute([':k' => $key]);
$u = $find->fetch();

if (!$u) {
    $name = mb_substr(trim((string)($g['name'] ?? '')) ?: explode('@', $email)[0], 0, 100);
    try {
        $pdo->prepare("INSERT INTO users (name, email, email_key, password_hash, provider) VALUES (:n, :e, :k, NULL, 'google')")
            ->execute([':n' => $name, ':e' => $email, ':k' => $key]);
    } catch (PDOException $e) {
        // two sign-ins at the same moment: the other one created the account, so just load it
        $find->execute([':k' => $key]);
        if (!($u = $find->fetch())) { throw $e; }
    }
    if (!$u) { $u = ['id' => (int)$pdo->lastInsertId(), 'name' => $name, 'email' => $email, 'role' => 'user']; }
}

ok(['token' => token_issue($pdo, $u), 'user' => public_user($u)], 'Logged in with Google');
