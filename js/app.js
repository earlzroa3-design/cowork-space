/* CoWorkSpace homepage: rooms, booking, login/sign up, My Bookings and reviews.
   Everything comes from the PHP API in the /api folder (MySQL database). */

// If your API is somewhere else, set it here, e.g. const API_BASE = "http://localhost/CoworkSpace/api/";
const API_BASE = "";
const API = API_BASE || new URL("api/", document.baseURI).href;

const $ = (s, r = document) => r.querySelector(s);
const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
const peso = (n) => "₱" + Number(n).toLocaleString();
const pad = (n) => String(n).padStart(2, "0");
const dateStr = (d) => d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate());
const todayStr = () => dateStr(new Date());
// default search time = the next full hour (so the room cards show what is free soon)
const nextHour = () => { const d = new Date(); d.setMinutes(0, 0, 0); d.setHours(d.getHours() + 1); return d; };
const GOOGLE_CLIENT_ID_HINT = "Google sign-in is not set up yet. Add your Google client ID in config.php (see GOOGLE-SETUP.md).";

/* ---------------- state ---------------- */
const state = {
  token: localStorage.getItem("cws_token") || sessionStorage.getItem("cws_token") || null,
  user: null,
  rooms: [],
  allRooms: [],
  filters: { date: dateStr(nextHour()), time: pad(nextHour().getHours()) + ":00", guests: 4, type: "All", hours: 2 },
  pendingRoom: null,
};
try { state.user = JSON.parse(localStorage.getItem("cws_user") || sessionStorage.getItem("cws_user") || "null"); } catch (e) { state.user = null; }

function saveSession(token, user, remember = true) {
  clearSession();
  const store = remember ? localStorage : sessionStorage;
  store.setItem("cws_token", token);
  store.setItem("cws_user", JSON.stringify(user));
  state.token = token; state.user = user;
}
function clearSession() {
  ["cws_token", "cws_user"].forEach((k) => { localStorage.removeItem(k); sessionStorage.removeItem(k); });
  state.token = null; state.user = null;
}

/* ---------------- API helper ---------------- */
async function api(path, { method = "GET", body, query } = {}) {
  let url = API + path;
  if (query) url += "?" + new URLSearchParams(query).toString();
  const headers = { Accept: "application/json" };
  if (body !== undefined) headers["Content-Type"] = "application/json";
  if (state.token) headers["Authorization"] = "Bearer " + state.token;
  let res, json;
  try {
    res = await fetch(url, { method, headers, body: body !== undefined ? JSON.stringify(body) : undefined });
  } catch (e) {
    showBanner("Cannot reach the server. Start Apache and MySQL in XAMPP, then open http://localhost/CoworkSpace/");
    throw new Error("Cannot reach the server. Start Apache and MySQL in XAMPP.");
  }
  try { json = await res.json(); } catch (e) {
    showBanner("The server answered with an error (HTTP " + res.status + "). Check that the database was imported and open http://localhost/CoworkSpace/selftest.php");
    throw new Error("Unexpected server response (HTTP " + res.status + ").");
  }
  hideBanner();
  if (!res.ok || json.success === false) {
    // an old or revoked login: forget it
    if (res.status === 401 && state.token && ["SESSION_INVALID", "NOT_LOGGED_IN"].includes(json.error_code)) { clearSession(); renderNav(); renderReviewArea(); }
    const err = new Error(json.message || "Request failed (" + res.status + ")");
    err.data = json; err.status = res.status;
    throw err;
  }
  return json;
}

function showBanner(text) {
  let b = $("#banner");
  if (!b) { b = document.createElement("div"); b.id = "banner"; b.className = "banner"; document.body.prepend(b); }
  b.textContent = text;
}
function hideBanner() { const b = $("#banner"); if (b) b.remove(); }

