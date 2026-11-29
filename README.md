# CoWorkSpace (homepage + login + MySQL database)

Your homepage (`index.html`) and your login page are now ONE website, connected to a MySQL database through a PHP API.
All your pictures (hero, cta, room1-6, d, room, rr) and your original homepage styling are kept.
Your untouched original files are in `original-files/` for reference.

## What is connected to the database

| On the website | Saved in MySQL table |
| --- | --- |
| Sign up form creates a REAL account | `users` (password stored hashed, never as plain text) |
| Log in / Log out | `auth_sessions` (logging out really ends the session) |
| Room cards, prices, seats, size, amenities, pictures | `rooms` (9 rooms from your homepage and login page) |
| Available / Booked badge, Search bar (date, time, guests, type) | `bookings` checked live for the chosen time |
| Booking form ("Confirm Booking") | `bookings` (reference like SB-XXXXXX, total price) |
| My Bookings + Cancel | `bookings` |
| Testimonials and "Share your experience" | `reviews` |
| Stats numbers | calculated from all of the above |

The login page opens on top of the homepage (Log in button, or when a visitor presses "Reserve this room" while logged out).
After login the navbar shows "Hi, Name", **My Bookings** and **Log out**.

## Run it on localhost (XAMPP)

1. Install XAMPP. Open the XAMPP Control Panel and **Start Apache** and **Start MySQL**.
2. Unzip this project and copy the folder **CoworkSpace** to `C:\xampp\htdocs\`
   (so this file exists: `C:\xampp\htdocs\CoworkSpace\index.html`).
3. In the Control Panel click **Admin** on the MySQL row (opens phpMyAdmin) -> **Import** tab -> **Choose File**
   -> `C:\xampp\htdocs\CoworkSpace\database\coworkspace.sql` -> **Go**.
   (Importing this file again resets the database.)
4. Open http://localhost/CoworkSpace/install.php  -> creates 3 sample accounts and demo bookings
   (so some rooms show as "Booked"). Sample password for all three: `Demo@1234`
   - demo@cowork.test  - maria@cowork.test  - carlo@cowork.test
5. Open http://localhost/CoworkSpace/selftest.php  -> it tests the whole API like Postman does and shows PASS / FAIL.
   You should see "19 of 19 checks passed" (or similar). If something fails, the table shows which step.
6. Open http://localhost/CoworkSpace/  and use the site. Or press **Sign up** and create your own real account.
   Check phpMyAdmin -> `coworkspace` -> `users` and you will see it saved.

The page needs internet only for the Google fonts. Open the site through `http://localhost/...`, not by double-clicking index.html.

## Test with Postman

1. Postman -> **Import** -> select both files from the `postman/` folder:
   `CoworkSpace.postman_collection.json` and `CoworkSpace.local.postman_environment.json`.
2. Choose the environment **CoWorkSpace Local** (top right). Its `baseUrl` is `http://localhost/CoworkSpace/api`.
3. Click the collection **CoWorkSpace API** -> **Run** -> **Run CoWorkSpace API**. All 18 requests must be green
   (they run in order: register, duplicate register fails, wrong password fails, login, me, rooms, booking, overlapping booking fails,
   my bookings, cancel, review, logout, token no longer works).
   Each request has automatic tests, so green means the database really saved and returned the data.
4. Or send one request by hand, e.g. `POST http://localhost/CoworkSpace/api/auth/register.php`, Body -> raw -> JSON:
   `{"name":"Juan Dela Cruz","email":"juan@gmail.com","password":"Passw0rd!1"}` -> Status `201 Created`,
   then check the new row in phpMyAdmin.

## API list (all return `{"success": true/false, "message": "...", "data": {...}}`)

| Method and URL (after `/api/`) | Login needed | What it does |
| --- | --- | --- |
| GET `health.php` | no | Checks PHP + MySQL |
| POST `auth/register.php` | no | `name, email, password` (8+ characters) -> creates account + token |
| POST `auth/login.php` | no | `email, password` -> token |
| GET `auth/me.php` | yes | Current user |
| POST `auth/logout.php` | yes | Ends the session in the database |
| GET `auth/google_config.php` | no | Says if Google sign-in is on + the public client ID |
| POST `auth/google.php` | no | Google sign-in (needs client ID in `config.php`) |
| GET `rooms/list.php?type&guests&date&time&hours` | no | Rooms with `available` true/false for that time |
| GET `rooms/show.php?id=1` | no | One room |
| POST `bookings/create.php` | yes | `room_id, date, time, hours, guests, notes` |
| GET `bookings/mine.php` | yes | My bookings |
| POST `bookings/cancel.php` | yes | `booking_ref` |
| GET / POST `reviews/index.php` | POST yes | List reviews / add review |
| GET `stats.php` | no | Homepage numbers |

Send the token as the header `Authorization: Bearer <token>` (Postman: Authorization tab -> Bearer Token).

## Folder map

| Path | What it is |
| --- | --- |
| `index.html` | The homepage (with the login page built in) |
| `css/style.css` | Your original homepage CSS + the login page CSS + small additions |
| `js/app.js` | Homepage and login logic (calls the API) |
| `images/` | Your pictures. To change a room picture, replace the file or change the `image` column of table `rooms` |
| `api/` | The PHP backend |
| `database/coworkspace.sql` | MySQL database (tables + 9 rooms + 3 reviews) |
| `config.php` | Database login (XAMPP default: root, empty password), timezone, secret key |
| `install.php`, `selftest.php` | Sample data and automatic test. Delete `install.php` before going live |
| `postman/` | Postman collection and environment |
| `original-files/` | Your original homepage and login files, untouched |

## Notes

- The homepage used React from the internet (unpkg). It is now plain JavaScript in `js/app.js`, so it loads faster and works on localhost
  without extra downloads. The design, sections and pictures are the same.
- Prices are shown and the total is saved with the booking, but there is no online payment.
- Your Features card "Calendar Sync" says bookings sync to Google and Outlook. That is not built; either remove the line or tell me and I can add an
  "Add to calendar" (.ics) download instead.
- "Continue with Google" is optional: paste your Google client ID in `config.php` only (the page reads it from the server). Full steps: `GOOGLE-SETUP.md`.
- Change `jwt_secret` in `config.php` before you present it online.

## If something goes wrong

- **Page opens but shows a red bar "Cannot reach the server":** Apache or MySQL is not running, or you opened the file directly. Use http://localhost/CoworkSpace/
- **selftest check 1 fails:** MySQL is not running, or step 3 (import) was skipped, or `config.php` has a different MySQL password.
- **Login works in the browser but Postman says "Please log in first":** the Authorization header was not sent. Use Authorization tab -> Bearer Token -> paste the token.
- **phpMyAdmin shows a 404 or will not open:** use the Admin button on the MySQL row in the XAMPP Control Panel.
