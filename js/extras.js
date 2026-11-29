/* CoWorkSpace UPGRADE: loaded AFTER js/app.js (app.js itself is unchanged).
   It adds: star ratings + reviews on rooms, live hour-by-hour availability, a bigger "My Bookings" page,
   a suspended-account notice and the Admin Panel button. It re-uses the helpers of app.js ($, esc, api, state ...). */
(function () {
  "use strict";

  const extra = { ratings: {}, account: null, timer: null, tick: 0 };

  /* ---------------- small helpers ---------------- */
  const starbar = (avg) => '<span class="starbar" style="--pct:' + Math.max(0, Math.min(100, (avg / 5) * 100)) + '%" aria-label="' + avg + ' out of 5 stars">★★★★★</span>';
  const toD = (s) => new Date(String(s).replace(" ", "T"));
  const fmtT = (s) => toD(s).toLocaleTimeString([], { hour: "numeric", minute: "2-digit" });
  const fmtD = (s) => toD(s).toLocaleDateString([], { weekday: "short", month: "short", day: "numeric", year: "numeric" });
  const fmtShort = (s) => toD(s).toLocaleDateString([], { month: "short", day: "numeric", year: "numeric" });
  const plural = (n, w) => n + " " + w + (n === 1 ? "" : "s");
  const STATUS = { CONFIRMED: ["Confirmed", "st-ok"], COMPLETED: ["Completed", "st-done"], CANCELLED: ["Cancelled", "st-cx"], NO_SHOW: ["No-show", "st-ns"], RELEASED: ["Released", "st-ns"] };
  const badge = (st) => '<span class="badge ' + (STATUS[st] || ["", ""])[1] + '">' + esc((STATUS[st] || [st])[0]) + "</span>";

  function openModal(html, cls) {
    const root = $("#modalRoot");
    root.innerHTML = '<div class="overlay" id="xOverlay"><div class="modal ' + (cls || "") + '">' + html + "</div></div>";
    document.body.classList.add("lock");
    $("#xOverlay").onclick = (e) => { if (e.target.id === "xOverlay") closeModal(); };
    root.querySelectorAll("[data-close]").forEach((b) => { b.onclick = closeModal; });
  }
  function closeModal() {
    clearInterval(extra.timer); extra.timer = null;
    $("#modalRoot").innerHTML = ""; document.body.classList.remove("lock");
  }

  /* ---------------- ratings on the room cards ---------------- */
  async function refreshRatings() {
    try { extra.ratings = (await api("rooms/ratings.php")).data.ratings || {}; } catch (e) { /* the banner explains */ }
    decorateRooms();
  }
  function ratingHtml(r) {
    return r.count
      ? starbar(r.average) + "<b>" + Number(r.average).toFixed(1) + "</b><span>(" + plural(r.count, "review") + ")</span>"
      : '<span class="muted">No reviews yet</span>';
  }
  function decorateRooms() {
    document.querySelectorAll("#roomList .room").forEach((card) => {
      const btn = card.querySelector("button[data-room]");
      if (!btn) return;
      const id = btn.dataset.room;
      card.querySelectorAll(".rate-row, .room-actions").forEach((n) => n.remove());
      const row = document.createElement("div");
      row.className = "rate-row"; row.dataset.details = id; row.title = "See reviews";
      row.innerHTML = ratingHtml(extra.ratings[id] || { average: 0, count: 0 });
      const meta = card.querySelector(".meta");
      if (meta) meta.after(row); else card.querySelector(".body").prepend(row);
      const act = document.createElement("div");
      act.className = "room-actions";
      act.innerHTML = '<button type="button" class="btn btn-outline btn-sm" data-details="' + id + '">Details &amp; reviews</button>';
      btn.after(act);
    });
  }
  const _renderRooms = window.renderRooms;
  window.renderRooms = function () { _renderRooms(); decorateRooms(); };
  const _loadRooms = window.loadRooms;
  window.loadRooms = async function () { await _loadRooms(); await refreshRatings(); };

  $("#roomList").addEventListener("click", (e) => {
    const t = e.target.closest("[data-details]");
    if (!t) return;
    const room = state.rooms.find((r) => r.id === Number(t.dataset.details));
    if (room) openRoomDetails(room);
  });

  /* ---------------- reviews: list, details page, write a review ---------------- */
  function reviewItems(list) {
    return list.map((r) =>
      '<div class="rv-item"><div class="rv-top"><div class="avatar sm">' + esc((r.author_name || "?")[0]) + "</div><div><b>" + esc(r.author_name) +
      "</b><small>" + esc(fmtShort(r.created_at)) + "</small></div>" + starbar(r.rating) + "</div><p>" + esc(r.comment) + "</p></div>").join("");
  }

  async function openRoomDetails(room) {
    const rt = extra.ratings[String(room.id)] || { average: 0, count: 0 };
    openModal(
      '<div class="mimg tall" style="' + bg(room) + '"><button class="close" data-close type="button">✕</button><span class="tag">' + esc(room.type) + "</span></div>" +
      '<div class="mbody"><h3>' + esc(room.name) + "</h3>" +
      '<div class="meta">👥 ' + room.seats + " seats &nbsp;•&nbsp; 📐 " + esc(room.size) + " &nbsp;•&nbsp; <b>" + peso(room.price_per_hour) + "/hr</b></div>" +
      '<div class="amen" style="margin:12px 0">' + room.amenities.map((a) => "<span>" + esc(a) + "</span>").join("") + "</div>" +
      '<div class="rv-summary" id="rdSummary"><div class="rv-avg"><b>' + (rt.count ? Number(rt.average).toFixed(1) : "–") + "</b>" + starbar(rt.average) + "<small>" + plural(rt.count, "review") + "</small></div><div class=\"rv-dist\" id=\"rdDist\"></div></div>" +
      '<div id="rdCan"></div><h4 class="rv-h">Guest reviews</h4><div id="rdList" class="rv-list"><div class="empty">Loading…</div></div>' +
      '<button type="button" class="btn btn-outline btn-sm" id="rdMore" hidden>Load more reviews</button>' +
      '<div class="rd-actions"><button type="button" class="btn btn-primary" id="rdReserve">Reserve this room</button></div></div>', "modal-lg");
    $("#rdReserve").onclick = () => { closeModal(); window.reserve(room); };

    let page = 1, shown = [];
    async function load() {
      try {
        const d = (await api("reviews/room.php", { query: { room_id: room.id, page, per: 5 } })).data;
        shown = shown.concat(d.reviews);
        $("#rdSummary").querySelector(".rv-avg").innerHTML = "<b>" + (d.count ? Number(d.average_rating).toFixed(1) : "–") + "</b>" + starbar(d.average_rating) + "<small>" + plural(d.count, "review") + "</small>";
        $("#rdDist").innerHTML = [5, 4, 3, 2, 1].map((s) => {
          const n = d.distribution[String(s)] || 0, pct = d.count ? Math.round((n / d.count) * 100) : 0;
          return '<div class="rv-bar"><span>' + s + '★</span><i><u style="width:' + pct + '%"></u></i><span>' + n + "</span></div>";
        }).join("");
        $("#rdList").innerHTML = shown.length ? reviewItems(shown) : '<div class="empty">No reviews yet. Guests who completed a booking of this room can review it.</div>';
        $("#rdMore").hidden = !(page < d.page.pages);
        if (d.can_review && page === 1) {
          const b0 = d.eligible_bookings[0];
          $("#rdCan").innerHTML = '<div class="notice ok">You stayed in this room (booking ' + esc(b0.booking_ref) + '). <a id="rdWrite">Write a review</a></div>';
          $("#rdWrite").onclick = () => openReviewForm({ booking_ref: b0.booking_ref, room_id: room.id, room_name: room.name }, () => openRoomDetails(room));
        }
      } catch (e) { $("#rdList").innerHTML = '<div class="empty">' + esc(e.message) + "</div>"; }
    }
    $("#rdMore").onclick = () => { page += 1; load(); };
    load();
  }

  function openReviewForm(b, back) {
    let rating = 5;
    openModal(
      '<div class="mbody"><h3>Review ' + esc(b.room_name) + '</h3><p class="msub">Booking ' + esc(b.booking_ref) + " • your review is public for everyone to read.</p>" +
      '<form id="rvf" novalidate><div class="field"><label>Your rating</label><div class="star-input" id="rvfStars"></div></div>' +
      '<div class="field"><label>Your review (10 to 500 characters)</label><textarea id="rvfText" rows="4" maxlength="500" placeholder="How was the room, the equipment, the setup?"></textarea><small class="muted" id="rvfCount">0 / 500</small></div>' +
      '<button class="btn btn-primary" type="submit" id="rvfBtn" style="width:100%">Post review</button><p class="err" id="rvfErr" role="alert"></p></form>' +
      '<button type="button" class="btn btn-outline btn-sm" id="rvfBack" style="margin-top:6px">← Back</button></div>');
    const paint = () => {
      $("#rvfStars").innerHTML = [1, 2, 3, 4, 5].map((v) => '<button type="button" data-v="' + v + '" class="' + (v <= rating ? "on" : "") + '" aria-label="' + v + ' star">★</button>').join("") +
        '<span class="muted">' + ["", "Bad", "Poor", "Okay", "Good", "Excellent"][rating] + "</span>";
    };
    paint();
    $("#rvfStars").onclick = (e) => { const t = e.target.closest("button[data-v]"); if (t) { rating = Number(t.dataset.v); paint(); } };
    $("#rvfText").oninput = (e) => { $("#rvfCount").textContent = e.target.value.length + " / 500"; };
    $("#rvfBack").onclick = back;
    $("#rvf").onsubmit = async (e) => {
      e.preventDefault();
      const btn = $("#rvfBtn"), err = $("#rvfErr");
      err.textContent = ""; btn.disabled = true; btn.textContent = "Posting…";
      try {
        const res = await api("reviews/room.php", { method: "POST", body: { room_id: b.room_id, booking_ref: b.booking_ref, rating, comment: $("#rvfText").value } });
        const pending = res.data.status === "flagged";
        $(".modal").innerHTML = '<div class="success"><div class="ok">' + (pending ? "⏳" : "✓") + "</div><h3>" + (pending ? "Sent for approval" : "Thank you!") + "</h3>" +
          '<p style="color:var(--muted);margin-top:6px">' + esc(res.message) + '</p><br><button class="btn btn-primary" id="rvfDone">Continue</button></div>';
        $("#rvfDone").onclick = back;
        refreshRatings(); loadStats(); if (typeof loadReviews === "function") loadReviews();
      } catch (ex) { err.textContent = ex.message; btn.disabled = false; btn.textContent = "Post review"; }
    };
  }

  /* ---------------- booking form: reviews first + live availability ---------------- */
  window.openBooking = function (room) {
    const f = state.filters;
    const rt = extra.ratings[String(room.id)] || { average: 0, count: 0 };
    openModal(
      '<div class="mimg" style="' + bg(room) + '"><button class="close" data-close type="button">✕</button></div>' +
      '<form class="mbody" id="bkForm" novalidate><h3>' + esc(room.name) + "</h3>" +
      '<p class="msub">' + esc(room.type) + " • up to " + room.seats + " people</p>" +
      '<div class="rate-row big" id="bkRate">' + ratingHtml(rt) + "</div>" +
      '<div class="rv-prev" id="bkReviews"><div class="muted">Loading reviews…</div></div>' +
      '<div class="row"><div class="field"><label>Date</label><input required type="date" id="bkDate" min="' + todayStr() + '" value="' + esc(f.date) + '"></div>' +
      '<div class="field"><label>Start time</label><input required type="time" id="bkTime" value="' + esc(f.time) + '"></div></div>' +
      '<div class="slots-box"><div class="slots-head"><b>Availability on <span id="bkSlotDate"></span></b><span class="live">● live</span></div>' +
      '<div class="slot-grid" id="bkSlots"><div class="muted">Loading…</div></div>' +
      '<div class="slot-legend"><i class="free"></i>Free <i class="booked"></i>Booked <i class="mine"></i>Yours <i class="past"></i>Past</div></div>' +
      '<div class="warn" id="bkWarn" hidden></div>' +
      '<div class="row"><div class="field"><label>Full name</label><input id="bkName" value="' + esc(state.user.name) + '"></div>' +
      '<div class="field"><label>Email</label><input type="email" id="bkEmail" value="' + esc(state.user.email) + '"></div></div>' +
      '<div class="row"><div class="field"><label>Duration (hours)</label><select id="bkHours">' +
      [1, 2, 3, 4, 6, 8].map((h) => '<option value="' + h + '"' + (h === f.hours ? " selected" : "") + ">" + h + " hour" + (h > 1 ? "s" : "") + "</option>").join("") +
      '</select></div><div class="field"><label>Guests</label><input type="number" id="bkGuests" min="1" max="' + room.seats + '" value="' + Math.min(Math.max(1, f.guests || 1), room.seats) + '"></div></div>' +
      '<div class="field"><label>Notes (optional)</label><textarea rows="2" id="bkNotes" placeholder="Catering, setup requests…"></textarea></div>' +
      '<div class="summary"><span>Total<br><small style="color:var(--muted)" id="bkCalc"></small></span><b id="bkTotal"></b></div>' +
      '<button class="btn btn-primary" style="width:100%" type="submit" id="bkSubmit">Confirm Booking</button><p class="err" id="bkErr" role="alert"></p></form>');

    let slots = [], busy = [];
    const sel = () => {
      const d = $("#bkDate").value, t = $("#bkTime").value, h = Number($("#bkHours").value);
      if (!d || !t) return null;
      const s = new Date(d + "T" + t + ":00");
      return isNaN(s) ? null : { s, e: new Date(s.getTime() + h * 3600000) };
    };
    function paintSlots() {
      const d = $("#bkDate").value, w = sel();
      $("#bkSlotDate").textContent = d ? new Date(d + "T00:00:00").toLocaleDateString([], { weekday: "long", month: "short", day: "numeric" }) : "";
      $("#bkSlots").innerHTML = slots.length ? slots.map((s) => {
        const st = new Date(d + "T" + s.time + ":00"), on = w && st < w.e && new Date(st.getTime() + 3600000) > w.s;
        const cls = s.state === "booked" ? (s.mine ? "mine" : "booked") : s.state;
        const label = st.toLocaleTimeString([], { hour: "numeric" });
        return '<button type="button" class="slot ' + cls + (on ? " sel" : "") + '" data-time="' + s.time + '"' + (s.state === "free" ? "" : " disabled") + ' title="' +
          (s.state === "booked" ? (s.mine ? "Booked by you" : "Already booked") : s.state === "past" ? "Past" : "Free") + '">' + label + "</button>";
      }).join("") : '<div class="muted">' + (d ? "Loading availability…" : "Pick a date to see availability.") + "</div>";
    }
    function check() {
      const w = sel(), warn = $("#bkWarn"), btn = $("#bkSubmit");
      if (!w) { warn.hidden = true; return; }
      const hit = busy.find((b) => toD(b.start) < w.e && toD(b.end) > w.s);
      if (hit) {
        warn.hidden = false;
        warn.textContent = (hit.mine ? "You already have this room " : "Another account just booked this room ") + "from " + fmtT(hit.start) + " to " + fmtT(hit.end) + ". Please pick a free (green) time below.";
        btn.disabled = true;
      } else { warn.hidden = true; btn.disabled = false; }
      paintSlots();
    }
    async function loadSlots() {
      const d = $("#bkDate") && $("#bkDate").value;
      if (!d) return;
      try {
        const r = (await api("rooms/slots.php", { query: { room_id: room.id, date: d } })).data;
        if (!$("#bkDate") || $("#bkDate").value !== d) return;
        slots = r.slots; busy = r.busy; check();
      } catch (e) { /* ignore a failed refresh */ }
    }
    clearInterval(extra.timer);
    extra.timer = setInterval(() => { if (!$("#bkForm")) { clearInterval(extra.timer); extra.timer = null; return; } loadSlots(); }, 6000);
    loadSlots();

    $("#bkSlots").onclick = (e) => { const b = e.target.closest("button.slot.free"); if (b) { $("#bkTime").value = b.dataset.time; check(); } };
    $("#bkDate").onchange = () => { slots = []; busy = []; paintSlots(); loadSlots(); };
    $("#bkTime").oninput = check;

    const total = () => {
      const h = Number($("#bkHours").value);
      $("#bkCalc").textContent = peso(room.price_per_hour) + " × " + h + "h";
      $("#bkTotal").textContent = peso(room.price_per_hour * h);
      check();
    };
    total();
    $("#bkHours").onchange = total;

    api("reviews/room.php", { query: { room_id: room.id, per: 3 } }).then((r) => {
      const d = r.data;
      if (!$("#bkReviews")) return;
      $("#bkRate").innerHTML = ratingHtml({ average: d.average_rating, count: d.count });
      $("#bkReviews").innerHTML = d.count
        ? '<div class="rv-list">' + reviewItems(d.reviews) + '</div><a class="link" id="bkAll">Read all ' + plural(d.count, "review") + "</a>"
        : '<div class="muted">No reviews yet. Be the first after your stay.</div>';
      if ($("#bkAll")) $("#bkAll").onclick = () => openRoomDetails(room);
    }).catch(() => { if ($("#bkReviews")) $("#bkReviews").innerHTML = ""; });

    $("#bkForm").onsubmit = async (e) => {
      e.preventDefault();
      const btn = $("#bkSubmit"), err = $("#bkErr");
      err.textContent = ""; btn.disabled = true; btn.textContent = "Saving…";
      try {
        const d = (await api("bookings/create.php", { method: "POST", body: {
          room_id: room.id, date: $("#bkDate").value, time: $("#bkTime").value, hours: Number($("#bkHours").value),
          guests: Number($("#bkGuests").value), notes: $("#bkNotes").value, name: $("#bkName").value, email: $("#bkEmail").value } })).data.booking;
        clearInterval(extra.timer);
        $(".modal").innerHTML =
          '<div class="success"><div class="ok">✓</div><h3>Booking confirmed!</h3>' +
          '<p style="color:var(--muted);margin-top:6px">' + esc(room.name) + " on " + esc(d.start_time.slice(0, 10)) + " at " + esc(d.start_time.slice(11, 16)) +
          " for " + d.hours + "h.<br>Saved to your account (" + esc(d.contact_email) + ').</p><div class="ref">' + esc(d.booking_ref) + "</div><br><br>" +
          '<button class="btn btn-primary" id="bkDone">Done</button></div>';
        $("#bkDone").onclick = () => { closeModal(); toast("Reservation " + d.booking_ref + " saved ✓"); window.loadRooms(); loadStats(); };
      } catch (ex) {
        err.textContent = ex.message; btn.textContent = "Confirm Booking";
        const code = ex.data && ex.data.error_code;
        if (code === "ROOM_UNAVAILABLE") loadSlots();
        if (code === "ACCOUNT_SUSPENDED") refreshAccount();
        btn.disabled = false; check();
      }
    };
  };

  /* ---------------- bigger My Bookings page ---------------- */
  window.openMyBookings = async function () {
    openModal(
      '<div class="mbody"><div class="mb2-head"><h3>My Bookings</h3><button class="close-x" data-close type="button" aria-label="Close">✕</button></div>' +
      '<div id="mbAcct"></div><div class="mb2-chips" id="mbChips"></div><div id="mbBody" class="empty">Loading…</div></div>', "modal-lg");
    let rows = [], filter = "ALL";
    const FILTERS = [["ALL", "All"], ["CONFIRMED", "Upcoming"], ["COMPLETED", "Completed"], ["CANCELLED", "Cancelled"], ["NO_SHOW", "No-show"]];

    function paint() {
      $("#mbChips").innerHTML = FILTERS.map(([k, label]) => {
        const n = k === "ALL" ? rows.length : rows.filter((r) => r.status === k).length;
        return '<button type="button" class="chip' + (filter === k ? " active" : "") + '" data-f="' + k + '">' + label + " (" + n + ")</button>";
      }).join("");
      const list = rows.filter((r) => filter === "ALL" || r.status === filter);
      $("#mbBody").className = "";
      $("#mbBody").innerHTML = list.length ? '<div class="mb2-list">' + list.map(card).join("") + "</div>"
        : '<div class="empty">' + (rows.length ? "No bookings in this group." : "You have no bookings yet. Pick a room and reserve it!") + "</div>";
    }
    function card(b) {
      return '<article class="mb2-card"><div class="mb2-img" style="background-image:url(' + esc(b.room_image || "") + "), " + esc(b.room_gradient || "none") + '">' + badge(b.status) + "</div>" +
        '<div class="mb2-main"><div class="mb2-top"><h4>' + esc(b.room_name) + '</h4><div class="mb2-price">' + peso(b.total_price) + "</div></div>" +
        '<div class="mb2-when">📅 ' + esc(fmtD(b.start_time)) + " &nbsp;🕒 " + esc(fmtT(b.start_time)) + " – " + esc(fmtT(b.end_time)) + " (" + b.hours + "h)</div>" +
        '<div class="mb2-meta"><span>👥 ' + plural(b.guests, "guest") + "</span><span>" + esc(b.room_type) + "</span><span>Ref <b>" + esc(b.booking_ref) + "</b></span></div>" +
        (b.reviewed ? '<div class="mb2-rev">' + starbar(b.review_rating) + " <span>Your review" + (b.review_status !== "visible" ? " (waiting for approval)" : "") + "</span></div>" : "") +
        '<div class="mb2-actions"><button class="btn btn-outline btn-sm" data-view="' + esc(b.booking_ref) + '">View</button>' +
        (b.can_cancel ? '<button class="btn btn-danger btn-sm" data-cancel="' + esc(b.booking_ref) + '">Cancel</button>' : "") +
        (b.can_review ? '<button class="btn btn-primary btn-sm" data-review="' + esc(b.booking_ref) + '">★ Write a review</button>' : "") + "</div></div></article>";
    }
    function account(a) {
      let h = "";
      if (a.suspended) h += '<div class="notice bad"><b>Your account is suspended.</b> You cannot make new bookings.' + (a.suspended_reason ? " Reason: " + esc(a.suspended_reason) + "." : "") + " Please contact the administrator.</div>";
      if (a.penalty_points > 0 || a.no_shows > 0) h += '<div class="notice warn2">You have <b>' + a.penalty_points + "</b> active penalty point" + (a.penalty_points === 1 ? "" : "s") +
        (a.penalty_fines > 0 ? " and " + peso(a.penalty_fines) + " in fines" : "") + " (" + plural(a.no_shows, "no-show") + "). Please cancel bookings you cannot attend.</div>";
      $("#mbAcct").innerHTML = h;
    }
    async function load() {
      try {
        const d = (await api("bookings/history.php")).data;
        rows = d.bookings; extra.account = d.account; paintSuspend(); account(d.account); paint();
      } catch (e) { $("#mbBody").className = "empty"; $("#mbBody").textContent = e.message; }
    }
    async function cancel(ref) {
      if (!confirm("Cancel booking " + ref + "?")) return;
      try { await api("bookings/cancel.php", { method: "POST", body: { booking_ref: ref } }); toast("Booking cancelled."); await load(); window.loadRooms(); loadStats(); }
      catch (ex) { toast(ex.message); }
    }
    const review = (b) => openReviewForm({ booking_ref: b.booking_ref, room_id: b.room_id, room_name: b.room_name }, () => window.openMyBookings());
    $("#mbChips").onclick = (e) => { const t = e.target.closest("button[data-f]"); if (t) { filter = t.dataset.f; paint(); } };
    $("#mbBody").onclick = (e) => {
      const v = e.target.closest("[data-view]"), c = e.target.closest("[data-cancel]"), r = e.target.closest("[data-review]");
      if (v) openBookingView(rows.find((b) => b.booking_ref === v.dataset.view));
      else if (c) cancel(c.dataset.cancel);
      else if (r) review(rows.find((b) => b.booking_ref === r.dataset.review));
    };
    load();
  };

  function openBookingView(b) {
    if (!b) return;
    const back = () => window.openMyBookings();
    openModal(
      '<div class="mimg tall" style="background-image:url(' + esc(b.room_image || "") + "), " + esc(b.room_gradient || "none") + '"><button class="close" data-close type="button">✕</button>' + badge(b.status) + "</div>" +
      '<div class="mbody"><h3>' + esc(b.room_name) + '</h3><p class="msub">' + esc(b.room_type) + " • booking <b>" + esc(b.booking_ref) + "</b></p>" +
      '<dl class="bv-grid"><div><dt>Date</dt><dd>' + esc(fmtD(b.start_time)) + "</dd></div><div><dt>Time</dt><dd>" + esc(fmtT(b.start_time)) + " – " + esc(fmtT(b.end_time)) + " (" + b.hours + "h)</dd></div>" +
      "<div><dt>Guests</dt><dd>" + b.guests + "</dd></div><div><dt>Total price</dt><dd>" + peso(b.total_price) + "</dd></div>" +
      "<div><dt>Contact</dt><dd>" + esc(b.contact_name) + "<br><small>" + esc(b.contact_email) + "</small></dd></div><div><dt>Booked on</dt><dd>" + esc(fmtShort(b.created_at)) + "</dd></div>" +
      (b.notes ? '<div class="wide"><dt>Notes</dt><dd>' + esc(b.notes) + "</dd></div>" : "") + "</dl>" +
      (b.status === "NO_SHOW" ? '<div class="notice warn2">This booking was marked as a no-show, so a penalty may apply to your account.</div>' : "") +
      (b.reviewed ? '<div class="notice ok">Your review: ' + starbar(b.review_rating) + (b.review_status !== "visible" ? " (waiting for approval)" : "") + "</div>" : "") +
      '<div class="bv-actions"><button class="btn btn-outline" id="bvBack" type="button">← My Bookings</button>' +
      '<button class="btn btn-outline" id="bvRoom" type="button">Room &amp; reviews</button>' +
      (b.can_cancel ? '<button class="btn btn-danger" id="bvCancel" type="button">Cancel booking</button>' : "") +
      (b.can_review ? '<button class="btn btn-primary" id="bvReview" type="button">★ Write a review</button>' : "") + "</div></div>");
    $("#bvBack").onclick = back;
    $("#bvRoom").onclick = async () => {
      let room = state.rooms.find((r) => r.id === b.room_id) || state.allRooms.find((r) => r.id === b.room_id);
      if (!room) { try { room = (await api("rooms/show.php", { query: { id: b.room_id } })).data.room; } catch (e) { toast(e.message); return; } }
      openRoomDetails(room);
    };
    if (b.can_cancel) $("#bvCancel").onclick = async () => {
      if (!confirm("Cancel booking " + b.booking_ref + "?")) return;
      try { await api("bookings/cancel.php", { method: "POST", body: { booking_ref: b.booking_ref } }); toast("Booking cancelled."); window.loadRooms(); loadStats(); back(); }
      catch (ex) { toast(ex.message); }
    };
    if (b.can_review) $("#bvReview").onclick = () => openReviewForm({ booking_ref: b.booking_ref, room_id: b.room_id, room_name: b.room_name }, back);
  }

  /* ---------------- suspended account notice ---------------- */
  function paintSuspend() {
    let bar = $("#suspendBar");
    const a = extra.account;
    if (state.user && a && a.suspended) {
      if (!bar) { bar = document.createElement("div"); bar.id = "suspendBar"; bar.className = "suspend-bar"; document.body.appendChild(bar); }
      bar.innerHTML = "<b>Account suspended.</b> You cannot make new bookings." + (a.suspended_reason ? " Reason: " + esc(a.suspended_reason) + "." : "") + " Please contact the administrator.";
    } else if (bar) bar.remove();
  }
  async function refreshAccount() {
    if (!state.token) { extra.account = null; paintSuspend(); return; }
    try { extra.account = (await api("account/status.php")).data.account; } catch (e) { extra.account = null; }
    paintSuspend();
  }
  const _reserve = window.reserve;
  window.reserve = function (room) {
    if (state.user && extra.account && extra.account.suspended) {
      toast("Your account is suspended, so you cannot make new bookings. Please contact the administrator.");
      return;
    }
    _reserve(room);
  };

  /* ---------------- admin: Admin Panel button + redirect after login ---------------- */
  const _renderNav = window.renderNav;
  window.renderNav = function () {
    _renderNav();
    if (state.user && state.user.role === "admin" && !$("#navAdmin")) {
      const b = document.createElement("button");
      b.className = "btn btn-ghost"; b.id = "navAdmin"; b.textContent = "Admin Panel";
      b.onclick = () => { location.href = "admin/index.html"; };
      const nb = $("#navBookings");
      if (nb) nb.before(b); else $("#navRight").prepend(b);
    }
  };
  const _afterLogin = window.afterLogin;
  window.afterLogin = async function (data, remember) {
    if (data.user && data.user.role === "admin") {
      saveSession(data.token, data.user, remember);
      toast("Welcome, administrator. Opening the admin dashboard…");
      location.href = "admin/index.html";
      return;
    }
    await _afterLogin(data, remember);
    refreshAccount();
  };
  const _doLogout = window.doLogout;
  window.doLogout = async function () { await _doLogout(); extra.account = null; paintSuspend(); };

  /* ---------------- live refresh: other accounts' bookings appear without reloading ---------------- */
  setInterval(() => {
    if (document.hidden) return;
    extra.tick += 1;
    if (extra.tick % 4 === 0) refreshAccount();           // catches a suspension while the person is online
    if ($("#modalRoot").innerHTML || !$("#authOverlay").hidden) return;
    window.loadRooms();                                     // room cards: Available / Booked
  }, 8000);

  window.renderNav();
  refreshRatings();
  refreshAccount();
})();