function toast(msg) {
  const root = $("#toastRoot");
  root.innerHTML = '<div class="toast">' + esc(msg) + "</div>";
  clearTimeout(toast.t);
  toast.t = setTimeout(() => { root.innerHTML = ""; }, 3800);
}

/* ---------------- navbar ---------------- */
function renderNav() {
  const box = $("#navRight");
  if (state.user) {
    box.innerHTML =
      '<span class="hello">Hi, ' + esc(state.user.name.split(" ")[0]) + "</span>" +
      '<button class="btn btn-ghost" id="navBookings">My Bookings</button>' +
      '<button class="btn btn-primary" id="navLogout">Log out</button>';
    $("#navBookings").onclick = openMyBookings;
    $("#navLogout").onclick = doLogout;
  } else {
    box.innerHTML =
      '<button class="btn btn-ghost" id="navLogin">Log in</button>' +
      '<button class="btn btn-primary" id="navBook">Book Now</button>';
    $("#navLogin").onclick = () => openAuth("login");
    $("#navBook").onclick = () => $("#rooms").scrollIntoView({ behavior: "smooth" });
  }
}

async function doLogout() {
  try { await api("auth/logout.php", { method: "POST" }); } catch (e) { /* even if the server is unreachable, log out here */ }
  clearSession();
  renderNav(); renderReviewArea(); renderRooms();
  if (window.google && google.accounts && google.accounts.id) google.accounts.id.disableAutoSelect();
  toast("You have been logged out.");
}

window.addEventListener("scroll", () => $("#nav").classList.toggle("scrolled", window.scrollY > 40));

/* ---------------- stats ---------------- */
async function loadStats() {
  try {
    const s = (await api("stats.php")).data;
    const items = [[s.rooms, "Rooms Available"], [s.bookings, "Meetings Booked"], [s.happy_clients_pct ? s.happy_clients_pct + "%" : "—", "Happy Clients"], ["24/7", "Support"]];
    $("#stats").innerHTML = items.map(([b, t]) => '<div class="stat"><b>' + esc(b) + "</b><span>" + esc(t) + "</span></div>").join("");
  } catch (e) { /* the banner already explains */ }
}

/* ---------------- rooms ---------------- */
const TYPES = ["All", "Boardroom", "Training", "Huddle"];

function renderFilters() {
  $("#filters").innerHTML = TYPES.map((t) =>
    '<button class="chip' + (state.filters.type === t ? " active" : "") + '" data-type="' + t + '">' + t + "</button>").join("");
}
$("#filters").addEventListener("click", (e) => {
  const b = e.target.closest(".chip");
  if (!b) return;
  state.filters.type = b.dataset.type;
  $("#sType").value = b.dataset.type;
  renderFilters(); loadRooms();
});

function fmtWhen(dbStr) {
  const d = new Date(dbStr.replace(" ", "T"));
  const t = d.toLocaleTimeString([], { hour: "numeric", minute: "2-digit" });
  return d.toDateString() === new Date().toDateString() ? t : d.toLocaleDateString([], { month: "short", day: "numeric" }) + " " + t;
}

async function loadRooms() {
  const f = state.filters;
  try {
    const d = (await api("rooms/list.php", { query: { type: f.type, guests: f.guests || 0, date: f.date, time: f.time, hours: f.hours } })).data;
    state.rooms = d.rooms;
    $("#windowNote").textContent = "Availability shown for " + new Date(f.date + "T" + f.time).toLocaleString([], { dateStyle: "medium", timeStyle: "short" }) + ", " + f.hours + " hours.";
    renderRooms();
  } catch (e) { $("#roomList").innerHTML = '<div class="empty">' + esc(e.message) + "</div>"; }
}

function bg(r) { return "background-image:url(" + esc(r.image || "") + "), " + (r.gradient || "none"); }

