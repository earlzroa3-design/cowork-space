<?php
// UPGRADE 2 core: policies (BR-CW-02/03/04), blackout dates, atomic booking, calendar events,
// audit log, waitlist, alternatives and the automatic release of unclaimed bookings.
// Load it AFTER bootstrap.php:   require_once __DIR__ . '/../includes/policy.php';
require_once __DIR__ . '/extras.php';

/** Thrown by make_booking(); callers turn it into err(...). */
class BookingError extends Exception {
    public int $http; public string $errorCode; public array $extra;
    public function __construct(int $http, string $errorCode, string $message, array $extra = []) {
        parent::__construct($message);
        $this->http = $http; $this->errorCode = $errorCode; $this->extra = $extra;
    }
}
function booking_fail(BookingError $e): void { err($e->http, $e->errorCode, $e->getMessage(), $e->extra); }

// ---------------------------------------------------------------- settings
function policy_defaults(): array {
    return [
        'advance_days' => 90, 'grace_minutes' => 15, 'checkin_early_minutes' => 15,
        'noshow_threshold' => 3, 'noshow_window_days' => 30,
        'max_hours_Boardroom' => 8, 'max_hours_Training' => 8, 'max_hours_Huddle' => 8, 'max_hours_Desk' => 10,
    ];
}
function settings_all(PDO $pdo, bool $reload = false): array {
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = policy_defaults();
        try {
            foreach ($pdo->query('SELECT k, v FROM settings')->fetchAll() as $r) {
                if (array_key_exists($r['k'], $cache)) { $cache[$r['k']] = (int)$r['v']; }
            }
        } catch (Throwable $t) { /* upgrade2.sql not imported yet: defaults are used */ }
    }
    return $cache;
}
function setting(PDO $pdo, string $k): int { return (int)(settings_all($pdo)[$k] ?? (policy_defaults()[$k] ?? 0)); }
function max_hours_for(PDO $pdo, string $type): int { return max(1, min(12, setting($pdo, 'max_hours_' . $type) ?: 8)); }

// ---------------------------------------------------------------- audit log
function audit(PDO $pdo, ?int $actor, string $action, string $entity, ?string $ref = null, array $detail = []): void {
    try {
        $pdo->prepare('INSERT INTO audit_logs (actor_id, action, entity, entity_ref, detail) VALUES (:a, :ac, :e, :r, :d)')
            ->execute([':a' => $actor, ':ac' => substr($action, 0, 50), ':e' => substr($entity, 0, 30), ':r' => $ref ? substr($ref, 0, 40) : null,
                       ':d' => $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null]);
    } catch (Throwable $t) { /* logging must never break a booking */ }
}

// ---------------------------------------------------------------- policy helpers
function blackout_reason(PDO $pdo, int $roomId, DateTime $start, DateTime $end): ?string {
    $sd = $start->format('Y-m-d');
    $ed = (clone $end)->modify('-1 second')->format('Y-m-d');
    try {
        $r = q_val($pdo, 'SELECT reason FROM blackout_dates WHERE (room_id IS NULL OR room_id = :r) AND date_from <= :ed AND date_to >= :sd LIMIT 1',
                   [':r' => $roomId, ':ed' => $ed, ':sd' => $sd]);
        return $r === null ? null : (string)$r;
    } catch (Throwable $t) { return null; }
}
function noshow_count(PDO $pdo, int $userId): int {
    $since = db_dt((now_dt())->modify('-' . setting($pdo, 'noshow_window_days') . ' days'));
    try {
        return (int)q_val($pdo, "SELECT COUNT(*) FROM bookings WHERE user_id = :u AND status IN ('NO_SHOW','RELEASED') AND start_time >= :s",
                          [':u' => $userId, ':s' => $since]);
    } catch (Throwable $t) {
        return (int)q_val($pdo, "SELECT COUNT(*) FROM bookings WHERE user_id = :u AND status = 'NO_SHOW' AND start_time >= :s", [':u' => $userId, ':s' => $since]);
    }
}
function block_if_noshow_restricted(PDO $pdo, int $userId): void {
    $limit = setting($pdo, 'noshow_threshold');
    if ($limit > 0 && noshow_count($pdo, $userId) >= $limit) {
        throw new BookingError(403, 'NOSHOW_RESTRICTED', 'Advance booking temporarily restricted due to no-shows.',
            ['spec_error_code' => 'BR-CW-04', 'no_shows_in_window' => noshow_count($pdo, $userId), 'window_days' => setting($pdo, 'noshow_window_days')]);
    }
}
function norm_key(string $s): string { return preg_replace('/[^a-z0-9]/', '', strtolower($s)); }
function amenities_match(array $amenities, array $needed): bool {
    foreach ($needed as $n) {
        $nk = norm_key((string)$n);
        if ($nk === '') { continue; }
        $hit = false;
        foreach ($amenities as $a) {
            $ak = norm_key((string)$a);
            if ($ak !== '' && (str_contains($ak, $nk) || str_contains($nk, $ak))) { $hit = true; break; }
        }
        if (!$hit) { return false; }
    }
    return true;
}

