/* UPGRADE 2 - book.html: auto-assign, interactive floor plan (rooms + hot desks), recurring bookings,
   waitlist, check-in, reschedule, calendar (.ics) and guest invites. Talks to the PHP API only. */
(function () {
  "use strict";
  const API = new URL("api/", document.baseURI).href;
  const $ = (s) => document.querySelector(s);
  const esc = (s) => String(s == null ? "" : s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const token = () => localStorage.getItem("cws_token") || sessionStorage.getItem("cws_token");
  const toD = (s) => new Date(String(s).replace(" ", "T"));
  const fDate = (s) => toD(s).toLocaleDateString([], { weekday: "short", month: "short", day: "numeric", year: "numeric" });
  const fTime = (s) => toD(s).toLocaleTimeString([], { hour: "numeric", minute: "2-digit" });
  const peso = (n) => "₱" + Number(n).toLocaleString();

  async function api(path, opts) {
    opts = opts || {};
    const h = {};
    if (opts.body) { h["Content-Type"] = "application/json"; }
    const t = token(); if (t) { h.Authorization = "Bearer " + t; }
    let res;
    try { res = await fetch(API + path, { method: opts.method || "GET", headers: h, body: opts.body ? JSON.stringify(opts.body) : undefined }); }
    catch (e) { const er = new Error("Cannot reach the server. Is Apache running?"); er.data = {}; throw er; }
    if (opts.raw && res.ok) { return res; }
    let j = {}; try { j = await res.json(); } catch (e) { /* not JSON */ }
    if (!res.ok || j.success === false) { const er = new Error(j.message || ("Error " + res.status)); er.data = j; er.status = res.status; throw er; }
    return j;
  }

  let toastT;
  function toast(msg, bad) {
    const t = $("#toast"); t.textContent = msg; t.className = "v3-toast" + (bad ? " bad" : ""); t.hidden = false;
    clearTimeout(toastT); toastT = setTimeout(() => { t.hidden = true; }, 4500);
  }

  /* ---------------------------------------------------------- setup */
  const state = { spaces: [], floor: null, picked: null, win: null, mine: null };
  const pad = (n) => String(n).padStart(2, "0");
  (function init() {
    const d = new Date(); d.setDate(d.getDate() + 1);
    $("#fDate").value = d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate());
    $("#fDate").min = new Date().getFullYear() + "-" + pad(new Date().getMonth() + 1) + "-" + pad(new Date().getDate());
    try {
      const u = JSON.parse(localStorage.getItem("cws_user") || sessionStorage.getItem("cws_user") || "null");
      if (u) { $("#who").textContent = "Hi, " + u.name; }
    } catch (e) { /* ignore */ }
    if (!token()) { notice('Please <a href="index.html"><u>log in on the homepage</u></a> first, then come back to this page.'); }
  })();
  function notice(html) { const n = $("#notice"); n.innerHTML = html; n.hidden = !html; }

  document.querySelectorAll(".v3-tab").forEach((b) => {
    b.onclick = () => {
      document.querySelectorAll(".v3-tab").forEach((x) => x.classList.toggle("on", x === b));
      $("#tab-find").hidden = b.dataset.tab !== "find"; $("#tab-mine").hidden = b.dataset.tab !== "mine";
      if (b.dataset.tab === "mine") { loadMine(); }
    };
  });
  const showTab = (t) => document.querySelector('.v3-tab[data-tab="' + t + '"]').click();

  function criteria() {
    return {
      type: $("#fType").value, date: $("#fDate").value, time: $("#fTime").value,
      hours: parseInt($("#fHours").value, 10) || 1, guests: parseInt($("#fGuests").value, 10) || 1,
      equipment: Array.from(document.querySelectorAll(".v3-eq input:checked")).map((c) => c.value),
    };
  }
  const splitDt = (s) => ({ date: String(s).slice(0, 10), time: String(s).slice(11, 16) });

  /* ---------------------------------------------------------- auto-assign */
  $("#form").addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const c = criteria(); const btn = $("#btnAuto"); btn.disabled = true; $("#result").innerHTML = "";
    try {
      const j = await api("bookings/auto_assign.php", { method: "POST", body: { space_type: c.type, date: c.date, time: c.time, hours: c.hours, attendees: c.guests, equipment: c.equipment } });
      showBooked(j.data.booking, "Best space assigned automatically.");
    } catch (e) {
      if (e.data && e.data.alternatives) { showAlternatives(e.message, e.data.alternatives, c); }
      else { $("#result").innerHTML = '<div class="v3-card v3-bad"><h3>Could not book</h3><p>' + esc(e.message) + "</p></div>"; }
    } finally { btn.disabled = false; }
  });

  function showBooked(b, lead) {
    $("#result").innerHTML = '<div class="v3-card v3-ok"><h3>✅ Booking confirmed: ' + esc(b.booking_ref) + "</h3><p>" + esc(lead || "") + " <b>" + esc(b.room.name) +
      "</b>" + (b.room.floor ? " (" + esc(b.room.floor) + ")" : "") + "<br>" + esc(fDate(b.start_time)) + ", " + esc(fTime(b.start_time)) + " to " + esc(fTime(b.end_time)) +
      " &middot; " + peso(b.total_price) + ' (shown only, no payment)<br><span class="muted">Check in between 15 minutes before the start and ' + esc(fTime(b.check_in_deadline)) +
      ", or the space is released. Calendar event: " + esc(b.calendar_event_id || "in progress") + '.</span></p><div class="v3-inline"><button class="btn btn-primary btn-sm" id="goMine" type="button">Open My schedule</button></div></div>';
    $("#goMine").onclick = () => showTab("mine");
    refreshPlanIfOpen();
  }

  function showAlternatives(msg, alts, c) {
    let h = '<div class="v3-card v3-bad"><h3>' + esc(msg) + "</h3>";
    if (!alts.length) { h += "<p>Try another date or time, or use the floor plan.</p></div>"; $("#result").innerHTML = h; return; }
    h += '<div class="v3-alts">';
    alts.forEach((a, i) => {
      h += '<div class="v3-alt"><div><b>' + esc(a.room_name) + "</b> (" + esc(a.type) + ", " + a.seats + " seats)<br><span class=\"muted\">" + esc(fDate(a.start_time)) + ", " + esc(fTime(a.start_time)) + " to " + esc(fTime(a.end_time)) +
        (a.same_time ? "" : " &middot; different time") + '</span></div><button class="btn btn-primary btn-sm" data-alt="' + i + '" type="button">Book this</button></div>';
    });
    $("#result").innerHTML = h + "</div></div>";
    document.querySelectorAll("[data-alt]").forEach((b) => {
      b.onclick = async () => {
        const a = alts[+b.dataset.alt]; const dt = splitDt(a.start_time); b.disabled = true;
        try {
          const j = await api("bookings/create.php", { method: "POST", body: { room_id: a.room_id, date: dt.date, time: dt.time, hours: c.hours, guests: c.guests } });
          showBooked(j.data.booking, "Booked.");
        } catch (e) {
          if (e.data && e.data.alternatives) { showAlternatives(e.message, e.data.alternatives, c); } else { toast(e.message, true); b.disabled = false; }
        }
      };
    });
  }

  /* ---------------------------------------------------------- floor plan */
  $("#btnPlan").onclick = () => loadPlan(true);
  function refreshPlanIfOpen() { if (!$("#planBox").hidden) { loadPlan(false); } }

  async function loadPlan(scroll) {
    const c = criteria();
    try {
      const j = await api("rooms/floorplan.php?" + new URLSearchParams({ date: c.date, time: c.time, hours: c.hours, guests: c.guests }));
      state.spaces = j.data.spaces; state.win = j.data.window;
      const floors = j.data.floors;
      if (!state.floor || floors.indexOf(state.floor) < 0) { state.floor = floors[0]; }
      $("#planBox").hidden = false; state.picked = null; $("#pick").hidden = true;
      drawPlan(floors);
      if (scroll) { $("#planBox").scrollIntoView({ behavior: "smooth", block: "start" }); }
    } catch (e) { toast(e.message, true); }
  }
  function drawPlan(floors) {
    const c = criteria();
    $("#floorTabs").innerHTML = floors.map((f) => '<button type="button" data-f="' + esc(f) + '" class="' + (f === state.floor ? "on" : "") + '">Floor ' + esc(f) + "</button>").join("");
    $("#floorTabs").querySelectorAll("button").forEach((b) => { b.onclick = () => { state.floor = b.dataset.f; state.picked = null; $("#pick").hidden = true; drawPlan(floors); }; });
    const typeOk = (s) => c.type === "any" || (c.type === "meeting_room" && s.type !== "Desk") || (c.type === "hot_desk" && s.type === "Desk") || c.type === s.type;
    const onFloor = state.spaces.filter((s) => s.floor === state.floor && typeOk(s));
    $("#plan").innerHTML = onFloor.filter((s) => s.x !== null).map((s) =>
      '<button type="button" class="sp ' + s.state + (state.picked && state.picked.id === s.id ? " sel" : "") + '" data-id="' + s.id + '" style="left:' + s.x + "%;top:" + s.y + "%;width:" + s.w + "%;height:" + s.h + '%" title="' + esc(s.name) + '">' +
      esc(s.name) + "<small>" + s.seats + (s.seats === 1 ? " seat" : " seats") + "</small></button>").join("");
    const un = onFloor.filter((s) => s.x === null);
    $("#unplaced").innerHTML = un.length ? "Not placed on the plan yet: " + un.map((s) => esc(s.name)).join(", ") : "";
    $("#plan").querySelectorAll(".sp").forEach((b) => { b.onclick = () => pickSpace(+b.dataset.id, floors); });
  }
  function pickSpace(id, floors) {
    const s = state.spaces.find((x) => x.id === id); if (!s) { return; }
    if (s.state === "toosmall") { toast(s.name + " seats " + s.seats + ", but you need " + $("#fGuests").value + ".", true); return; }
    if (s.state === "blackout") { toast(s.name + " is closed on this date.", true); return; }
    state.picked = s; drawPlan(floors);
    const c = criteria(); const box = $("#pick"); box.hidden = false;
    const when = esc(fDate(state.win.start)) + ", " + esc(fTime(state.win.start)) + " to " + esc(fTime(state.win.end));
    if (s.state === "booked") {
      box.innerHTML = "<h3>" + esc(s.name) + " is booked at that time</h3><p class=\"muted\">" + when + '</p><p>Join the waiting list and you will be notified in "My schedule" if it is freed.</p>' +
        '<div class="v3-inline"><button class="btn btn-primary btn-sm" id="btnWait" type="button">Join waiting list</button></div>';
      $("#btnWait").onclick = async () => {
        try { const j = await api("waitlist/join.php", { method: "POST", body: { room_id: s.id, date: c.date, time: c.time, hours: c.hours, guests: c.guests } }); toast(j.message); loadMine(); }
        catch (e) { toast(e.message, true); }
      };
      return;
    }
    box.innerHTML = "<h3>" + esc(s.name) + "</h3><p class=\"muted\">" + esc(s.type) + " &middot; " + s.seats + " seats &middot; " + esc(s.amenities.join(", ")) + "<br>" + when + " &middot; " + peso(s.price_per_hour * c.hours) + " (shown only)</p>" +
      '<div class="v3-inline"><label>Repeat <select id="rpt"><option value="">Does not repeat</option><option value="daily">Daily</option><option value="weekdays">Weekdays</option><option value="weekly">Weekly</option></select></label>' +
      '<label id="cntW" hidden>Times <input type="number" id="cnt" min="2" max="12" value="4" style="width:80px" /></label>' +
      '<button class="btn btn-primary btn-sm" id="btnBook" type="button">Confirm booking</button></div>';
    $("#rpt").onchange = () => { $("#cntW").hidden = !$("#rpt").value; };
    $("#btnBook").onclick = async () => {
      const btn = $("#btnBook"); btn.disabled = true;
      try {
        if ($("#rpt").value) {
          const j = await api("bookings/recurring.php", { method: "POST", body: { room_id: s.id, date: c.date, time: c.time, hours: c.hours, guests: c.guests, repeat: $("#rpt").value, count: parseInt($("#cnt").value, 10) || 2 } });
          const sk = j.data.skipped.length ? " Skipped: " + j.data.skipped.map((x) => x.date).join(", ") + "." : "";
          toast(j.message + "." + sk); $("#result").innerHTML = ""; showTab("mine");
        } else {
          const j = await api("bookings/create.php", { method: "POST", body: { room_id: s.id, date: c.date, time: c.time, hours: c.hours, guests: c.guests } });
          showBooked(j.data.booking, "Booked."); $("#pick").hidden = true; window.scrollTo({ top: 0, behavior: "smooth" });
        }
      } catch (e) {
        if (e.data && e.data.alternatives) { showAlternatives(e.message, e.data.alternatives, c); window.scrollTo({ top: 0, behavior: "smooth" }); loadPlan(false); }
        else { toast(e.message, true); }
        btn.disabled = false;
      }
    };
  }

  /* ---------------------------------------------------------- my schedule */
  async function loadMine() {
    if (!token()) { return; }
    try {
      const j = await api("bookings/manage.php"); state.mine = j.data;
      $("#graceTxt").textContent = j.data.policy.grace_minutes;
      if (j.data.account.suspended) { notice("Your account is suspended, so you cannot make new bookings. " + esc(j.data.account.suspended_reason || "")); }
      else if (j.data.account.no_shows >= 3) { notice("You have several no-shows. Advance booking may be restricted for a while."); }
      else { notice(""); }
      drawMine();
    } catch (e) { if (e.status === 401) { notice('Your session ended. <a href="index.html"><u>Log in again</u></a>.'); } else { toast(e.message, true); } }
  }
  const STL = { CONFIRMED: "Confirmed", COMPLETED: "Completed", CANCELLED: "Cancelled", NO_SHOW: "No-show", RELEASED: "Released (not checked in)" };
  function drawMine() {
    const d = state.mine; if (!d) { return; }
    const ready = d.waitlist.filter((w) => w.status === "NOTIFIED").length;
    $("#badge").hidden = !(ready || d.bookings.some((b) => b.can_check_in)); $("#badge").textContent = ready ? ready + " ready" : "check in";
    $("#mineList").innerHTML = d.bookings.length ? d.bookings.map((b) => {
      let h = '<div class="v3-b" data-ref="' + esc(b.booking_ref) + '"><div class="v3-b-top"><h3>' + esc(b.room_name) + ' <span class="muted">(' + esc(b.room_floor) + ")</span></h3><span class=\"v3-st " + esc(b.display_status) + '">' + esc(STL[b.display_status] || b.display_status) + "</span></div>" +
        "<div>" + esc(fDate(b.start_time)) + ", " + esc(fTime(b.start_time)) + " to " + esc(fTime(b.end_time)) + " &middot; " + b.guests + " guest" + (b.guests === 1 ? "" : "s") + " &middot; " + peso(b.total_price) +
        ' &middot; <span class="muted">' + esc(b.booking_ref) + (b.series_id ? " &middot; series " + esc(b.series_id) : "") + "</span></div>";
      if (b.checked_in_at) { h += '<div class="muted">✔ Checked in at ' + esc(fTime(b.checked_in_at)) + "</div>"; }
      else if (b.status === "CONFIRMED" && b.start_time > d.server_time) { h += '<div class="muted">Check-in opens at ' + esc(fTime(b.check_in_opens)) + " and closes at " + esc(fTime(b.check_in_closes)) + ".</div>"; }
      h += '<div class="v3-b-act">';
      if (b.can_check_in) { h += '<button class="btn btn-primary btn-sm" data-a="checkin" type="button">✅ Check in</button>'; }
      if (b.status === "CONFIRMED") { h += '<button class="btn btn-ghost btn-sm" data-a="ics" type="button">📅 Add to calendar (.ics)</button><button class="btn btn-ghost btn-sm" data-a="invite" type="button">👥 Invite guests' + (b.guest_invites ? " (" + b.guest_invites + ")" : "") + "</button>"; }
      if (b.can_reschedule) { h += '<button class="btn btn-ghost btn-sm" data-a="resched" type="button">🔁 Reschedule</button>'; }
      if (b.can_cancel) { h += '<button class="btn btn-ghost btn-sm" data-a="cancel" type="button">Cancel</button>'; }
      return h + '</div><div class="v3-extra"></div></div>';
    }).join("") : '<div class="v3-empty">No bookings yet. Use "Find a space".</div>';

    $("#waitList").innerHTML = d.waitlist.length ? d.waitlist.map((w) =>
      '<div class="v3-b" data-wid="' + w.id + '"><div class="v3-b-top"><h3>' + esc(w.room_name) + '</h3><span class="v3-st ' + esc(w.status) + '">' + (w.status === "NOTIFIED" ? "Available now" : "Waiting") + "</span></div><div>" +
      esc(fDate(w.start_time)) + ", " + esc(fTime(w.start_time)) + " to " + esc(fTime(w.end_time)) + '</div><div class="v3-b-act">' +
      (w.status === "NOTIFIED" ? '<button class="btn btn-primary btn-sm" data-a="wbook" type="button">Book it now</button>' : "") + '<button class="btn btn-ghost btn-sm" data-a="wleave" type="button">Leave list</button></div></div>').join("")
      : '<div class="v3-empty">You are not on any waiting list.</div>';

    document.querySelectorAll("#mineList .v3-b").forEach((card) => {
      const ref = card.dataset.ref; const b = d.bookings.find((x) => x.booking_ref === ref);
      card.querySelectorAll("[data-a]").forEach((btn) => { btn.onclick = () => bookingAction(btn.dataset.a, b, card, btn); });
    });
    document.querySelectorAll("#waitList .v3-b").forEach((card) => {
      const w = d.waitlist.find((x) => x.id === +card.dataset.wid);
      card.querySelectorAll("[data-a]").forEach((btn) => { btn.onclick = () => waitAction(btn.dataset.a, w, btn); });
    });
  }

  async function bookingAction(a, b, card, btn) {
    const extra = card.querySelector(".v3-extra");
    try {
      if (a === "checkin") { const j = await api("bookings/checkin.php", { method: "POST", body: { booking_ref: b.booking_ref } }); toast(j.message); }
      else if (a === "cancel") { if (!confirm("Cancel this booking?")) { return; } await api("bookings/cancel.php", { method: "POST", body: { booking_ref: b.booking_ref } }); toast("Booking cancelled."); }
      else if (a === "ics") {
        const res = await api("bookings/ics.php?booking_ref=" + encodeURIComponent(b.booking_ref), { raw: true });
        const url = URL.createObjectURL(await res.blob()); const l = document.createElement("a"); l.href = url; l.download = b.booking_ref + ".ics"; document.body.appendChild(l); l.click(); l.remove(); URL.revokeObjectURL(url);
        toast("Calendar file downloaded. Open it to add the event to Google, Outlook or Apple Calendar."); return;
      }
      else if (a === "invite") {
        extra.innerHTML = '<div class="v3-inline"><input id="gm" type="text" placeholder="guest1@mail.com, guest2@mail.com" style="min-width:280px;flex:1" /><button class="btn btn-primary btn-sm" id="gs" type="button">Create invite links</button></div><div id="gl"></div>';
        card.querySelector("#gs").onclick = async () => {
          try {
            const j = await api("bookings/invite.php", { method: "POST", body: { booking_ref: b.booking_ref, emails: card.querySelector("#gm").value } });
            card.querySelector("#gl").innerHTML = '<p class="muted">Send each guest their personal link. It downloads the calendar invite, no account needed.</p>' + j.data.guests.map((g) => '<div class="v3-links"><b>' + esc(g.email) + "</b><br>" + esc(g.invite_link) + "</div>").join("");
          } catch (e) { toast(e.message, true); }
        };
        return;
      }
      else if (a === "resched") {
        const s = toD(b.start_time); const ds = s.getFullYear() + "-" + pad(s.getMonth() + 1) + "-" + pad(s.getDate()); const ts = pad(s.getHours()) + ":" + pad(s.getMinutes());
        extra.innerHTML = '<div class="v3-inline"><input type="date" id="rd" value="' + ds + '" /><input type="time" id="rt" value="' + ts + '" step="3600" /><button class="btn btn-primary btn-sm" id="rs" type="button">Save new time</button></div>';
        card.querySelector("#rs").onclick = async () => {
          try { const j = await api("bookings/reschedule.php", { method: "POST", body: { booking_ref: b.booking_ref, date: card.querySelector("#rd").value, time: card.querySelector("#rt").value } }); toast(j.message); loadMine(); }
          catch (e) {
            let m = e.message;
            if (e.data && e.data.alternatives && e.data.alternatives.length) { m += " Try: " + e.data.alternatives.map((x) => x.room_name + " " + fTime(x.start_time)).join(", "); }
            toast(m, true);
          }
        };
        return;
      }
      loadMine();
    } catch (e) { toast(e.message, true); loadMine(); }
  }
  async function waitAction(a, w, btn) {
    try {
      if (a === "wleave") { await api("waitlist/leave.php", { method: "POST", body: { id: w.id } }); toast("You left the waiting list."); }
      else {
        const dt = splitDt(w.start_time); const hrs = Math.max(1, Math.round((toD(w.end_time) - toD(w.start_time)) / 3600000));
        const j = await api("bookings/create.php", { method: "POST", body: { room_id: w.room_id, date: dt.date, time: dt.time, hours: hrs, guests: w.guests } });
        toast("Booked: " + j.data.booking.booking_ref);
      }
      loadMine();
    } catch (e) { toast(e.message, true); loadMine(); }
  }

  /* ---------------------------------------------------------- background sweep: releases unclaimed bookings every minute */
  async function sweep() {
    try { await fetch(API + "bookings/sweep.php"); } catch (e) { /* offline */ }
    if (!$("#tab-mine").hidden) { loadMine(); }
  }
  setInterval(sweep, 60000);
  sweep();
  if (token()) { loadMine(); }
})();