function renderRooms() {
  const list = $("#roomList");
  if (!state.rooms.length) { list.innerHTML = '<div class="empty">No rooms match — try fewer guests or another type.</div>'; return; }
  list.innerHTML = state.rooms.map((r) =>
    '<article class="room">' +
      '<div class="img" style="' + bg(r) + '">' +
        '<span class="tag">' + esc(r.type) + "</span>" +
        '<span class="status ' + (r.available ? "free" : "busy") + '">' + (r.available ? "Available" : "Booked") + "</span>" +
        '<span class="price">' + peso(r.price_per_hour) + "/hr</span>" +
      "</div>" +
      '<div class="body"><h3>' + esc(r.name) + "</h3>" +
        '<div class="meta"><span>👥 ' + r.seats + " seats</span><span>📐 " + esc(r.size) + "</span></div>" +
        '<div class="amen">' + r.amenities.map((a) => "<span>" + esc(a) + "</span>").join("") + "</div>" +
        (r.available ? "" : '<div class="avail-note">Booked until ' + esc(fmtWhen(r.busy_until)) + "</div>") +
        '<button class="btn btn-primary" data-room="' + r.id + '"' + (r.available ? "" : " disabled") + ">" + (r.available ? "Reserve this room" : "Not available") + "</button>" +
      "</div></article>").join("");
}
$("#roomList").addEventListener("click", (e) => {
  const b = e.target.closest("button[data-room]");
  if (!b || b.disabled) return;
  reserve(state.rooms.find((r) => r.id === Number(b.dataset.room)));
});

function reserve(room) {
  if (!room) return;
  if (!state.user) { state.pendingRoom = room; toast("Please log in to book a room."); openAuth("login"); return; }
  openBooking(room);
}

/* search bar */
function syncSearchInputs() {
  $("#sDate").value = state.filters.date; $("#sTime").value = state.filters.time;
  $("#sGuests").value = state.filters.guests; $("#sType").value = state.filters.type;
}
$("#searchForm").addEventListener("submit", (e) => {
  e.preventDefault();
  state.filters.date = $("#sDate").value || todayStr();
  state.filters.time = $("#sTime").value || "09:00";
  state.filters.guests = Number($("#sGuests").value) || 1;
  state.filters.type = $("#sType").value;
  renderFilters();
  loadRooms().then(() => $("#rooms").scrollIntoView({ behavior: "smooth" }));
});