// ---------------------------------------------------------------- free rooms + alternatives
/** Active rooms free in [s,e), seating at least $guests, optionally limited to $types, best fit first. */
function free_rooms(PDO $pdo, DateTime $s, DateTime $e, int $guests, ?array $types = null, ?int $exclude = null, ?int $excludeBooking = null): array {
    $sql = "SELECT r.* FROM rooms r WHERE r.is_active = 1 AND r.seats >= :g";
    $par = [':g' => max(1, $guests), ':e' => db_dt($e), ':s' => db_dt($s)];
    if ($types) {
        $ph = [];
        foreach (array_values($types) as $i => $t) { $ph[] = ':t' . $i; $par[':t' . $i] = $t; }
        $sql .= ' AND r.type IN (' . implode(',', $ph) . ')';
    }
    if ($exclude) { $sql .= ' AND r.id <> :x'; $par[':x'] = $exclude; }
    $sql .= " AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.room_id = r.id AND b.status = 'CONFIRMED' AND b.start_time < :e AND b.end_time > :s";
    if ($excludeBooking) { $sql .= ' AND b.id <> :xb'; $par[':xb'] = $excludeBooking; }
    $sql .= ') ORDER BY (r.seats - :g2) ASC, r.price_per_hour ASC, r.id ASC';
    $par[':g2'] = max(1, $guests);
    // emulated prepares are OFF, so each named parameter may appear only once: expand repeats
    return q_all_multi($pdo, $sql, $par);
}
/** Like q_all(), but allows the same :name several times (it is renamed to :name__2, ...). */
function q_all_multi(PDO $pdo, string $sql, array $params): array {
    $count = [];
    $bind = [];
    $sql = preg_replace_callback('/:([A-Za-z_][A-Za-z0-9_]*)/', function ($m) use (&$count, &$bind, $params) {
        $name = ':' . $m[1];
        if (!array_key_exists($name, $params)) { return $m[0]; }
        $count[$name] = ($count[$name] ?? 0) + 1;
        $alias = $count[$name] === 1 ? $name : $name . '__' . $count[$name];
        $bind[$alias] = $params[$name];
        return $alias;
    }, $sql);
    $st = $pdo->prepare($sql);
    foreach ($bind as $k => $v) { $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR); }
    $st->execute();
    return $st->fetchAll();
}
function space_summary(array $r, DateTime $s, DateTime $e, bool $sameTime): array {
    return ['room_id' => (int)$r['id'], 'room_name' => $r['name'], 'type' => $r['type'], 'seats' => (int)$r['seats'],
            'start_time' => db_dt($s), 'end_time' => db_dt($e), 'same_time' => $sameTime];
}
/** Up to $limit alternatives: other free spaces at the same time first, then the same kind of space at a later hour. */
function find_alternatives(PDO $pdo, DateTime $s, DateTime $e, int $guests, ?array $types, ?int $excludeRoom = null, int $limit = 3, ?int $excludeBooking = null): array {
    $out = [];
    foreach (free_rooms($pdo, $s, $e, $guests, $types, $excludeRoom, $excludeBooking) as $r) {
        $out[] = space_summary($r, $s, $e, true);
        if (count($out) >= $limit) { return $out; }
    }
    $hours = max(1, (int)round(($e->getTimestamp() - $s->getTimestamp()) / 3600));
    for ($shift = 1; $shift <= 6 && count($out) < $limit; $shift++) {
        $s2 = (clone $s)->modify("+$shift hours");
        $e2 = (clone $s2)->modify("+$hours hours");
        if ($s2 < now_dt()) { continue; }
        foreach (free_rooms($pdo, $s2, $e2, $guests, $types, null, $excludeBooking) as $r) {
            $out[] = space_summary($r, $s2, $e2, false);
            break;
        }
    }
    return $out;
}

