<?php
function cfg(string $k) {
    static $c = null;
    if ($c === null) { $c = require __DIR__ . '/../../config.php'; }
    return $c[$k] ?? null;
}

// ---------- JSON responses: {"success": true|false, "message": "...", "data": {...}} ----------
function respond(int $code, array $payload): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}
function ok($data = [], string $message = 'OK', int $code = 200): void {
    respond($code, ['success' => true, 'message' => $message, 'data' => $data]);
}
function err(int $code, string $error, string $message, array $extra = []): void {
    respond($code, array_merge(['success' => false, 'error_code' => $error, 'message' => $message], $extra));
}

function cors(): void {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
}

function method(string ...$allowed): string {
    $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($m, $allowed, true)) { err(405, 'METHOD_NOT_ALLOWED', 'Use ' . implode(' or ', $allowed) . ' for this endpoint.'); }
    return $m;
}

// Reads JSON (Postman: Body -> raw -> JSON). Form-data / x-www-form-urlencoded also works.
function body(): array {
    $raw = file_get_contents('php://input');
    if ($raw !== false && trim($raw) !== '') {
        $d = json_decode($raw, true);
        if (!is_array($d)) { err(400, 'INVALID_JSON', 'The request body is not valid JSON.'); }
        return $d;
    }
    return $_POST;
}

// ---------- dates (everything is stored in the configured timezone) ----------
function app_tz(): DateTimeZone { return new DateTimeZone(cfg('timezone') ?: 'Asia/Manila'); }
function now_dt(): DateTime { return new DateTime('now', app_tz()); }
function parse_dt($v): ?DateTime {
    if (!is_string($v) || trim($v) === '') { return null; }
    try { $d = new DateTime($v, app_tz()); } catch (Exception $e) { return null; }
    $d->setTimezone(app_tz());
    return $d;
}
function db_dt(DateTime $d): string { return $d->format('Y-m-d H:i:s'); }

// ---------- email ----------
// Gmail ignores dots and +tags, so you@gmail.com, y.ou@gmail.com and you+x@gmail.com are one account.
function email_key(string $e): string {
    $e = strtolower(trim($e));
    $p = explode('@', $e);
    if (count($p) !== 2) { return $e; }
    if ($p[1] === 'gmail.com' || $p[1] === 'googlemail.com') {
        return str_replace('.', '', explode('+', $p[0])[0]) . '@gmail.com';
    }
    return $e;
}

// ---------- JWT (HS256) + database sessions ----------
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec(string $s): string { return base64_decode(strtr($s, '-_', '+/')); }

function jwt_encode(array $payload): string {
    $h = b64u(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $b = b64u(json_encode($payload));
    return "$h.$b." . b64u(hash_hmac('sha256', "$h.$b", cfg('jwt_secret'), true));
}
function jwt_decode(string $t): ?array {
    $p = explode('.', $t);
    if (count($p) !== 3) { return null; }
    if (!hash_equals(b64u(hash_hmac('sha256', $p[0] . '.' . $p[1], cfg('jwt_secret'), true)), $p[2])) { return null; }
    $d = json_decode(b64u_dec($p[1]), true);
    return (is_array($d) && ($d['exp'] ?? 0) >= time()) ? $d : null;
}

function token_issue(PDO $pdo, array $user): string {
    $jti = bin2hex(random_bytes(16));
    $exp = time() + 3600 * (int)cfg('token_hours');
    $pdo->prepare('INSERT INTO auth_sessions (session_id, user_id, expires_at, user_agent) VALUES (:j, :u, :e, :ua)')
        ->execute([':j' => $jti, ':u' => $user['id'], ':e' => date('Y-m-d H:i:s', $exp),
                   ':ua' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200)]);
    return jwt_encode(['sub' => (int)$user['id'], 'jti' => $jti, 'iat' => time(), 'exp' => $exp]);
}

function auth_header(): string {
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) {
        if (!empty($_SERVER[$k])) { return $_SERVER[$k]; }
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) { if (strtolower($k) === 'authorization') { return $v; } }
    }
    return '';
}

function current_user(PDO $pdo, bool $required = true): ?array {
    if (!preg_match('/^Bearer\s+(.+)$/i', auth_header(), $m)) {
        if ($required) { err(401, 'NOT_LOGGED_IN', 'Please log in first (send the header Authorization: Bearer <token>).'); }
        return null;
    }
    $p = jwt_decode(trim($m[1]));
    $row = null;
    if ($p) {
        $st = $pdo->prepare('SELECT u.id, u.name, u.email, u.role, u.provider, s.session_id, s.expires_at, s.revoked
                             FROM auth_sessions s JOIN users u ON u.id = s.user_id WHERE s.session_id = :j');
        $st->execute([':j' => $p['jti'] ?? '']);
        $row = $st->fetch();
    }
    if (!$row || (int)$row['revoked'] === 1 || strtotime($row['expires_at']) < time()) {
        if ($required) { err(401, 'SESSION_INVALID', 'Your session has ended. Please log in again.'); }
        return null;
    }
    return $row;
}

function public_user(array $u): array {
    return ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'] ?? 'user'];
}

// ---------- rooms ----------
function room_row(array $r): array {
    return [
        'id' => (int)$r['id'], 'name' => $r['name'], 'type' => $r['type'], 'seats' => (int)$r['seats'],
        'size_sqm' => (int)$r['size_sqm'], 'size' => (int)$r['size_sqm'] . ' m²',
        'price_per_hour' => (float)$r['price_per_hour'], 'image' => $r['image'], 'gradient' => $r['gradient'],
        'amenities' => json_decode($r['amenities'] ?: '[]', true) ?: [],
    ];
}

function booking_ref(PDO $pdo): string {
    $chk = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE booking_ref = :r');
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($i = 0; $i < 10; $i++) {
        $ref = 'SB-';
        for ($k = 0; $k < 6; $k++) { $ref .= $chars[random_int(0, strlen($chars) - 1)]; }
        $chk->execute([':r' => $ref]);
        if ((int)$chk->fetchColumn() === 0) { return $ref; }
    }
    throw new RuntimeException('Could not create a booking reference.');
}