/* ---------------- booking modal ---------------- */
function openBooking(room) {
  const f = state.filters;
  const root = $("#modalRoot");
  root.innerHTML =
    '<div class="overlay" id="bkOverlay"><div class="modal">' +
      '<div class="mimg" style="' + bg(room) + '"><button class="close" id="bkClose" type="button">✕</button></div>' +
      '<form class="mbody" id="bkForm" novalidate>' +
        "<h3>" + esc(room.name) + "</h3>" +
        '<p style="color:var(--muted);font-size:.9rem">' + esc(room.type) + " • up to " + room.seats + " people</p>" +
        '<div class="row"><div class="field"><label>Date</label><input required type="date" id="bkDate" value="' + esc(f.date) + '"></div>' +
        '<div class="field"><label>Start time</label><input required type="time" id="bkTime" value="' + esc(f.time) + '"></div></div>' +
        '<div class="row"><div class="field"><label>Full name</label><input id="bkName" value="' + esc(state.user.name) + '"></div>' +
        '<div class="field"><label>Email</label><input type="email" id="bkEmail" value="' + esc(state.user.email) + '"></div></div>' +
        '<div class="row"><div class="field"><label>Duration (hours)</label><select id="bkHours">' +
          [1, 2, 3, 4, 6, 8].map((h) => '<option value="' + h + '"' + (h === f.hours ? " selected" : "") + ">" + h + " hour" + (h > 1 ? "s" : "") + "</option>").join("") +
        '</select></div><div class="field"><label>Guests</label><input type="number" id="bkGuests" min="1" max="' + room.seats + '" value="' + Math.min(Math.max(1, f.guests || 1), room.seats) + '"></div></div>' +
        '<div class="field"><label>Notes (optional)</label><textarea rows="2" id="bkNotes" placeholder="Catering, setup requests…"></textarea></div>' +
        '<div class="summary"><span>Total<br><small style="color:var(--muted)" id="bkCalc"></small></span><b id="bkTotal"></b></div>' +
        '<button class="btn btn-primary" style="width:100%" type="submit" id="bkSubmit">Confirm Booking</button>' +
        '<p class="err" id="bkErr" role="alert"></p>' +
      "</form></div></div>";
  document.body.classList.add("lock");

  const total = () => {
    const h = Number($("#bkHours").value);
    $("#bkCalc").textContent = peso(room.price_per_hour) + " × " + h + "h";
    $("#bkTotal").textContent = peso(room.price_per_hour * h);
  };
  total();
  $("#bkHours").onchange = total;
  const close = () => { root.innerHTML = ""; document.body.classList.remove("lock"); };
  $("#bkClose").onclick = close;
  $("#bkOverlay").onclick = (e) => { if (e.target.id === "bkOverlay") close(); };

  $("#bkForm").onsubmit = async (e) => {
    e.preventDefault();
    const btn = $("#bkSubmit"); const err = $("#bkErr");
    err.textContent = ""; btn.disabled = true; btn.textContent = "Saving…";
    try {
      const d = (await api("bookings/create.php", { method: "POST", body: {
        room_id: room.id, date: $("#bkDate").value, time: $("#bkTime").value, hours: Number($("#bkHours").value),
        guests: Number($("#bkGuests").value), notes: $("#bkNotes").value, name: $("#bkName").value, email: $("#bkEmail").value } })).data.booking;
      $(".modal").innerHTML =
        '<div class="success"><div class="ok">✓</div><h3>Booking confirmed!</h3>' +
        '<p style="color:var(--muted);margin-top:6px">' + esc(room.name) + " on " + esc(d.start_time.slice(0, 10)) + " at " + esc(d.start_time.slice(11, 16)) +
        " for " + d.hours + "h.<br>Saved to your account (" + esc(d.contact_email) + ').</p>' +
        '<div class="ref">' + esc(d.booking_ref) + "</div><br><br>" +
        '<button class="btn btn-primary" id="bkDone">Done</button></div>';
      $("#bkDone").onclick = () => { close(); toast("Reservation " + d.booking_ref + " saved ✓"); loadRooms(); loadStats(); };
    } catch (ex) {
      err.textContent = ex.message; btn.disabled = false; btn.textContent = "Confirm Booking";
    }
  };
}

/* ---------------- My Bookings ---------------- */
async function openMyBookings() {
  const root = $("#modalRoot");
  root.innerHTML = '<div class="overlay" id="mbOverlay"><div class="modal"><div class="mbody"><h3>My Bookings</h3><div id="mbBody" class="empty">Loading…</div></div></div></div>';
  document.body.classList.add("lock");
  const close = () => { root.innerHTML = ""; document.body.classList.remove("lock"); };
  $("#mbOverlay").onclick = (e) => { if (e.target.id === "mbOverlay") close(); };

  async function load() {
    try {
      const rows = (await api("bookings/mine.php")).data.bookings;
      $("#mbBody").className = "";
      $("#mbBody").innerHTML = rows.length
        ? '<div class="mb-list">' + rows.map((b) =>
            '<div class="mb-item"><div class="thumb" style="background-image:url(' + esc(b.room_image || "") + "), " + esc(b.room_gradient || "none") + '"></div>' +
            '<div class="info"><b>' + esc(b.room_name) + "</b><small>" + esc(fmtWhen(b.start_time)) + " – " + esc(fmtWhen(b.end_time)) + " • " + b.guests + " guests • " + peso(b.total_price) + "</small>" +
            '<small>Ref ' + esc(b.booking_ref) + '</small><span class="pill ' + (b.status === "CONFIRMED" ? "ok" : "cx") + '">' + esc(b.status) + "</span></div>" +
            (b.can_cancel ? '<button class="btn btn-danger btn-sm" data-cancel="' + esc(b.booking_ref) + '">Cancel</button>' : "") + "</div>").join("") + "</div>"
        : '<div class="empty">You have no bookings yet. Pick a room and reserve it!</div>';
    } catch (e) { $("#mbBody").className = "empty"; $("#mbBody").textContent = e.message; }
  }
  $("#mbBody").addEventListener("click", async (e) => {
    const b = e.target.closest("button[data-cancel]");
    if (!b || !confirm("Cancel booking " + b.dataset.cancel + "?")) return;
    try { await api("bookings/cancel.php", { method: "POST", body: { booking_ref: b.dataset.cancel } }); toast("Booking cancelled."); await load(); loadRooms(); loadStats(); }
    catch (ex) { toast(ex.message); }
  });
  load();
}

