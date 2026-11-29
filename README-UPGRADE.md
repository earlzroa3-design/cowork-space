# CoWorkSpace UPGRADE (admin panel, reviews, live availability, penalties)

Your original files were not rewritten. New features were ADDED in new files. Only 4 existing files received tiny additions (list at the bottom).

## Install (3 steps, nothing is deleted)
1. Start Apache + MySQL in XAMPP. Copy this folder over your old `C:\xampp\htdocs\CoworkSpace` (same folder name).
2. phpMyAdmin -> database `coworkspace` -> **Import** -> `database/upgrade.sql` -> Go.
   It only adds columns/tables, keeps all your data, and can be imported again safely.
   (Do NOT import `database/coworkspace.sql` again: that one resets the database.)
3. Optional test data: open `http://localhost/CoworkSpace/install.php`, then `install_upgrade_demo.php`
   (past bookings so you can test reviews and no-shows). Then open `selftest_upgrade.php` for an automatic PASS/FAIL check.

**Admin login** (normal login page of the website): `admin@coworkspace.com` / `Admin@123`. After login you are sent to `/admin/index.html`.

## What was added
| Your request | Where |
| --- | --- |
| Admin account on the website login | seeded in `upgrade.sql`; website redirects admins to `admin/index.html`; navbar shows "Admin Panel" |
| Admin sees the system database | Admin -> **Database viewer** (read-only, search, filter, sort, pages; no password hashes) |
| Admin: accounts, bookings, no-shows, penalties | Admin -> **Users** (full history per account), **Bookings** (mark no-show, undo, cancel), **Penalties** (issue/waive), suspend/reactivate |
| Admin reviews the reviews | Admin -> **Review moderation** (flag, hide, restore, delete; auto-flagged ones come first) |
| Admin tasks of the BRD/FRD/SRS | **Rooms** (add/edit/hide rooms), **Dashboard** (reports/numbers). See the note below |
| Bigger "My Bookings" | big cards with picture, date/time, price, status badge, View / Cancel / Write a review, filter chips |
| Stars + reviews before booking | stars and review count on every room card, **Details & reviews** page, and the 3 latest reviews inside the booking form |
| Booked by another account | hour-by-hour grid in the booking form, refreshes every 6 s; room cards refresh every 8 s; the server also blocks double booking (409) |
| Reviews database | table `reviews` (room_id, booking_id, rating, comment, status visible/flagged/hidden). New reviews appear right away |
| Penalties database | new table `penalties` |

Rules: only a COMPLETED booking can be reviewed (one review per booking). Reviews with links, phone numbers or bad words are saved as
*flagged*: they are hidden from the public until an admin restores them. "Completed" is not stored: a CONFIRMED booking whose end time passed is shown as COMPLETED.
Suspended users can log in but cannot create bookings (they see a red bar and a message). 3+ active penalty points: the admin screen suggests suspension.

## New files
`database/upgrade.sql` - `admin/index.html, admin.css, admin.js` - `css/extras.css` - `js/extras.js` - `install_upgrade_demo.php` - `selftest_upgrade.php`
- `postman/CoworkSpace.upgrade.postman_collection.json` - `api/includes/extras.php`
- `api/admin/` : overview, users, user_action, bookings, booking_action, penalties, penalty_action, reviews, review_action, rooms, room_save, database
- `api/rooms/` : slots, ratings - `api/reviews/room.php` - `api/bookings/history.php` - `api/account/status.php`

## New database parts (all via `upgrade.sql`)
- `users`: + `status` (active/suspended), `suspended_reason`, `suspended_at`  (`role` already existed)
- `bookings`: `status` now also allows `NO_SHOW`
- `reviews`: + `room_id`, `booking_id` (unique), `status`, `flag_reason`, `moderated_by`, `moderated_at`
- NEW `penalties`: user_id, booking_id, type, reason, points, fine, status (ACTIVE/WAIVED), created_by, created_at, waived_by, waived_at, waive_note

