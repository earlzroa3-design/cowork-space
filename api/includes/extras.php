<?php
// Helpers used by the UPGRADE files (admin panel, penalties, room reviews, suspension).
// Load it AFTER bootstrap.php:   require __DIR__ . '/../includes/extras.php';

// 3 or more active penalty points = the admin screen suggests suspending the account.
if (!defined('CWS_PENALTY_SUSPEND_AT')) { define('CWS_PENALTY_SUSPEND_AT', 3); }

// ---------- small query helpers (bind everything, LIMIT/OFFSET as integers) ----------
function q_all(PDO $pdo, string $sql, array $params = [], ?int $limit = null, ?int $offset = null): array {
    if ($limit !== null) { $sql .= ' LIMIT :cws_l OFFSET :cws_o'; }
    $st = $pdo->prepare($sql);
    foreach ($params as $k => $v) { $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR); }
    if ($limit !== null) { $st->bindValue(':cws_l', $limit, PDO::PARAM_INT); $st->bindValue(':cws_o', (int)$offset, PDO::PARAM_INT); }
    $st->execute();
    return $st->fetchAll();
}
function q_one(PDO $pdo, string $sql, array $params = []): ?array {
    $r = q_all($pdo, $sql, $params);
    return $r ? $r[0] : null;
}
function q_val(PDO $pdo, string $sql, array $params = []) {
    $r = q_one($pdo, $sql, $params);
    return $r ? array_values($r)[0] : null;
}
function paging(int $defaultPer = 15, int $maxPer = 100): array {
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per = (int)($_GET['per'] ?? $defaultPer);
    if ($per < 1) { $per = $defaultPer; }
    if ($per > $maxPer) { $per = $maxPer; }
    return [$page, $per, ($page - 1) * $per];
}
function page_meta(int $total, int $page, int $per): array {
    return ['total' => $total, 'page' => $page, 'per' => $per, 'pages' => max(1, (int)ceil($total / $per))];
}
function like_term(string $s): string { return '%' . addcslashes($s, '%_\\') . '%'; }

// A booking is stored as CONFIRMED / CANCELLED / NO_SHOW. A CONFIRMED booking whose end time has
// passed is shown as COMPLETED.
function eff_sql(string $alias, string $param): string {
    return "CASE WHEN $alias.status = 'CONFIRMED' AND $alias.end_time < $param THEN 'COMPLETED' ELSE $alias.status END";
}
function eff_status(array $b, string $nowDb): string {
    return ($b['status'] === 'CONFIRMED' && $b['end_time'] < $nowDb) ? 'COMPLETED' : $b['status'];
}

// ---------- admin ----------
// Every /api/admin/* file calls this first. The role is read from the database on every request.
function require_admin(PDO $pdo): array {
    $u = current_user($pdo);
    if (($u['role'] ?? 'user') !== 'admin') { err(403, 'FORBIDDEN', 'Administrator access only.'); }
    return $u;
}

// ---------- suspension and penalties ----------
function account_info(PDO $pdo, int $userId): array {
    $u = q_one($pdo, 'SELECT status, suspended_reason, suspended_at FROM users WHERE id = :id', [':id' => $userId]) ?: [];
    $p = q_one($pdo, "SELECT COALESCE(SUM(points),0) AS pts, COALESCE(SUM(fine),0) AS fines, COUNT(*) AS n FROM penalties WHERE user_id = :id AND status = 'ACTIVE'", [':id' => $userId]) ?: [];
    $ns = (int)q_val($pdo, "SELECT COUNT(*) FROM bookings WHERE user_id = :id AND status = 'NO_SHOW'", [':id' => $userId]);
    return [
        'status' => $u['status'] ?? 'active',
        'suspended' => (($u['status'] ?? 'active') === 'suspended'),
        'suspended_reason' => $u['suspended_reason'] ?? null,
        'suspended_at' => $u['suspended_at'] ?? null,
        'penalty_points' => (int)($p['pts'] ?? 0),
        'penalty_fines' => (float)($p['fines'] ?? 0),
        'active_penalties' => (int)($p['n'] ?? 0),
        'no_shows' => $ns,
    ];
}
function block_if_suspended(PDO $pdo, array $user): void {
    $a = account_info($pdo, (int)$user['id']);
    if ($a['suspended']) {
        $why = $a['suspended_reason'] ? ' Reason: ' . $a['suspended_reason'] : '';
        err(403, 'ACCOUNT_SUSPENDED', 'Your account is suspended, so you cannot make new bookings.' . $why . ' Please contact the CoWorkSpace administrator.');
    }
}

// ---------- reviews ----------
// Very simple filter: links and a short list of bad / scam words. Returns the reason, or null if the text looks fine.
function review_auto_flag(string $text): ?string {
    $t = mb_strtolower($text);
    if (preg_match('~(https?://|www\.|\b[a-z0-9-]+\.(com|net|org|ph|io|xyz|ru|cn|info|biz|link|top|shop)\b)~i', $t)) { return 'Contains a link or web address'; }
    if (preg_match('/(?<!\d)(?:\+?63|0)?9\d{9}(?!\d)|(?<!\d)\d{3}[\s-]\d{3}[\s-]\d{4}(?!\d)/', $t)) { return 'Contains a phone number'; }
    $bad = ['fuck', 'shit', 'bitch', 'bastard', 'asshole', 'dick', 'pussy', 'slut', 'whore', 'cunt', 'nigger', 'faggot',
            'putang', 'puta', 'gago', 'tangina', 'bobo', 'tarantado', 'ulol', 'pakyu', 'leche', 'buwisit',
            'scam', 'scammer', 'fraud', 'free money', 'click here', 'viagra', 'casino', 'bitcoin', 'crypto', 'whatsapp', 'telegram'];
    foreach ($bad as $w) {
        if (preg_match('/(?<![a-z])' . preg_quote($w, '/') . '/u', $t)) { return 'Contains a flagged word: ' . $w; }
    }
    if (preg_match('/(.)\1{9,}/u', $t)) { return 'Looks like spam (repeated characters)'; }
    return null;
}