/* ---------------- reviews ---------------- */
async function loadReviews() {
  try {
    const d = (await api("reviews/index.php")).data;
    $("#reviewList").innerHTML = d.reviews.map((r) =>
      '<div class="quote"><div class="stars">' + "★".repeat(r.rating) + "☆".repeat(5 - r.rating) + "</div><p>“" + esc(r.comment) + "”</p>" +
      '<div class="who"><div class="avatar">' + esc(r.author_name[0] || "?") + "</div><div><b>" + esc(r.author_name) + "</b><small>" + esc(r.author_role || "") + "</small></div></div></div>").join("");
  } catch (e) { /* banner explains */ }
}

function renderReviewArea() {
  const box = $("#reviewArea");
  if (!state.user) {
    box.innerHTML = '<p class="review-login"><a id="rvLogin">Log in</a> to share your own experience.</p>';
    $("#rvLogin").onclick = () => openAuth("login");
    return;
  }
  box.innerHTML =
    '<form class="review-form" id="rvForm" novalidate><h3>Share your experience</h3>' +
    '<div class="field"><label>Rating</label><select id="rvRating"><option value="5">★★★★★ Excellent</option><option value="4">★★★★ Good</option><option value="3">★★★ Okay</option><option value="2">★★ Poor</option><option value="1">★ Bad</option></select></div>' +
    '<div class="field"><label>Your review (10+ characters)</label><textarea id="rvText" rows="3" maxlength="500"></textarea></div>' +
    '<button class="btn btn-primary" type="submit">Post review</button><p class="err" id="rvErr" role="alert"></p></form>';
  $("#rvForm").onsubmit = async (e) => {
    e.preventDefault();
    try {
      await api("reviews/index.php", { method: "POST", body: { rating: Number($("#rvRating").value), comment: $("#rvText").value } });
      $("#rvText").value = ""; toast("Thank you for your review!"); loadReviews(); loadStats();
    } catch (ex) { $("#rvErr").textContent = ex.message; }
  };
}

/* ---------------- login / sign up page ---------------- */
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
const aState = { filter: "All", showAll: false };

function openAuth(tab = "login") {
  setTab(tab);
  $("#authOverlay").hidden = false;
  document.body.classList.add("lock");
  $("#authOverlay").scrollTop = 0;
  renderAuthRooms();
}
function closeAuth() { $("#authOverlay").hidden = true; document.body.classList.remove("lock"); state.pendingRoom = null; }
$("#aClose").onclick = closeAuth;
document.addEventListener("keydown", (e) => {
  if (e.key !== "Escape") return;
  if (!$("#authOverlay").hidden) closeAuth();
  else if ($("#modalRoot").innerHTML) { $("#modalRoot").innerHTML = ""; document.body.classList.remove("lock"); }
});