## New API (all JSON; header `Authorization: Bearer <token>`)
Import `postman/CoworkSpace.upgrade.postman_collection.json` with the same environment and press Run (33 requests with tests).
| Method + URL (after `/api/`) | Who | Example body / query |
| --- | --- | --- |
| GET `rooms/slots.php?room_id=7&date=2026-11-20` | public (token marks "mine") | hourly slots + busy ranges |
| GET `rooms/ratings.php` | public | average + count per room |
| GET `reviews/room.php?room_id=1&page=1&per=5` | public | summary, distribution, visible reviews |
| POST `reviews/room.php` | login | `{"room_id":6,"booking_ref":"SB-PAST01","rating":5,"comment":"10+ characters"}` |
| GET `bookings/history.php` | login | bookings with COMPLETED / NO_SHOW + review info |
| GET `account/status.php` | login | suspended? penalty points |
| GET `admin/overview.php` | admin | dashboard numbers |
| GET `admin/users.php?q=&status=&role=&page=` or `?id=5` | admin | list / one account with history |
| POST `admin/user_action.php` | admin | `{"user_id":5,"action":"suspend","reason":"..."}` (or `unsuspend`) |
| GET `admin/bookings.php?status=&q=&date=&page=` | admin | all bookings |
| POST `admin/booking_action.php` | admin | `{"booking_ref":"SB-XXXXXX","action":"no_show","points":1,"fine":0}` (or `undo_no_show`, `cancel`) |
| GET `admin/penalties.php` / POST `admin/penalty_action.php` | admin | `{"action":"issue","user_id":5,"type":"MISCONDUCT","reason":"...","points":2}` / `{"action":"waive","penalty_id":3}` |
| GET `admin/reviews.php?status=flagged` / POST `admin/review_action.php` | admin | `{"review_id":7,"action":"hide"}` (`flag`, `restore`, `delete`) |
| GET `admin/rooms.php` / POST `admin/room_save.php` | admin | add/edit/hide a room |
| GET `admin/database.php?table=bookings&q=&filter_col=status&filter_val=CONFIRMED` | admin | read-only viewer |

Every `admin/*` file checks the admin role on the server on every request (normal user = 403, no token = 401).
The admin HTML page itself is only a shell: without an admin token it shows no data and sends you back to the website.

## Test: two accounts, same room
1. Browser 1: log in as `maria@cowork.test` / `Demo@1234`, book "Obsidian Boardroom" tomorrow 10:00 for 2 hours.
2. Browser 2 (private window): log in as `carlo@cowork.test`, open the same room, pick the same date. 10:00 and 11:00 are red (Booked) and the Confirm button is disabled.
   If Carlo already had the form open, it turns red within 6 seconds without reloading. Forcing it through Postman returns `409 ROOM_UNAVAILABLE`.
3. Admin window: Users -> Maria shows the booking. After the time has passed you can mark it as no-show, which adds a penalty.

## Existing files that received small additions (everything else is byte-identical)
- `index.html`: +1 `<link>` (css/extras.css) and +1 `<script>` (js/extras.js). `js/app.js` and `css/style.css` are NOT changed; extras.js extends them.
- `api/bookings/create.php`: +2 lines, suspended accounts cannot book.
- `api/reviews/index.php`: the homepage list/average now count only `visible` reviews, and new homepage reviews get the auto-flag check.
- `api/stats.php`: the "Happy clients" average counts only `visible` reviews.

## Notes
- The BRD/FRD/SRS files were not inside the zip, so the admin functions follow a standard admin scope (users, bookings, penalties, reviews, rooms, reports).
  Send the documents and any missing admin requirement can be added.
- The project colors are crimson / navy / gold with Playfair headings (what your site already uses); the admin panel uses the same.
- Delete `install.php`, `install_upgrade_demo.php`, `selftest.php`, `selftest_upgrade.php` before going online, and change the admin password and `jwt_secret` in `config.php`.
