/* CoWorkSpace Admin Panel. Talks only to /api/admin/*.php. The server checks the admin role on EVERY request,
   so a normal user who opens this page sees no data (and is sent back to the website). */
(function () {
  "use strict";
  const API = new URL("../api/", document.baseURI).href;
  const $ = (s, r = document) => r.querySelector(s);
  const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const peso = (n) => "₱" + Number(n || 0).toLocaleString();
  const toD = (s) => new Date(String(s).replace(" ", "T"));
  const fD = (s) => (s ? toD(s).toLocaleDateString([], { month: "short", day: "numeric", year: "numeric" }) : "–");
  const fT = (s) => toD(s).toLocaleTimeString([], { hour: "numeric", minute: "2-digit" });
  const fDT = (s) => (s ? fD(s) + " " + fT(s) : "–");
  const stars = (n) => '<span class="starbar">' + "★".repeat(n) + "☆".repeat(5 - n) + "</span>";

  const store = () => (localStorage.getItem("cws_token") ? localStorage : sessionStorage);
  let token = localStorage.getItem("cws_token") || sessionStorage.getItem("cws_token");
  let me = null;

  function leave() { location.href = "../index.html"; }
  function toast(msg) {
    const r = $("#toastRoot");
    r.innerHTML = '<div class="toast">' + esc(msg) + "</div>";
    clearTimeout(toast.t); toast.t = setTimeout(() => { r.innerHTML = ""; }, 3800);
  }

  async function api(path, { method = "GET", body, query } = {}) {
    let url = API + path;
    if (query) {
      const q = {}; Object.keys(query).forEach((k) => { if (query[k] !== "" && query[k] !== null && query[k] !== undefined) q[k] = query[k]; });
      const qs = new URLSearchParams(q).toString(); if (qs) url += "?" + qs;
    }
    const headers = { Accept: "application/json", Authorization: "Bearer " + token };
    if (body !== undefined) headers["Content-Type"] = "application/json";
    let res, json;
    try { res = await fetch(url, { method, headers, body: body !== undefined ? JSON.stringify(body) : undefined }); }
    catch (e) { throw new Error("Cannot reach the server. Start Apache and MySQL in XAMPP."); }
    try { json = await res.json(); } catch (e) { throw new Error("The server answered with an error (HTTP " + res.status + "). Did you import database/upgrade.sql?"); }
    if (res.status === 401) { ["cws_token", "cws_user"].forEach((k) => { localStorage.removeItem(k); sessionStorage.removeItem(k); }); leave(); }
    if (!res.ok || json.success === false) { const e = new Error(json.message || "Request failed"); e.data = json; throw e; }
    return json;
  }

  /* ---------------- modal + form helpers ---------------- */
  function modal(html, wide) {
    const root = $("#modalRoot");
    root.innerHTML = '<div class="overlay" id="ov"><div class="modal' + (wide ? " wide" : "") + '">' + html + "</div></div>";
    const close = () => { root.innerHTML = ""; };
    $("#ov").onclick = (e) => { if (e.target.id === "ov") close(); };
    root.querySelectorAll("[data-x]").forEach((b) => { b.onclick = close; });
    return close;
  }
  // fields: [{name,label,type:text|textarea|number|select|checkbox,value,options:[[v,label]],placeholder,min,max,step}]
  function formModal({ title, intro, fields, submit, onSubmit }) {
    const field = (f) => {
      const v = f.value ?? "";
      if (f.type === "checkbox") return '<div class="f chk"><input type="checkbox" id="f_' + f.name + '"' + (f.value ? " checked" : "") + '><label for="f_' + f.name + '">' + esc(f.label) + "</label></div>";
      let input;
      if (f.type === "textarea") input = '<textarea id="f_' + f.name + '" rows="3" placeholder="' + esc(f.placeholder || "") + '">' + esc(v) + "</textarea>";
      else if (f.type === "select") input = '<select id="f_' + f.name + '">' + f.options.map(([val, lab]) => '<option value="' + esc(val) + '"' + (String(val) === String(v) ? " selected" : "") + ">" + esc(lab) + "</option>").join("") + "</select>";
      else input = '<input id="f_' + f.name + '" type="' + (f.type || "text") + '" value="' + esc(v) + '" placeholder="' + esc(f.placeholder || "") + '"' +
        (f.min !== undefined ? ' min="' + f.min + '"' : "") + (f.max !== undefined ? ' max="' + f.max + '"' : "") + (f.step ? ' step="' + f.step + '"' : "") + ">";
      return '<div class="f"><label for="f_' + f.name + '">' + esc(f.label) + "</label>" + input + "</div>";
    };
    const close = modal('<div class="mh"><h2>' + esc(title) + '</h2><button class="x" data-x type="button">✕</button></div>' +
      (intro ? '<p class="sub">' + intro + "</p>" : "") + '<form class="fm" id="fmForm" novalidate>' + fields.map(field).join("") +
      '<div class="err" id="fmErr" role="alert"></div><button class="btn" type="submit" id="fmBtn">' + esc(submit || "Save") + "</button></form>");
    $("#fmForm").onsubmit = async (e) => {
      e.preventDefault();
      const vals = {};
      fields.forEach((f) => { const el = $("#f_" + f.name); vals[f.name] = f.type === "checkbox" ? el.checked : f.type === "number" ? (el.value === "" ? "" : Number(el.value)) : el.value.trim(); });
      const btn = $("#fmBtn"); btn.disabled = true;
      try { await onSubmit(vals, close); } catch (ex) { $("#fmErr").textContent = ex.message; btn.disabled = false; }
    };
    const first = $("#fmForm input:not([type=checkbox]), #fmForm textarea"); if (first) first.focus();
  }

  /* ---------------- badges, tables, pager ---------------- */
  const BK = { CONFIRMED: ["Upcoming", "b-green"], COMPLETED: ["Completed", "b-blue"], CANCELLED: ["Cancelled", "b-red"], NO_SHOW: ["No-show", "b-amber"], RELEASED: ["Released", "b-amber"] };
  const bkBadge = (s) => '<span class="badge ' + (BK[s] || ["", "b-gray"])[1] + '">' + esc((BK[s] || [s])[0]) + "</span>";
  const userBadge = (s) => '<span class="badge ' + (s === "suspended" ? "b-red" : "b-green") + '">' + esc(s === "suspended" ? "Suspended" : "Active") + "</span>";
  const rvBadge = (s) => '<span class="badge ' + ({ visible: "b-green", flagged: "b-red", hidden: "b-gray" }[s] || "b-gray") + '">' + esc(s) + "</span>";
  const penBadge = (s) => '<span class="badge ' + (s === "ACTIVE" ? "b-red" : "b-gray") + '">' + esc(s === "ACTIVE" ? "Active" : "Waived") + "</span>";
  const TYPES = ["NO_SHOW", "LATE_CANCEL", "DAMAGE", "MISCONDUCT", "OTHER"];
  const typeLabel = (t) => t.replace("_", " ").toLowerCase().replace(/^./, (c) => c.toUpperCase());

  function tbl(cols, rows, empty) {
    if (!rows.length) return '<div class="empty">' + esc(empty || "Nothing found.") + "</div>";
    return '<div class="tw"><table><thead><tr>' + cols.map((c) => "<th" + (c.cls ? ' class="' + c.cls + '"' : "") + ">" + c.h + "</th>").join("") + "</tr></thead><tbody>" +
      rows.map((r) => "<tr>" + cols.map((c) => "<td" + (c.cls ? ' class="' + c.cls + '"' : "") + ">" + c.f(r) + "</td>").join("") + "</tr>").join("") + "</tbody></table></div>";
  }
  const pager = (m) => '<div class="pager"><span>' + m.total + " result" + (m.total === 1 ? "" : "s") + " • page " + m.page + " of " + m.pages + "</span><div>" +
    '<button type="button" data-page="' + (m.page - 1) + '"' + (m.page <= 1 ? " disabled" : "") + '>← Prev</button><button type="button" data-page="' + (m.page + 1) + '"' + (m.page >= m.pages ? " disabled" : "") + ">Next →</button></div></div>";
  const sel = (k, label, opts, val) => '<div><label>' + label + '</label><select data-k="' + k + '">' + opts.map(([v, l]) => '<option value="' + esc(v) + '"' + (String(v) === String(val) ? " selected" : "") + ">" + esc(l) + "</option>").join("") + "</select></div>";
  const txt = (k, label, val, ph, type) => '<div><label>' + label + '</label><input data-k="' + k + '" type="' + (type || "search") + '" value="' + esc(val) + '" placeholder="' + esc(ph || "") + '"></div>';

  // keeps the state of each screen's filters; any change reloads the screen from page 1
  const S = {
    users: { q: "", status: "all", role: "all", page: 1 },
    bookings: { q: "", status: "all", date: "", page: 1 },
    penalties: { q: "", status: "all", type: "all", page: 1 },
    reviews: { q: "", status: "all", rating: "", page: 1 },
    database: { table: "users", q: "", filter_col: "", filter_val: "", sort: "id", dir: "desc", page: 1 },
  };
  let focusKey = null;
  function bind(key, reload) {
    const st = S[key], root = $("#view");
    root.querySelectorAll("[data-k]").forEach((el) => {
      const apply = () => { st[el.dataset.k] = el.value; st.page = 1; if (el.tagName === "INPUT" && el.type !== "date") focusKey = el.dataset.k; reload(); };
      if (el.tagName === "SELECT" || el.type === "date") el.onchange = apply;
      else { let t; el.oninput = () => { clearTimeout(t); t = setTimeout(apply, 350); }; }
    });
    root.querySelectorAll("[data-page]").forEach((b) => { b.onclick = () => { st.page = Number(b.dataset.page); reload(); }; });
    if (focusKey) {
      const f = root.querySelector('[data-k="' + focusKey + '"]');
      if (f) { f.focus(); try { f.setSelectionRange(f.value.length, f.value.length); } catch (e) { /* not a text box */ } }
      focusKey = null;
    }
  }
  const heading = (title, lead, extra) => '<div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:end"><div><h1>' + title + '</h1><p class="lead">' + lead + "</p></div>" + (extra || "") + "</div>";
  const loading = () => { $("#view").innerHTML = '<div class="empty">Loading…</div>'; };
  const fail = (e) => { $("#view").innerHTML = '<div class="note bad">' + esc(e.message) + "</div>"; };

  /* ---------------- shared actions ---------------- */
  function suspendUser(id, name, after) {
    formModal({ title: "Suspend account", intro: "<b>" + esc(name) + "</b> will be blocked from making new bookings until you reactivate the account.",
      fields: [{ name: "reason", label: "Reason (shown to the user)", type: "textarea", placeholder: "Repeated no-shows…" }], submit: "Suspend account",
      onSubmit: async (v, close) => { await api("admin/user_action.php", { method: "POST", body: { user_id: id, action: "suspend", reason: v.reason } }); close(); toast("Account suspended."); after(); } });
  }
  async function unsuspendUser(id, after) {
    if (!confirm("Reactivate this account?")) return;
    try { await api("admin/user_action.php", { method: "POST", body: { user_id: id, action: "unsuspend" } }); toast("Account reactivated."); after(); } catch (e) { toast(e.message); }
  }
  function offerSuspend(res, userId, name, after) {
    if (res.data && res.data.suggest_suspend && confirm(name + " now has " + res.data.user_penalty_points + " active penalty points. Suspend this account?")) suspendUser(userId, name, after);
    else after();
  }
  function markNoShow(ref, userId, name, after) {
    formModal({ title: "Mark as no-show", intro: "Booking <b>" + esc(ref) + "</b> of <b>" + esc(name) + "</b>. The guest did not show up.",
      fields: [{ name: "issue_penalty", label: "Also issue a penalty", type: "checkbox", value: true },
        { name: "points", label: "Penalty points (0 to 10)", type: "number", value: 1, min: 0, max: 10 },
        { name: "fine", label: "Fine in pesos (optional)", type: "number", value: 0, min: 0, step: "0.01" },
        { name: "reason", label: "Reason (optional)", type: "text", placeholder: "No-show for booking " + ref }], submit: "Mark no-show",
      onSubmit: async (v, close) => {
        const res = await api("admin/booking_action.php", { method: "POST", body: { booking_ref: ref, action: "no_show", issue_penalty: v.issue_penalty, points: v.points || 0, fine: v.fine || 0, reason: v.reason } });
        close(); toast("Marked as no-show."); offerSuspend(res, userId, name, after);
      } });
  }
  async function bookingSimple(ref, action, confirmText, after) {
    if (!confirm(confirmText)) return;
    try { await api("admin/booking_action.php", { method: "POST", body: { booking_ref: ref, action } }); toast("Done."); after(); } catch (e) { toast(e.message); }
  }
  function issuePenalty(userId, name, after, userOptions) {
    const fields = [];
    if (userOptions) fields.push({ name: "user_id", label: "User", type: "select", options: userOptions, value: userOptions[0] && userOptions[0][0] });
    fields.push({ name: "type", label: "Type", type: "select", options: TYPES.map((t) => [t, typeLabel(t)]), value: "MISCONDUCT" },
      { name: "reason", label: "Reason (required)", type: "textarea", placeholder: "What happened?" },
      { name: "points", label: "Penalty points (0 to 10)", type: "number", value: 1, min: 0, max: 10 },
      { name: "fine", label: "Fine in pesos (optional)", type: "number", value: 0, min: 0, step: "0.01" },
      { name: "booking_ref", label: "Related booking ref (optional)", type: "text", placeholder: "SB-XXXXXX" });
    formModal({ title: "Issue a penalty", intro: userOptions ? "" : "For <b>" + esc(name) + "</b>.", fields, submit: "Issue penalty",
      onSubmit: async (v, close) => {
        const uid = userOptions ? Number(v.user_id) : userId;
        const nm = userOptions ? ((userOptions.find((o) => String(o[0]) === String(uid)) || [])[1] || "this user") : name;
        const res = await api("admin/penalty_action.php", { method: "POST", body: { action: "issue", user_id: uid, type: v.type, reason: v.reason, points: v.points || 0, fine: v.fine || 0, booking_ref: v.booking_ref } });
        close(); toast("Penalty issued."); offerSuspend(res, uid, nm, after);
      } });
  }
  function waivePenalty(id, after) {
    formModal({ title: "Waive penalty", intro: "The penalty stays in the history but no longer counts.", fields: [{ name: "note", label: "Note (optional)", type: "text" }], submit: "Waive penalty",
      onSubmit: async (v, close) => { await api("admin/penalty_action.php", { method: "POST", body: { action: "waive", penalty_id: id, note: v.note } }); close(); toast("Penalty waived."); after(); } });
  }
  function reviewAct(id, action, after) {
    if (action === "restore") { api("admin/review_action.php", { method: "POST", body: { review_id: id, action } }).then(() => { toast("Review is visible again."); after(); }).catch((e) => toast(e.message)); return; }
    if (action === "delete") { if (!confirm("Delete this review permanently?")) return; api("admin/review_action.php", { method: "POST", body: { review_id: id, action } }).then(() => { toast("Review deleted."); after(); }).catch((e) => toast(e.message)); return; }
    formModal({ title: action === "flag" ? "Flag review" : "Hide review", intro: action === "flag" ? "Flagged reviews are not shown to the public until you restore them." : "Hidden reviews disappear from the website and from the rating averages.",
      fields: [{ name: "reason", label: "Reason (optional)", type: "text", placeholder: "Offensive, fake, spam…" }], submit: action === "flag" ? "Flag review" : "Hide review",
      onSubmit: async (v, close) => { await api("admin/review_action.php", { method: "POST", body: { review_id: id, action, reason: v.reason } }); close(); toast("Review " + (action === "flag" ? "flagged" : "hidden") + "."); after(); } });
  }

  /* ---------------- DASHBOARD ---------------- */
  async function dashboard() {
    loading();
    try {
      const d = (await api("admin/overview.php")).data, s = d.stats;
      const card = (n, label, go, alert) => '<div class="stat' + (alert && n > 0 ? " alert" : "") + '" data-go="' + go + '"><b>' + n + "</b><span>" + label + "</span></div>";
      $("#view").innerHTML = heading("Dashboard", "Everything happening in CoWorkSpace.") +
        '<div class="cards">' + card(s.users, "Registered users", "users") + card(s.rooms, "Active rooms", "rooms") + card(s.bookings_today, "Bookings today", "bookings") + card(s.upcoming, "Upcoming bookings", "bookings") +
        card(s.completed, "Completed bookings", "bookings") + card(s.cancelled, "Cancelled", "bookings") + card(s.no_shows, "No-shows", "bookings", true) +
        card(s.active_penalties, "Active penalties (" + s.penalty_points + " pts)", "penalties", true) + card(s.suspended_users, "Suspended users", "users", true) +
        card(s.reviews_flagged, "Reviews waiting for you", "reviews", true) + card(s.reviews_hidden, "Hidden reviews", "reviews") + card(peso(s.revenue_completed), "Revenue (completed)", "bookings") + "</div>" +
        "<h3>Latest bookings</h3>" + tbl([
          { h: "Ref", f: (r) => "<b>" + esc(r.booking_ref) + "</b>" }, { h: "Guest", f: (r) => esc(r.user_name) }, { h: "Room", f: (r) => esc(r.room_name) },
          { h: "When", f: (r) => esc(fD(r.start_time)) + "<small>" + esc(fT(r.start_time)) + " – " + esc(fT(r.end_time)) + "</small>" }, { h: "Total", f: (r) => peso(r.total_price) }, { h: "Status", f: (r) => bkBadge(r.display_status) }], d.recent_bookings, "No bookings yet.") +
        "<h3>Reviews waiting for a decision</h3>" + (d.flagged_reviews.length ? d.flagged_reviews.map((r) => '<div class="rvcard flagged"><div class="top"><b>' + esc(r.author_name) + "</b>" + stars(r.rating) + "</div><p>" + esc(r.comment) + '</p><div class="reason">' + esc(r.flag_reason || "") + "</div></div>").join("") +
          '<button class="btn ghost" data-go="reviews">Open review moderation →</button>' : '<div class="empty panel">No flagged reviews. 🎉</div>');
    } catch (e) { fail(e); }
  }

  /* ---------------- USERS ---------------- */
  async function users() {
    const st = S.users; loading();
    try {
      const d = (await api("admin/users.php", { query: { q: st.q, status: st.status, role: st.role, page: st.page } })).data;
      $("#view").innerHTML = heading("Users", "Accounts, their bookings, no-shows and penalties.") + '<div class="panel"><div class="fbar">' +
        txt("q", "Search", st.q, "Name or email") + sel("status", "Status", [["all", "All"], ["active", "Active"], ["suspended", "Suspended"]], st.status) +
        sel("role", "Role", [["all", "All"], ["user", "Users"], ["admin", "Admins"]], st.role) + "</div>" +
        tbl([
          { h: "ID", f: (u) => u.id }, { h: "User", f: (u) => '<button class="link" data-u="' + u.id + '">' + esc(u.name) + "</button><small>" + esc(u.email) + "</small>" },
          { h: "Role", f: (u) => '<span class="badge ' + (u.role === "admin" ? "b-navy" : "b-gray") + '">' + esc(u.role) + "</span>" }, { h: "Status", f: (u) => userBadge(u.status) + (u.suspended_reason ? "<small>" + esc(u.suspended_reason) + "</small>" : "") },
          { h: "Bookings", f: (u) => u.total_bookings + "<small>" + u.upcoming + " upcoming • " + u.completed + " done • " + u.cancelled + " cancelled</small>" },
          { h: "No-shows", f: (u) => (u.no_shows ? '<span class="badge b-amber">' + u.no_shows + "</span>" : "0") },
          { h: "Penalty pts", f: (u) => (u.penalty_points ? '<span class="badge b-red">' + u.penalty_points + "</span>" : "0") + (u.penalty_fines ? "<small>" + peso(u.penalty_fines) + "</small>" : "") },
          { h: "Joined", f: (u) => esc(fD(u.created_at)) },
          { h: "", cls: "nowrap", f: (u) => '<div class="acts"><button class="btn sm ghost" data-u="' + u.id + '">View</button>' + (u.role === "admin" ? "" :
            (u.status === "suspended" ? '<button class="btn sm ok" data-unsus="' + u.id + '">Reactivate</button>' : '<button class="btn sm danger" data-sus="' + u.id + '" data-n="' + esc(u.name) + '">Suspend</button>') +
            '<button class="btn sm ghost" data-pen="' + u.id + '" data-n="' + esc(u.name) + '">Penalty</button>') + "</div>" }], d.users) + pager(d.page) + "</div>";
      bind("users", users);
    } catch (e) { fail(e); }
  }

  async function userDetail(id) {
    try {
      const d = (await api("admin/users.php", { query: { id } })).data, u = d.user, a = d.account, c = d.booking_counts;
      const again = () => { userDetail(id); VIEWS[current](); };
      const now = Date.now();
      const bkActs = (b) => {
        let h = "";
        if (b.display_status === "NO_SHOW") h += '<button class="btn sm ghost" data-undo="' + esc(b.booking_ref) + '">Undo no-show</button>';
        if ((b.display_status === "CONFIRMED" || b.display_status === "COMPLETED") && toD(b.start_time) <= now) h += '<button class="btn sm danger" data-noshow="' + esc(b.booking_ref) + '">No-show</button>';
        if (b.display_status === "CONFIRMED" && toD(b.end_time) > now) h += '<button class="btn sm ghost" data-cancel="' + esc(b.booking_ref) + '">Cancel</button>';
        return '<div class="acts">' + h + "</div>";
      };
      modal('<div class="mh"><div><h2>' + esc(u.name) + " " + userBadge(u.status) + '</h2><p class="sub">' + esc(u.email) + " • " + esc(u.role) + " • joined " + esc(fD(u.created_at)) + " • " + esc(u.provider) + '</p></div><button class="x" data-x type="button">✕</button></div>' +
        (a.suspended ? '<div class="note bad"><b>Suspended</b>' + (a.suspended_reason ? ": " + esc(a.suspended_reason) : "") + " (" + esc(fDT(a.suspended_at)) + ")</div>" : "") +
        (!a.suspended && u.role !== "admin" && a.penalty_points >= d.suggest_suspend_at ? '<div class="note warn">This user has ' + a.penalty_points + " active penalty points. Consider suspending the account.</div>" : "") +
        '<div class="chiprow"><div><b>' + (c.CONFIRMED || 0) + "</b>Upcoming</div><div><b>" + (c.COMPLETED || 0) + "</b>Completed</div><div><b>" + (c.CANCELLED || 0) + "</b>Cancelled</div><div><b>" + (c.NO_SHOW || 0) + "</b>No-shows</div><div><b>" + a.penalty_points + "</b>Penalty points</div><div><b>" + peso(a.penalty_fines) + "</b>Active fines</div></div>" +
        (u.role === "admin" ? "" : '<div class="acts" style="margin:6px 0 4px">' + (a.suspended ? '<button class="btn ok" id="dUnsus">Reactivate account</button>' : '<button class="btn danger" id="dSus">Suspend account</button>') + '<button class="btn ghost" id="dPen">Issue penalty</button></div>') +
        "<h3>Booking history</h3>" + tbl([{ h: "Ref", f: (b) => "<b>" + esc(b.booking_ref) + "</b>" }, { h: "Room", f: (b) => esc(b.room_name) },
          { h: "When", f: (b) => esc(fD(b.start_time)) + "<small>" + esc(fT(b.start_time)) + " – " + esc(fT(b.end_time)) + "</small>" }, { h: "Total", f: (b) => peso(b.total_price) },
          { h: "Status", f: (b) => bkBadge(b.display_status) + (b.active_penalties > 0 ? '<small style="color:#b3261e">penalty issued</small>' : "") }, { h: "", cls: "nowrap", f: bkActs }], d.bookings, "No bookings yet.") +
        "<h3>Penalties</h3>" + tbl([{ h: "Type", f: (p) => esc(typeLabel(p.type)) }, { h: "Reason", f: (p) => esc(p.reason) + (p.waive_note ? "<small>Waived: " + esc(p.waive_note) + "</small>" : "") }, { h: "Pts", f: (p) => p.points }, { h: "Fine", f: (p) => peso(p.fine) },
          { h: "Booking", f: (p) => esc(p.booking_ref || "–") }, { h: "Status", f: (p) => penBadge(p.status) }, { h: "Issued", f: (p) => esc(fD(p.created_at)) + "<small>" + esc(p.issued_by || "") + "</small>" },
          { h: "", f: (p) => (p.status === "ACTIVE" ? '<button class="btn sm ghost" data-waive="' + p.id + '">Waive</button>' : "") }], d.penalties, "No penalties.") +
        "<h3>Reviews written</h3>" + tbl([{ h: "Room", f: (r) => esc(r.room_name || "General") }, { h: "Rating", f: (r) => stars(Number(r.rating)) }, { h: "Comment", f: (r) => '<div class="cell" title="' + esc(r.comment) + '">' + esc(r.comment) + "</div>" },
          { h: "Status", f: (r) => rvBadge(r.status) }, { h: "Date", f: (r) => esc(fD(r.created_at)) }], d.reviews, "No reviews.") , true);
      const root = $("#modalRoot");
      if ($("#dSus")) $("#dSus").onclick = () => suspendUser(id, u.name, again);
      if ($("#dUnsus")) $("#dUnsus").onclick = () => unsuspendUser(id, again);
      if ($("#dPen")) $("#dPen").onclick = () => issuePenalty(id, u.name, again);
      root.onclick = (e) => {
        const g = (k) => e.target.closest("[" + k + "]");
        if (g("data-noshow")) markNoShow(g("data-noshow").dataset.noshow, id, u.name, again);
        else if (g("data-undo")) bookingSimple(g("data-undo").dataset.undo, "undo_no_show", "Remove the no-show and waive its penalty?", again);
        else if (g("data-cancel")) bookingSimple(g("data-cancel").dataset.cancel, "cancel", "Cancel this booking?", again);
        else if (g("data-waive")) waivePenalty(Number(g("data-waive").dataset.waive), again);
      };
    } catch (e) { toast(e.message); }
  }

  /* ---------------- BOOKINGS ---------------- */
  async function bookings() {
    const st = S.bookings; loading();
    try {
      const d = (await api("admin/bookings.php", { query: { q: st.q, status: st.status, date: st.date, page: st.page } })).data;
      $("#view").innerHTML = heading("Bookings", "All reservations. Mark no-shows and cancel bookings here.") + '<div class="panel"><div class="fbar">' +
        txt("q", "Search", st.q, "Ref, guest, room") + sel("status", "Status", [["all", "All"], ["CONFIRMED", "Upcoming"], ["COMPLETED", "Completed"], ["CANCELLED", "Cancelled"], ["NO_SHOW", "No-show"], ["RELEASED", "Released"]], st.status) +
        txt("date", "Date", st.date, "", "date") + "</div>" +
        tbl([{ h: "Ref", f: (b) => "<b>" + esc(b.booking_ref) + "</b>" },
          { h: "Guest", f: (b) => '<button class="link" data-u="' + b.user_id + '">' + esc(b.user_name) + "</button><small>" + esc(b.user_email) + "</small>" }, { h: "Room", f: (b) => esc(b.room_name) },
          { h: "When", f: (b) => esc(fD(b.start_time)) + "<small>" + esc(fT(b.start_time)) + " – " + esc(fT(b.end_time)) + " (" + b.hours + "h)</small>" }, { h: "Guests", f: (b) => b.guests },
          { h: "Total", f: (b) => peso(b.total_price) }, { h: "Status", f: (b) => bkBadge(b.display_status) + (b.active_penalties > 0 ? '<small style="color:#b3261e">penalty issued</small>' : "") },
          { h: "", cls: "nowrap", f: (b) => '<div class="acts">' + (b.can_mark_no_show ? '<button class="btn sm danger" data-noshow="' + esc(b.booking_ref) + '" data-uid="' + b.user_id + '" data-n="' + esc(b.user_name) + '">No-show</button>' : "") +
            (b.can_undo_no_show ? '<button class="btn sm ghost" data-undo="' + esc(b.booking_ref) + '">Undo no-show</button>' : "") + (b.can_cancel ? '<button class="btn sm ghost" data-cancel="' + esc(b.booking_ref) + '">Cancel</button>' : "") + "</div>" }], d.bookings) + pager(d.page) + "</div>";
      bind("bookings", bookings);
    } catch (e) { fail(e); }
  }

  /* ---------------- PENALTIES ---------------- */
  async function penalties() {
    const st = S.penalties; loading();
    try {
      const d = (await api("admin/penalties.php", { query: { q: st.q, status: st.status, type: st.type, page: st.page } })).data;
      $("#view").innerHTML = heading("Penalties", "No-shows and other penalties given to accounts.", '<button class="btn" id="newPen">+ Issue penalty</button>') + '<div class="panel"><div class="fbar">' +
        txt("q", "Search", st.q, "User, reason, booking") + sel("status", "Status", [["all", "All"], ["ACTIVE", "Active"], ["WAIVED", "Waived"]], st.status) +
        sel("type", "Type", [["all", "All types"]].concat(TYPES.map((t) => [t, typeLabel(t)])), st.type) + "</div>" +
        tbl([{ h: "ID", f: (p) => p.id }, { h: "User", f: (p) => '<button class="link" data-u="' + p.user_id + '">' + esc(p.user_name) + "</button><small>" + esc(p.user_email) + "</small>" + (p.user_status === "suspended" ? '<small style="color:#b3261e">suspended</small>' : "") },
          { h: "Type", f: (p) => esc(typeLabel(p.type)) }, { h: "Reason", f: (p) => esc(p.reason) + (p.waive_note ? "<small>Waived: " + esc(p.waive_note) + "</small>" : "") }, { h: "Pts", f: (p) => p.points }, { h: "Fine", f: (p) => peso(p.fine) },
          { h: "Booking", f: (p) => esc(p.booking_ref || "–") }, { h: "Status", f: (p) => penBadge(p.status) }, { h: "Issued", f: (p) => esc(fDT(p.created_at)) + "<small>" + esc(p.issued_by || "") + "</small>" },
          { h: "", f: (p) => (p.status === "ACTIVE" ? '<button class="btn sm ghost" data-waive="' + p.id + '">Waive</button>' : "") }], d.penalties) + pager(d.page) + "</div>";
      bind("penalties", penalties);
      $("#newPen").onclick = async () => {
        try {
          const ul = (await api("admin/users.php", { query: { role: "user", per: 100 } })).data.users;
          if (!ul.length) return toast("There are no user accounts yet.");
          issuePenalty(null, null, penalties, ul.map((u) => [u.id, u.name + " (" + u.email + ")"]));
        } catch (e) { toast(e.message); }
      };
    } catch (e) { fail(e); }
  }

  /* ---------------- REVIEW MODERATION ---------------- */
  async function reviews() {
    const st = S.reviews; loading();
    try {
      const d = (await api("admin/reviews.php", { query: { q: st.q, status: st.status, rating: st.rating, page: st.page } })).data, c = d.counts;
      const tab = (k, l, n) => '<button type="button" class="tab' + (st.status === k ? " active" : "") + '" data-tab="' + k + '">' + l + (n !== undefined ? " (" + n + ")" : "") + "</button>";
      $("#view").innerHTML = heading("Review moderation", "Flag, hide, restore or delete reviews that are fake, offensive, spam or harmful. Only <b>visible</b> reviews count on the website.") +
        '<div class="tabs">' + tab("all", "All", c.visible + c.flagged + c.hidden) + tab("flagged", "Flagged", c.flagged) + tab("visible", "Visible", c.visible) + tab("hidden", "Hidden", c.hidden) + "</div>" +
        '<div class="panel"><div class="fbar">' + txt("q", "Search", st.q, "Comment, author, room") + sel("rating", "Stars", [["", "Any"], [5, "5 ★"], [4, "4 ★"], [3, "3 ★"], [2, "2 ★"], [1, "1 ★"]], st.rating) + "</div>" +
        (d.reviews.length ? d.reviews.map((r) => '<div class="rvcard ' + (r.status === "flagged" ? "flagged" : "") + '"><div class="top"><div><b>' + esc(r.author_name) + "</b> " + stars(r.rating) + "</div><div>" + rvBadge(r.status) + "</div></div>" +
          "<p>" + esc(r.comment) + "</p>" + (r.flag_reason ? '<div class="reason">⚑ ' + esc(r.flag_reason) + "</div>" : "") +
          '<div class="meta"><span>' + esc(r.room_name || "General testimonial") + "</span>" + (r.booking_ref ? "<span>Booking " + esc(r.booking_ref) + "</span>" : "") + "<span>" + esc(fDT(r.created_at)) + "</span>" +
          (r.user_id ? '<span>Author: <button class="link" data-u="' + r.user_id + '">' + esc(r.user_email || "view") + "</button>" + (r.user_status === "suspended" ? " (suspended)" : "") + "</span>" : "") + "</div>" +
          '<div class="acts" style="margin-top:10px">' + (r.status !== "visible" ? '<button class="btn sm ok" data-rv="restore" data-id="' + r.id + '">Restore</button>' : "") +
          (r.status !== "flagged" ? '<button class="btn sm ghost" data-rv="flag" data-id="' + r.id + '">Flag</button>' : "") + (r.status !== "hidden" ? '<button class="btn sm ghost" data-rv="hide" data-id="' + r.id + '">Hide</button>' : "") +
          '<button class="btn sm danger" data-rv="delete" data-id="' + r.id + '">Delete</button></div></div>').join("") : '<div class="empty">No reviews found.</div>') + pager(d.page) + "</div>";
      bind("reviews", reviews);
      $("#view").querySelectorAll("[data-tab]").forEach((b) => { b.onclick = () => { st.status = b.dataset.tab; st.page = 1; reviews(); }; });
    } catch (e) { fail(e); }
  }

  /* ---------------- ROOMS ---------------- */
  async function rooms() {
    loading();
    try {
      const d = (await api("admin/rooms.php")).data;
      window.__rooms = d.rooms;
      $("#view").innerHTML = heading("Rooms", "Add or edit rooms. An inactive room is hidden from the website (old bookings stay).", '<button class="btn" id="newRoom">+ Add room</button>') +
        '<div class="panel">' + tbl([{ h: "", f: (r) => '<div class="thumb" style="background-image:url(../' + esc(r.image || "") + ')"></div>' }, { h: "Room", f: (r) => "<b>" + esc(r.name) + "</b><small>" + esc(r.type) + " • " + esc(r.amenities.join(", ")) + "</small>" },
          { h: "Seats", f: (r) => r.seats }, { h: "Size", f: (r) => esc(r.size) }, { h: "Price/hr", f: (r) => peso(r.price_per_hour) },
          { h: "Bookings", f: (r) => r.bookings_total + "<small>" + r.upcoming + " upcoming</small>" }, { h: "Rating", f: (r) => (r.reviews_count ? stars(Math.round(r.avg_rating)) + "<small>" + r.avg_rating + " (" + r.reviews_count + ")</small>" : "–") },
          { h: "Status", f: (r) => '<span class="badge ' + (r.is_active ? "b-green" : "b-gray") + '">' + (r.is_active ? "Active" : "Inactive") + "</span>" },
          { h: "", cls: "nowrap", f: (r) => '<div class="acts"><button class="btn sm ghost" data-edit="' + r.id + '">Edit</button><button class="btn sm ' + (r.is_active ? "danger" : "ok") + '" data-toggle="' + r.id + '">' + (r.is_active ? "Deactivate" : "Activate") + "</button></div>" }], d.rooms) + "</div>";
      $("#newRoom").onclick = () => roomForm(null);
    } catch (e) { fail(e); }
  }
  function roomForm(r) {
    formModal({ title: r ? "Edit room" : "Add room", fields: [
      { name: "name", label: "Name", value: r ? r.name : "" }, { name: "type", label: "Type", type: "select", options: ["Boardroom", "Training", "Huddle", "Desk"].map((t) => [t, t]), value: r ? r.type : "Boardroom" },
      { name: "seats", label: "Seats", type: "number", value: r ? r.seats : 8, min: 1 }, { name: "size_sqm", label: "Size (square meters)", type: "number", value: r ? r.size_sqm : 20, min: 1 },
      { name: "price_per_hour", label: "Price per hour (₱)", type: "number", value: r ? r.price_per_hour : 1000, min: 0, step: "0.01" },
      { name: "imagefile", label: "Upload a picture (JPG, PNG or WEBP, max 3 MB)", type: "file" },
      { name: "image", label: "Current picture path (filled automatically after an upload)", value: r ? r.image || "" : "", placeholder: "images/room1.jpg" },
      { name: "amenities", label: "Amenities (separate with commas)", value: r ? r.amenities.join(", ") : "WiFi", placeholder: "WiFi, Projector, Whiteboard" },
      { name: "is_active", label: "Active (shown on the website)", type: "checkbox", value: r ? r.is_active : true }], submit: r ? "Save changes" : "Add room",
      onSubmit: async (v, close) => {
        const body = { name: v.name, type: v.type, seats: v.seats, size_sqm: v.size_sqm, price_per_hour: v.price_per_hour, image: v.image, amenities: v.amenities, is_active: v.is_active };
        const pic = $("#f_imagefile") && $("#f_imagefile").files[0];
        if (pic) {   // upload the chosen picture first, then save the room with its new path
          if (pic.size > 3 * 1024 * 1024) throw new Error("The picture is too big. Maximum is 3 MB.");
          const fd = new FormData(); fd.append("image", pic);
          let up, uj;
          try { up = await fetch(API + "admin/upload_image.php", { method: "POST", headers: { Authorization: "Bearer " + token }, body: fd }); uj = await up.json(); }
          catch (e) { throw new Error("The picture could not be uploaded. Check the file and try again."); }
          if (!up.ok || uj.success === false) throw new Error(uj.message || "The picture could not be uploaded.");
          body.image = uj.data.path;
        }
        if (r) body.id = r.id;
        await api("admin/room_save.php", { method: "POST", body }); close(); toast(r ? "Room updated." : "Room added."); rooms();
      } });
  }

  /* ---------------- DATABASE VIEWER (read-only) ---------------- */
  async function database() {
    const st = S.database; loading();
    try {
      const list = (await api("admin/database.php")).data.tables;
      const d = (await api("admin/database.php", { query: { table: st.table, q: st.q, filter_col: st.filter_col, filter_val: st.filter_val, sort: st.sort, dir: st.dir, page: st.page } })).data;
      const cell = (v) => (v === null ? '<span class="badge b-gray">NULL</span>' : '<div class="cell" title="' + esc(v) + '">' + esc(v) + "</div>");
      $("#view").innerHTML = heading('Database viewer <span class="ro">READ-ONLY</span>', "Look at the real data in the system database. Password hashes and login tokens are never shown.") +
        '<div class="tabs">' + list.map((t) => '<button type="button" class="tab' + (t.table === st.table ? " active" : "") + '" data-table="' + t.table + '">' + t.table + " (" + t.rows + ")</button>").join("") + "</div>" +
        '<div class="panel"><div class="fbar">' + txt("q", "Search", st.q, "Search text columns") + sel("filter_col", "Filter column", [["", "None"]].concat(d.filters.map((f) => [f, f])), st.filter_col) +
        txt("filter_val", "Equals", st.filter_val, "e.g. CONFIRMED") + "</div>" +
        tbl(d.columns.map((c) => ({ h: esc(c) + (st.sort === c ? (st.dir === "asc" ? " ▲" : " ▼") : ""), cls: "sortable", col: c, f: (r) => cell(r[c]) })), d.rows, "This table has no matching rows.") + pager(d.page) + "</div>";
      bind("database", database);
      $("#view").querySelectorAll("[data-table]").forEach((b) => { b.onclick = () => { Object.assign(st, { table: b.dataset.table, q: "", filter_col: "", filter_val: "", sort: "id", dir: "desc", page: 1 }); database(); }; });
      $("#view").querySelectorAll("th.sortable").forEach((th, i) => { th.onclick = () => { const c = d.columns[i]; st.dir = st.sort === c && st.dir === "desc" ? "asc" : "desc"; st.sort = c; st.page = 1; database(); }; });
    } catch (e) { fail(e); }
  }

  /* ---------------- routing ---------------- */
  const VIEWS = { dashboard, users, bookings, penalties, reviews, rooms, database };
  let current = "dashboard";
  function route() {
    const name = (location.hash || "#dashboard").slice(1);
    current = VIEWS[name] ? name : "dashboard";
    $("#menu").querySelectorAll("a").forEach((a) => a.classList.toggle("active", a.dataset.v === current));
    VIEWS[current]();
  }
  window.addEventListener("hashchange", route);

  // one click handler for the buttons that are the same on every screen
  document.addEventListener("click", (e) => {
    const t = (k) => e.target.closest("[" + k + "]");
    const reloadCurrent = () => VIEWS[current]();
    if (t("data-go")) { location.hash = "#" + t("data-go").dataset.go; return; }
    if (t("data-u") && !$("#modalRoot").contains(e.target)) { userDetail(Number(t("data-u").dataset.u)); return; }
    if (t("data-sus")) { suspendUser(Number(t("data-sus").dataset.sus), t("data-sus").dataset.n, reloadCurrent); return; }
    if (t("data-unsus")) { unsuspendUser(Number(t("data-unsus").dataset.unsus), reloadCurrent); return; }
    if (t("data-pen")) { issuePenalty(Number(t("data-pen").dataset.pen), t("data-pen").dataset.n, reloadCurrent); return; }
    if ($("#view").contains(e.target)) {
      if (t("data-noshow")) { const b = t("data-noshow"); markNoShow(b.dataset.noshow, Number(b.dataset.uid), b.dataset.n, reloadCurrent); }
      else if (t("data-undo")) bookingSimple(t("data-undo").dataset.undo, "undo_no_show", "Remove the no-show and waive its penalty?", reloadCurrent);
      else if (t("data-cancel")) bookingSimple(t("data-cancel").dataset.cancel, "cancel", "Cancel this booking?", reloadCurrent);
      else if (t("data-waive")) waivePenalty(Number(t("data-waive").dataset.waive), reloadCurrent);
      else if (t("data-rv")) reviewAct(Number(t("data-rv").dataset.id), t("data-rv").dataset.rv, reloadCurrent);
      else if (t("data-edit")) roomForm(window.__rooms.find((r) => r.id === Number(t("data-edit").dataset.edit)));
      else if (t("data-toggle")) {
        const r = window.__rooms.find((x) => x.id === Number(t("data-toggle").dataset.toggle));
        if (r && confirm((r.is_active ? "Hide " : "Show ") + r.name + " on the website?")) api("admin/room_save.php", { method: "POST", body: { id: r.id, is_active: !r.is_active } }).then(() => { toast("Room updated."); rooms(); }).catch((x) => toast(x.message));
      }
    }
  });
  document.addEventListener("keydown", (e) => { if (e.key === "Escape") $("#modalRoot").innerHTML = ""; });

  $("#logout").onclick = async () => {
    try { await api("auth/logout.php", { method: "POST" }); } catch (e) { /* log out here anyway */ }
    ["cws_token", "cws_user"].forEach((k) => { localStorage.removeItem(k); sessionStorage.removeItem(k); });
    leave();
  };

  /* ---------------- start: only an administrator gets in ---------------- */
  (async function init() {
    if (!token) return leave();
    try {
      me = (await api("auth/me.php")).data.user;
    } catch (e) { $("#gate").textContent = e.message; return; }
    if (!me || me.role !== "admin") { $("#gate").textContent = "Administrator access only. Taking you back to the website…"; setTimeout(leave, 1500); return; }
    $("#who").textContent = "Signed in as " + me.name + " (" + me.email + ")";
    $("#gate").hidden = true; $("#shell").hidden = false;
    route();
  })();
})();