function setTab(which) {
  const login = which === "login";
  $("#tabLogin").setAttribute("aria-selected", login);
  $("#tabSignup").setAttribute("aria-selected", !login);
  $("#loginForm").hidden = !login;
  $("#signupForm").hidden = login;
  ["#liMsg", "#suMsg", "#gMsg"].forEach((s) => { $(s).textContent = ""; });
}
$("#tabLogin").onclick = () => setTab("login");
$("#tabSignup").onclick = () => setTab("signup");

$("#suEmail").addEventListener("input", (e) => {
  $("#suHint").textContent = /@(gmail|googlemail)\.com$/i.test(e.target.value.trim()) ? "Gmail account detected." : "";
});

async function afterLogin(data, remember) {
  saveSession(data.token, data.user, remember);
  const pending = state.pendingRoom;
  closeAuth();
  renderNav(); renderReviewArea(); loadRooms();
  toast("Welcome, " + data.user.name.split(" ")[0] + "!");
  if (pending) { const fresh = state.rooms.find((r) => r.id === pending.id) || pending; openBooking(fresh); }
}

$("#signupForm").addEventListener("submit", async (e) => {
  e.preventDefault();
  const msg = $("#suMsg"); msg.className = "a-msg"; msg.textContent = "";
  const name = $("#suName").value.trim(), email = $("#suEmail").value.trim(), p1 = $("#suPass").value, p2 = $("#suPass2").value;
  if (!name) return (msg.textContent = "Enter your full name.");
  if (!EMAIL_RE.test(email)) return (msg.textContent = "Enter a valid email address, like you@gmail.com.");
  if (p1.length < 8) return (msg.textContent = "Use a password with at least 8 characters.");
  if (p1 !== p2) return (msg.textContent = "The passwords don’t match.");
  const btn = e.target.querySelector("button[type=submit]"); btn.disabled = true;
  try {
    const d = (await api("auth/register.php", { method: "POST", body: { name, email, password: p1 } })).data;
    e.target.reset();
    await afterLogin(d, true);
  } catch (ex) { msg.textContent = ex.message; }
  btn.disabled = false;
});

$("#loginForm").addEventListener("submit", async (e) => {
  e.preventDefault();
  const msg = $("#liMsg"); msg.className = "a-msg"; msg.textContent = "";
  const email = $("#liEmail").value.trim(), pass = $("#liPass").value;
  if (!EMAIL_RE.test(email) || !pass) return (msg.textContent = "Enter your email and password.");
  const btn = e.target.querySelector("button[type=submit]"); btn.disabled = true;
  try {
    const d = (await api("auth/login.php", { method: "POST", body: { email, password: pass } })).data;
    e.target.reset();
    await afterLogin(d, true);
  } catch (ex) { msg.textContent = ex.message; }
  btn.disabled = false;
});

/* Google sign-in. The client ID lives ONLY in config.php; this page asks the server for it. */
function showGoogleFallback(host) {
  host.innerHTML = '<button type="button" class="gfallback"><svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.5 5.4 2.6 13.2l7.9 6.1C12.4 13.6 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.5 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.7c-.6 3-2.300 5.5-4.800 7.200l7.500 5.800c4.400-4.100 7.100-10.100 7.100-17.500z"/><path fill="#FBBC05" d="M10.5 28.7c-.5-1.400-.8-3-.8-4.700s.3-3.200.8-4.700l-7.900-6.100C.9 16.400 0 20.100 0 24s.9 7.600 2.600 10.800l7.900-6.100z"/><path fill="#34A853" d="M24 48c6.500 0 11.900-2.100 15.900-5.800l-7.500-5.800c-2.100 1.400-4.800 2.300-8.400 2.300-6.300 0-11.600-4.100-13.500-9.800l-7.900 6.100C6.500 42.600 14.600 48 24 48z"/></svg>Continue with Google</button>';
  host.firstChild.onclick = () => { $("#gMsg").textContent = GOOGLE_CLIENT_ID_HINT; };
}
async function setupGoogle() {
  const host = $("#gbtn");
  let clientId = "";
  try { clientId = ((await api("auth/google_config.php")).data || {}).client_id || ""; } catch (e) { /* server offline: show the plain button */ }
  if (!clientId) { showGoogleFallback(host); return; }

  const s = document.createElement("script");
  s.src = "https://accounts.google.com/gsi/client"; s.async = true; s.defer = true;
  s.onload = () => {
    google.accounts.id.initialize({
      client_id: clientId,
      ux_mode: "popup",
      callback: async (resp) => {
        $("#gMsg").textContent = "";
        try { await afterLogin((await api("auth/google.php", { method: "POST", body: { credential: resp.credential } })).data, true); }
        catch (ex) { $("#gMsg").textContent = ex.message; }
      },
    });
    host.innerHTML = "";
    google.accounts.id.renderButton(host, { theme: "outline", size: "large", text: "continue_with", shape: "pill", width: 356 });
  };
  s.onerror = () => { showGoogleFallback(host); $("#gMsg").textContent = "Couldn’t load Google sign-in. Check your connection."; };
  document.head.appendChild(s);
}