// ---------------------------------------------------------------- calendar events (BRD: written to the database)
function calendar_sync(PDO $pdo, int $bookingId, string $action): ?string {
    try {
        $b = q_one($pdo, 'SELECT b.*, r.name AS room_name, r.floor AS room_floor FROM bookings b JOIN rooms r ON r.id = b.room_id WHERE b.id = :id', [':id' => $bookingId]);
        if (!$b) { return null; }
        $uid = 'CAL-EVT-' . str_pad((string)$bookingId, 5, '0', STR_PAD_LEFT);
        $status = ($action === 'cancel') ? 'CANCELLED' : 'ACTIVE';
        $pdo->prepare('INSERT INTO calendar_events (booking_id, event_uid, summary, location, starts_at, ends_at, event_status)
                       VALUES (:b, :u, :s, :l, :st, :en, :es)
                       ON DUPLICATE KEY UPDATE summary = VALUES(summary), location = VALUES(location), starts_at = VALUES(starts_at),
                           ends_at = VALUES(ends_at), event_status = VALUES(event_status), sequence_no = sequence_no + 1')
            ->execute([':b' => $bookingId, ':u' => $uid, ':s' => 'CoWorkSpace: ' . $b['room_name'], ':l' => $b['room_name'] . ' (' . $b['room_floor'] . ')',
                       ':st' => $b['start_time'], ':en' => $b['end_time'], ':es' => $status]);
        return $uid;
    } catch (Throwable $t) {
        return null;   // ERR-CW-103: the booking stays confirmed; bookings/sweep.php retries missing events
    }
}
function retry_missing_calendar_events(PDO $pdo): int {
    $n = 0;
    try {
        $rows = q_all($pdo, "SELECT b.id FROM bookings b LEFT JOIN calendar_events c ON c.booking_id = b.id
                             WHERE b.status = 'CONFIRMED' AND b.end_time > :n AND c.id IS NULL LIMIT 50", [':n' => db_dt(now_dt())]);
        foreach ($rows as $r) { if (calendar_sync($pdo, (int)$r['id'], 'create')) { $n++; } }
    } catch (Throwable $t) { }
    return $n;
}
function ics_escape(string $s): string { return str_replace(["\\", ";", ",", "\r\n", "\n"], ["\\\\", "\\;", "\\,", "\\n", "\\n"], $s); }
function ics_utc(string $dbDt): string {
    $d = new DateTime($dbDt, app_tz());
    $d->setTimezone(new DateTimeZone('UTC'));
    return $d->format('Ymd\THis\Z');
}
function ics_build(array $b, ?string $attendee = null): string {
    $uid = ($b['event_uid'] ?? ('CAL-EVT-' . str_pad((string)$b['id'], 5, '0', STR_PAD_LEFT))) . '@coworkspace';
    $cancelled = (($b['status'] ?? 'CONFIRMED') !== 'CONFIRMED');
    $lines = [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//CoWorkSpace//Booking//EN', 'CALSCALE:GREGORIAN',
        'METHOD:' . ($cancelled ? 'CANCEL' : 'PUBLISH'),
        'BEGIN:VEVENT', 'UID:' . $uid, 'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . ics_utc($b['start_time']), 'DTEND:' . ics_utc($b['end_time']),
        'SUMMARY:' . ics_escape('CoWorkSpace: ' . $b['room_name']),
        'LOCATION:' . ics_escape($b['room_name'] . (isset($b['room_floor']) ? ' (' . $b['room_floor'] . ')' : '')),
        'DESCRIPTION:' . ics_escape('Booking ' . $b['booking_ref'] . ' - please check in within the grace period or the space is released.'),
        'SEQUENCE:' . (int)($b['sequence_no'] ?? 0),
        'STATUS:' . ($cancelled ? 'CANCELLED' : 'CONFIRMED'),
    ];
    if ($attendee) { $lines[] = 'ATTENDEE;CN=' . ics_escape($attendee) . ':mailto:' . $attendee; }
    $lines[] = 'END:VEVENT'; $lines[] = 'END:VCALENDAR';
    return implode("\r\n", $lines) . "\r\n";
}

// ---------------------------------------------------------------- waitlist
/** Called whenever a slot becomes free (cancel, release, reschedule). Notifies the first waiting person per window. */
function after_slot_freed(PDO $pdo, int $roomId, string $startDb, string $endDb): void {
    try {
        $rows = q_all($pdo, "SELECT * FROM waitlist_entries WHERE room_id = :r AND status = 'WAITING' AND start_time < :e AND end_time > :s AND start_time > :n ORDER BY created_at, id",
                      [':r' => $roomId, ':e' => $endDb, ':s' => $startDb, ':n' => db_dt(now_dt())]);
        $taken = [];
        foreach ($rows as $w) {
            foreach ($taken as [$ts, $te]) { if ($w['start_time'] < $te && $w['end_time'] > $ts) { continue 2; } }
            $busy = (int)q_val($pdo, "SELECT COUNT(*) FROM bookings WHERE room_id = :r AND status = 'CONFIRMED' AND start_time < :e AND end_time > :s",
                               [':r' => $roomId, ':e' => $w['end_time'], ':s' => $w['start_time']]);
            if ($busy > 0) { continue; }
            $pdo->prepare("UPDATE waitlist_entries SET status = 'NOTIFIED', notified_at = :t WHERE id = :id AND status = 'WAITING'")
                ->execute([':t' => db_dt(now_dt()), ':id' => $w['id']]);
            audit($pdo, null, 'waitlist.notified', 'waitlist', (string)$w['id'], ['user_id' => (int)$w['user_id'], 'room_id' => $roomId]);
            $taken[] = [$w['start_time'], $w['end_time']];
        }
    } catch (Throwable $t) { }
}

// ---------------------------------------------------------------- automatic release of unclaimed bookings (FR-SCH-11)
/** A CONFIRMED booking that is running now but was not checked in within the grace period is RELEASED. */
function release_expired(PDO $pdo): int {
    $n = 0;
    try {
        $now = now_dt();
        $cut = db_dt((clone $now)->modify('-' . setting($pdo, 'grace_minutes') . ' minutes'));
        $rows = q_all($pdo, "SELECT id, booking_ref, room_id, user_id, start_time, end_time FROM bookings
                             WHERE status = 'CONFIRMED' AND checked_in_at IS NULL AND start_time <= :cut AND end_time > :n LIMIT 100",
                      [':cut' => $cut, ':n' => db_dt($now)]);
        foreach ($rows as $r) {
            $st = $pdo->prepare("UPDATE bookings SET status = 'RELEASED' WHERE id = :id AND status = 'CONFIRMED' AND checked_in_at IS NULL");
            $st->execute([':id' => $r['id']]);
            if ($st->rowCount() > 0) {
                $n++;
                calendar_sync($pdo, (int)$r['id'], 'cancel');
                audit($pdo, null, 'booking.released', 'booking', $r['booking_ref'], ['reason' => 'not checked in within grace period', 'user_id' => (int)$r['user_id']]);
                after_slot_freed($pdo, (int)$r['room_id'], $r['start_time'], $r['end_time']);
            }
        }
    } catch (Throwable $t) { /* columns missing until upgrade2.sql is imported */ }
    return $n;
}

// ---------------------------------------------------------------- the booking engine
/**
 * Creates (or, with $reschedule, moves) one booking. All rules live here so that create, auto-assign,
 * recurring and reschedule behave the same. Throws BookingError.
 * $reschedule = ['id' => int, 'ref' => string] keeps the same booking_ref and updates its time.
 */
function make_booking(PDO $pdo, array $user, int $roomId, DateTime $start, int $hours, int $guests, string $notes,
                      string $name, string $email, ?string $seriesId = null, ?array $reschedule = null): array {
    if ($hours < 1 || $hours > 12) { throw new BookingError(422, 'INVALID_HOURS', 'Duration must be between 1 and 12 hours.'); }
    $now = now_dt();
    if ($start < $now) { throw new BookingError(422, 'PAST_TIME', 'The start time cannot be in the past.'); }
    $window = setting($pdo, 'advance_days');
    if ($window > 0 && $start->format('Y-m-d') > (clone $now)->modify("+$window days")->format('Y-m-d')) {
        throw new BookingError(422, 'BEYOND_WINDOW', 'Booking date exceeds the allowed window.', ['spec_error_code' => 'BR-CW-02', 'advance_days' => $window]);
    }
    block_if_noshow_restricted($pdo, (int)$user['id']);
    $end = (clone $start)->modify("+$hours hours");

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM rooms WHERE id = :id AND is_active = 1 FOR UPDATE');   // the lock = the atomic hold (FR-SCH-05)
        $st->execute([':id' => $roomId]);
        $room = $st->fetch();
        if (!$room) { throw new BookingError(404, 'ROOM_NOT_FOUND', 'Room not found.'); }
        if ($guests > (int)$room['seats']) { throw new BookingError(422, 'TOO_MANY_GUESTS', 'This room seats up to ' . (int)$room['seats'] . ' people.'); }
        $maxH = max_hours_for($pdo, $room['type']);
        if ($hours > $maxH) {
            throw new BookingError(422, 'INVALID_HOURS', 'The maximum booking for a ' . $room['type'] . ' is ' . $maxH . ' hours.', ['spec_error_code' => 'BR-CW-03', 'max_hours' => $maxH]);
        }
        $bo = blackout_reason($pdo, $roomId, $start, $end);
        if ($bo !== null) { throw new BookingError(409, 'BLACKOUT_DATE', 'This date is not available: ' . $bo, ['reason' => $bo]); }

        $excl = $reschedule ? (int)$reschedule['id'] : 0;
        $sql = "SELECT MAX(end_time) AS busy_until, COUNT(*) AS n FROM bookings WHERE room_id = :id AND status = 'CONFIRMED' AND start_time < :e AND end_time > :s";
        $par = [':id' => $roomId, ':e' => db_dt($end), ':s' => db_dt($start)];
        if ($excl) { $sql .= ' AND id <> :x'; $par[':x'] = $excl; }
        $st = $pdo->prepare($sql);
        $st->execute($par);
        $c = $st->fetch();
        if ((int)$c['n'] > 0) { throw new BookingError(409, 'ROOM_UNAVAILABLE', 'This room is already booked for that time. Please choose another time or room.', ['busy_until' => $c['busy_until']]); }

        $total = round((float)$room['price_per_hour'] * $hours, 2);
        if ($reschedule) {
            $old = q_one($pdo, 'SELECT room_id, start_time, end_time FROM bookings WHERE id = :id', [':id' => $excl]);
            $pdo->prepare("UPDATE bookings SET room_id = :r, start_time = :s, end_time = :e, hours = :h, guests = :g, total_price = :t, checked_in_at = NULL WHERE id = :id")
                ->execute([':r' => $roomId, ':s' => db_dt($start), ':e' => db_dt($end), ':h' => $hours, ':g' => $guests, ':t' => $total, ':id' => $excl]);
            $ref = $reschedule['ref']; $bookingId = $excl;
        } else {
            $ref = booking_ref($pdo);
            $pdo->prepare('INSERT INTO bookings (booking_ref, user_id, room_id, start_time, end_time, hours, guests, total_price, notes, contact_name, contact_email, series_id)
                           VALUES (:ref, :u, :r, :s, :e, :h, :g, :t, :n, :cn, :ce, :sr)')
                ->execute([':ref' => $ref, ':u' => $user['id'], ':r' => $roomId, ':s' => db_dt($start), ':e' => db_dt($end),
                           ':h' => $hours, ':g' => $guests, ':t' => $total, ':n' => $notes ?: null, ':cn' => $name, ':ce' => strtolower($email), ':sr' => $seriesId]);
            $bookingId = (int)$pdo->lastInsertId();
        }
        $pdo->commit();
    } catch (Throwable $t) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        if ($t instanceof BookingError && $t->errorCode === 'ROOM_UNAVAILABLE') {
            // ERR-CW-101 / ERR-CW-102: suggest up to 3 alternatives
            $rr = q_one($pdo, 'SELECT type FROM rooms WHERE id = :id', [':id' => $roomId]);
            $types = ($rr && $rr['type'] === 'Desk') ? ['Desk'] : ['Boardroom', 'Training', 'Huddle'];
            $t->extra['spec_error_code'] = 'ERR-CW-102';
            $t->extra['alternatives'] = find_alternatives($pdo, $start, $end, $guests, $types, $roomId, 3, $reschedule ? (int)$reschedule['id'] : null);
        }
        throw $t;
    }

    $eventId = calendar_sync($pdo, $bookingId, $reschedule ? 'update' : 'create');
    if ($reschedule && !empty($old)) { after_slot_freed($pdo, (int)$old['room_id'], $old['start_time'], $old['end_time']); }
    audit($pdo, (int)$user['id'], $reschedule ? 'booking.rescheduled' : 'booking.created', 'booking', $ref,
          ['room_id' => $roomId, 'start' => db_dt($start), 'end' => db_dt($end), 'series' => $seriesId]);
    try {   // a waiting entry for this window is now fulfilled
        $pdo->prepare("UPDATE waitlist_entries SET status = 'BOOKED' WHERE user_id = :u AND room_id = :r AND status IN ('WAITING','NOTIFIED') AND start_time < :e AND end_time > :s")
            ->execute([':u' => $user['id'], ':r' => $roomId, ':e' => db_dt($end), ':s' => db_dt($start)]);
    } catch (Throwable $t) { }

    $grace = setting($pdo, 'grace_minutes');
    return [
        'booking_ref' => $ref, 'status' => 'CONFIRMED',
        'room' => ['id' => $roomId, 'name' => $room['name'], 'type' => $room['type'], 'floor' => $room['floor'] ?? null],
        'start_time' => db_dt($start), 'end_time' => db_dt($end), 'hours' => $hours, 'guests' => $guests,
        'total_price' => $total, 'contact_email' => strtolower($email),
        'calendar_event_id' => $eventId, 'calendar_status' => $eventId ? 'SYNCED' : 'PENDING',
        'check_in_deadline' => db_dt((clone $start)->modify("+$grace minutes")),
    ];
}
