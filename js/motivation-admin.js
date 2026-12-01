/* Private Message of the Day admin UI. No secrets in this file. */
(function () {
  "use strict";
  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;").replace(/'/g, "&#39;");
  }
  var csrf = ($("#mot-app") && $("#mot-app").getAttribute("data-csrf")) || "";

  function api(payload) {
    var headers = { "Content-Type": "application/json", Accept: "application/json", "X-Requested-With": "XMLHttpRequest" };
    if (csrf && payload.action !== "login" && payload.action !== "session") headers["X-CSRF"] = csrf;
    return fetch("/api/motivation-admin.php", {
      method: "POST",
      credentials: "same-origin",
      headers: headers,
      body: JSON.stringify(payload)
    }).then(function (r) { return r.json().then(function (j) { return { status: r.status, body: j }; }); });
  }

  var login = $("#mot-login");
  if (login) {
    login.addEventListener("submit", function (ev) {
      ev.preventDefault();
      var err = $("#mot-login-err");
      var pw = $("#mot-password");
      api({ action: "login", password: pw ? pw.value : "" }).then(function (res) {
        if (res.body && res.body.ok) {
          if (pw) pw.value = "";
          location.reload();
          return;
        }
        if (err) { err.hidden = false; err.textContent = (res.body && res.body.error) || "That password didn’t work."; }
        if (pw) { pw.value = ""; pw.focus(); }
      }).catch(function () {
        if (err) { err.hidden = false; err.textContent = "Sign-in is unavailable just now."; }
      });
    });
    return;
  }

  var logout = $("#mot-logout");
  if (logout) {
    logout.addEventListener("click", function () {
      api({ action: "logout" }).then(function () { location.reload(); });
    });
  }

  function tagFor(item) {
    if (item.origin === "paul") {
      return item.planned
        ? '<span class="mot-tag mot-tag--plan">Queued</span>'
        : '<span class="mot-tag mot-tag--paul">Paul</span>';
    }
    if (item.origin === "curated-pin") return '<span class="mot-tag">Pinned</span>';
    return '<span class="mot-tag">Curated</span>';
  }

  function renderUpcoming(rows) {
    var el = $("#mot-upcoming");
    if (!el) return;
    el.innerHTML = (rows || []).map(function (r) {
      var by = (r.author || "").trim() ? " — " + esc(r.author) : "";
      return '<div class="mot-day-row" data-day="' + esc(r.day) + '">' +
        '<div>' + esc(r.label || r.day) + "</div>" +
        "<div>" + tagFor(r) + "</div>" +
        "<div>“" + esc(r.text || "") + "”" + by + "</div></div>";
    }).join("") || "<p>No upcoming days loaded.</p>";
  }

  function renderMine(rows) {
    var el = $("#mot-mine");
    if (!el) return;
    if (!rows || !rows.length) { el.innerHTML = "<p>You haven’t added a message yet.</p>"; return; }
    el.innerHTML = rows.map(function (m) {
      if (m.status === "removed") return "";
      var when = m.scheduled_date ? ("Scheduled " + m.scheduled_date) : (m.used_date ? ("Ran " + m.used_date) : "In the queue");
      var author = m.author_mode === "none" ? "(no attribution)" : (m.author || "Paul Rogers, Editor");
      return '<div class="mot-held-item" data-id="' + esc(m.id) + '">' +
        "<p><strong>#" + esc(m.id) + "</strong> · " + esc(when) + " · " + esc(author) + "</p>" +
        "<p>“" + esc(m.body || "") + "”</p>" +
        '<p class="actions">' +
        '<button class="btn" type="button" data-edit="' + esc(m.id) + '">Edit</button>' +
        (m.scheduled_date ? "" : '<button class="btn" type="button" data-sched="' + esc(m.id) + '">Schedule</button>') +
        (m.status === "queued" ? "" : '<button class="btn" type="button" data-queue="' + esc(m.id) + '">Move to Queue</button>') +
        '<button class="btn" type="button" data-remove="' + esc(m.id) + '">Delete</button>' +
        "</p></div>";
    }).join("");
  }

  function renderHeld(rows) {
    var el = $("#mot-held");
    if (!el) return;
    if (!rows || !rows.length) { el.innerHTML = "<p>Nothing is waiting for review.</p>"; return; }
    el.innerHTML = rows.map(function (p) {
      return '<div class="mot-held-item" data-post="' + esc(p.id) + '">' +
        "<p><strong>#" + esc(p.id) + "</strong> · " + esc(p.day) + " · " + esc(p.display_name) + " · " + esc(p.town) +
        (p.report_count ? " · " + esc(p.report_count) + " report(s)" : "") +
        (p.hold_reason ? " · " + esc(p.hold_reason) : "") + "</p>" +
        "<p>“" + esc(p.body || "") + "”</p>" +
        '<p class="actions">' +
        '<button class="btn btn--gold" type="button" data-approve="' + esc(p.id) + '">Approve</button>' +
        '<button class="btn" type="button" data-hide="' + esc(p.id) + '">Hide</button>' +
        "</p></div>";
    }).join("");
  }

  var state = { messages: [], upcoming: [], held: [] };

  function refresh() {
    return api({ action: "state", days: 21 }).then(function (res) {
      var data = res.body || {};
      if (res.status === 401) { location.reload(); return; }
      if (!data.ok) return;
      if (data.csrf) {
        csrf = data.csrf;
        var app = $("#mot-app");
        if (app) app.setAttribute("data-csrf", csrf);
      }
      state = data;
      renderUpcoming(data.upcoming || []);
      renderMine(data.messages || []);
      renderHeld(data.held || []);
    });
  }

  var mode = $("#mot-attr-mode");
  var wrap = $("#mot-attr-wrap");
  if (mode && wrap) {
    mode.addEventListener("change", function () { wrap.hidden = mode.value !== "custom"; });
  }
  var when = $("#mot-when");
  var dateWrap = $("#mot-date-wrap");
  if (when && dateWrap) {
    when.addEventListener("change", function () { dateWrap.hidden = when.value !== "date"; });
  }

  var compose = $("#mot-compose");
  if (compose) {
    compose.addEventListener("submit", function (ev) {
      ev.preventDefault();
      var err = $("#mot-compose-err");
      var ok = $("#mot-compose-ok");
      function show(e, o) {
        if (err) { err.hidden = !e; err.textContent = e || ""; }
        if (ok) { ok.hidden = !o; ok.textContent = o || ""; }
      }
      var text = ($("#mot-msg") || {}).value || "";
      if (text.trim().length < 8) return show("Please write at least a short message.", "");
      var payload = { action: "add_message", body: text.trim(), author_mode: (mode && mode.value) || "default" };
      if (payload.author_mode === "custom") payload.author = (($("#mot-attr") || {}).value || "").trim();
      var editId = ($("#mot-edit-id") || {}).value;
      if (editId) {
        payload.action = "edit_message";
        payload.id = parseInt(editId, 10);
      } else if (when && when.value === "date") {
        payload.scheduled_date = ($("#mot-date") || {}).value;
        payload.status = "scheduled";
        if (!payload.scheduled_date) return show("Please choose a date.", "");
      } else {
        payload.status = "queued";
      }
      api(payload).then(function (res) {
        if (!res.body || !res.body.ok) return show((res.body && res.body.error) || "Could not save.", "");
        show("", "Saved.");
        compose.reset();
        if ($("#mot-edit-id")) $("#mot-edit-id").value = "";
        if ($("#mot-compose-btn")) $("#mot-compose-btn").textContent = "Save Message";
        if ($("#mot-compose-cancel")) $("#mot-compose-cancel").hidden = true;
        if (wrap) wrap.hidden = true;
        if (dateWrap) dateWrap.hidden = true;
        refresh();
      });
    });
  }
  var cancel = $("#mot-compose-cancel");
  if (cancel) {
    cancel.addEventListener("click", function () {
      compose.reset();
      if ($("#mot-edit-id")) $("#mot-edit-id").value = "";
      if ($("#mot-compose-btn")) $("#mot-compose-btn").textContent = "Save Message";
      cancel.hidden = true;
      if (wrap) wrap.hidden = true;
      if (dateWrap) dateWrap.hidden = true;
    });
  }

  document.addEventListener("click", function (ev) {
    var btn = ev.target.closest("button");
    if (!btn) return;
    if (btn.getAttribute("data-edit")) {
      var id = parseInt(btn.getAttribute("data-edit"), 10);
      var msg = (state.messages || []).filter(function (m) { return m.id === id; })[0];
      if (!msg) return;
      $("#mot-edit-id").value = String(id);
      $("#mot-msg").value = msg.body || "";
      if (mode) {
        mode.value = msg.author_mode || "default";
        if (wrap) wrap.hidden = mode.value !== "custom";
      }
      if ($("#mot-attr")) $("#mot-attr").value = msg.author_mode === "custom" ? (msg.author || "") : "";
      if ($("#mot-compose-btn")) $("#mot-compose-btn").textContent = "Save Changes";
      if (cancel) cancel.hidden = false;
      $("#mot-msg").focus();
      return;
    }
    if (btn.getAttribute("data-sched")) {
      var day = window.prompt("Pin this message to which date? (YYYY-MM-DD)");
      if (!day) return;
      api({ action: "schedule_message", id: parseInt(btn.getAttribute("data-sched"), 10), scheduled_date: day })
        .then(function () { refresh(); });
      return;
    }
    if (btn.getAttribute("data-queue")) {
      api({ action: "queue_message", id: parseInt(btn.getAttribute("data-queue"), 10) }).then(function () { refresh(); });
      return;
    }
    if (btn.getAttribute("data-remove")) {
      if (!window.confirm("Delete this message?")) return;
      api({ action: "remove_message", id: parseInt(btn.getAttribute("data-remove"), 10) }).then(function () { refresh(); });
      return;
    }
    if (btn.getAttribute("data-approve")) {
      api({ action: "set_status", id: parseInt(btn.getAttribute("data-approve"), 10), status: "published" }).then(function () { refresh(); });
      return;
    }
    if (btn.getAttribute("data-hide")) {
      api({ action: "set_status", id: parseInt(btn.getAttribute("data-hide"), 10), status: "hidden" }).then(function () { refresh(); });
    }
  });

  var previewForm = $("#mot-preview-form");
  if (previewForm) {
    previewForm.addEventListener("submit", function (ev) {
      ev.preventDefault();
      var day = ($("#mot-preview-date") || {}).value;
      if (!day) return;
      api({ action: "day", day: day, assign: 0 }).then(function (res) {
        var out = $("#mot-preview-out");
        var q = res.body && res.body.quote;
        if (!out) return;
        if (!q) { out.innerHTML = "<p>Could not load that day.</p>"; return; }
        var by = (q.author || "").trim() ? " — " + esc(q.author) : "";
        var origin = q.origin === "paul" ? "Paul’s message" : (q.origin === "curated-pin" ? "Pinned curated quote" : "Curated rotation");
        out.innerHTML = "<p><strong>" + esc(origin) + "</strong></p><p>“" + esc(q.text || "") + "”" + by + "</p>" +
          "<p>" + esc((res.body.posts || []).length) + " published note(s) that day.</p>";
      });
    });
  }

  refresh();
})();
