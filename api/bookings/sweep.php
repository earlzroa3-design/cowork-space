<?php
// GET /api/bookings/sweep.php   (public, safe to call often)
// Releases unclaimed bookings after the grace period and retries calendar events that are missing (ERR-CW-103).
// The booking page calls it every minute; you can also schedule it (Windows Task Scheduler / cron) to run every minute.
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('GET');
$pdo = db();
ok(['released' => release_expired($pdo), 'calendar_retried' => retry_missing_calendar_events($pdo), 'server_time' => db_dt(now_dt())]);