/* room preview on the left side of the login page */
function renderAuthRooms() {
  const rooms = state.allRooms.length ? state.allRooms : state.rooms;
  $("#aChips").innerHTML = TYPES.map((t) => '<button type="button" class="a-chip' + (t === aState.filter ? " active" : "") + '" data-type="' + t + '">' + t + "</button>").join("");
  const list = rooms.filter((r) => aState.filter === "All" || r.type === aState.filter);
  const shown = aState.showAll ? list : list.slice(0, 4);
  const more = $("#aMore");
  more.hidden = list.length <= 4;
  more.textContent = aState.showAll ? "Show fewer rooms" : "Show all " + list.length + " rooms";
  $("#aRooms").innerHTML = shown.map((r) =>
    '<article class="a-rcard"><div class="a-rimg" style="' + bg(r) + '"><span class="a-rtag">' + esc(r.type) + '</span><span class="a-rprice">' + peso(r.price_per_hour) + "/hr</span></div>" +
    '<div class="a-rbody"><h3>' + esc(r.name) + '</h3><div class="a-rmeta"><span>👥 ' + r.seats + " seats</span><span>📐 " + esc(r.size) + "</span></div>" +
    '<div class="a-ramen">' + r.amenities.slice(0, 3).map((a) => "<span>" + esc(a) + "</span>").join("") + "</div></div></article>").join("");
}
$("#aChips").addEventListener("click", (e) => { const b = e.target.closest(".a-chip"); if (b) { aState.filter = b.dataset.type; aState.showAll = false; renderAuthRooms(); } });
$("#aMore").addEventListener("click", () => { aState.showAll = !aState.showAll; renderAuthRooms(); });

/* ---------------- start ---------------- */
async function init() {
  $("#year").textContent = new Date().getFullYear();
  document.documentElement.style.setProperty("--plan-img", "url('../images/hero.jpg')");
  syncSearchInputs(); renderFilters(); renderNav(); renderReviewArea(); setupGoogle();

  // check that a saved login is still valid on the server
  if (state.token) {
    try { state.user = (await api("auth/me.php")).data.user; localStorage.getItem("cws_user") ? localStorage.setItem("cws_user", JSON.stringify(state.user)) : sessionStorage.setItem("cws_user", JSON.stringify(state.user)); }
    catch (e) { if (e.status === 401) clearSession(); }
    renderNav(); renderReviewArea();
  }
  loadStats(); loadReviews();
  await loadRooms();
  // full room list (all types, no guest filter) for the login page preview
  try { state.allRooms = (await api("rooms/list.php", { query: { type: "All", guests: 0, date: state.filters.date, time: state.filters.time, hours: state.filters.hours } })).data.rooms; } catch (e) { /* ignore */ }
}
init();
