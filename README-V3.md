# CoWorkSpace UPGRADE 2 (BRD/FRD/SRS gap closing)

Adds everything the audit found missing. Existing files were kept; the booking rules were moved into one shared engine
(`api/includes/policy.php`) so create, auto-assign, recurring and reschedule all follow the same rules.
**Needs PHP 8.0+** (current XAMPP is fine).

## Install (2 steps)
1. Copy this folder over your old `C:\xampp\htdocs\CoworkSpace`.
2. phpMyAdmin -> `coworkspace` -> Import -> `database/upgrade2.sql` (after `upgrade.sql`). Safe to import twice. Keeps all data.
3. Test: `http://localhost/CoworkSpace/selftest_v3.php` (expects all PASS), then open `http://localhost/CoworkSpace/book.html`.
   Admin: log in as admin, then **Policies, floor plan & audit** (bottom of the admin sidebar) = `admin/policy.html`.

## Requirement coverage
| Requirement | Now |
| --- | --- |
| US-CW-101 instant booking, auto-assign | `POST api/bookings/auto_assign.php` (SRS body accepted: start_time/end_time ISO, attendees, equipment[]) |
| BR-CW-01 no overlap / ERR-CW-102 race | row lock in `make_booking()`; 409 + `alternatives` (max 3) |
| BR-CW-02 advance window | `BEYOND_WINDOW` 422, default 90 days, admin-configurable |
| BR-CW-03 max duration | per space type, admin-configurable |
| BR-CW-04 no-show restriction | automatic: 3 NO_SHOW/RELEASED in 30 days -> 403 `NOSHOW_RESTRICTED` (both numbers configurable) |
| ERR-CW-101 no match + 3 alternatives | auto-assign 409 `ERR-CW-101` |
| ERR-CW-103 calendar failure | booking stays confirmed, message says sync in progress, `bookings/sweep.php` retries missing events |
| ERR-CW-104 expired check-in | `bookings/checkin.php` -> HTTP 410 |
| US-CW-102 calendar | `calendar_events` row written on create/update/cancel (BRD) + `.ics` download (`bookings/ics.php`) |
| US-CW-103 admin policies | `admin/settings.php`, `admin/blackouts.php` + `admin/policy.html` |
| US-CW-104 guests | `bookings/invite.php` -> personal link `bookings/guest_ics.php?token=` (no account) |
| Check-in + auto-release after grace | in-app check-in; unclaimed running bookings become RELEASED and free the slot |
| Waitlist | `waitlist/join.php`, `mine.php`, `leave.php`; first in line is NOTIFIED when a slot is freed |
| Recurring | `bookings/recurring.php` (daily / weekdays / weekly, 2-12, skips unavailable dates) |
| Rescheduling | `bookings/reschedule.php` (keeps booking_ref) |
| Hot desks + floor plan | 12 desks added, `rooms/floorplan.php`, floor-plan UI in `book.html`, positions editable by admin |
| Audit logs | `audit_logs` table + `admin/audit.php` viewer |

## Decisions taken (change if your adviser disagrees)
- **Check-in is in-app (BRD)**, so there is no `qr_token`, and the SRS response omits it.
- **Calendar = database record + `.ics`**, not Google/Outlook two-way sync (BRD out of scope). Homepage text was corrected.
- Hot desks are separate from the homepage room list (they live on `book.html`). Prices are still display-only, no payments.
- Audit log is a MySQL table (the SRS says MongoDB; same data, simpler stack).

## Known limits (be honest in the defense)
- **Releasing unclaimed bookings** runs whenever any API call happens and every minute while `book.html` is open. For a real deployment schedule
  `http://localhost/CoworkSpace/api/bookings/sweep.php` every minute (Windows Task Scheduler / cron).
- Only bookings **running now** are auto-released; old past bookings are never changed (keeps your review/no-show demo data intact).
- No email is sent (XAMPP has no mail server). Guest links are shown for you to send.
- ERR-CW-103 has a simple retry (every sweep), not exponential backoff, because the calendar is a local table.
- Still open from the audit: security hardening (default `jwt_secret`, `Admin@123`, CORS `*`, no login rate limit) and updating the Postman collection for the new endpoints.
- This build was checked for syntax (JavaScript) and structure only. PHP was not available where it was written, so run `selftest_v3.php` first and report any red row.

## New / changed files
New: `database/upgrade2.sql`, `api/includes/policy.php`, `api/bookings/{auto_assign,checkin,reschedule,recurring,ics,invite,guest_ics,sweep,manage}.php`,
`api/waitlist/{join,mine,leave}.php`, `api/rooms/floorplan.php`, `api/admin/{settings,blackouts,audit,room_position}.php`,
`book.html`, `js/v3.js`, `css/v3.css`, `admin/policy.html`, `selftest_v3.php`.
Changed: `api/bookings/create.php` (now uses the shared engine, same inputs/error codes), `cancel.php`, `api/rooms/list.php` (+Desk type, hides desks from the homepage list),
`slots.php`, `api/admin/{booking_action,room_save,database,bookings}.php`, `admin/index.html` (+1 link), `admin/admin.js` and `js/extras.js` (RELEASED badge),
`index.html` (nav link + 3 corrected feature cards).
