/* Fox Valley Daily Digest — Real Estate: Open Houses list and Local Agent directory (feeds + add forms). */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var DAYS = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
  var MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function esc(s) {
    return String(s === null || s === undefined ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function safeLink(u) {
    u = String(u || "").trim();
    return /^https?:\/\//i.test(u) ? u : "";
  }
  function pad(n) { return (n < 10 ? "0" : "") + n; }
  function isoLocal(d) { return d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate()); }
  function nowStamp() {
    var d = new Date();
    return isoLocal(d) + " " + pad(d.getHours()) + ":" + pad(d.getMinutes()) + ":" + pad(d.getSeconds());
  }
  function timeLabel(hhmm) {
    var m = /^(\d{2}):(\d{2})$/.exec(String(hhmm || ""));
    if (!m) return "";
    var h = Number(m[1]);
    var ap = h >= 12 ? "PM" : "AM";
    h = h % 12 || 12;
    return h + (m[2] === "00" ? "" : ":" + m[2]) + " " + ap;
  }
  function dayHeading(iso) {
    var d = new Date(iso + "T12:00:00");
    if (isNaN(d.getTime())) return iso;
    var today = isoLocal(new Date());
    var tm = new Date(); tm.setDate(tm.getDate() + 1);
    var pre = iso === today ? "Today · " : (iso === isoLocal(tm) ? "Tomorrow · " : "");
    return pre + DAYS[d.getDay()] + ", " + MONTHS[d.getMonth()] + " " + d.getDate();
  }

  function getJson(url) {
    return fetch(url, { credentials: "same-origin", cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; });
  }

  /* ---------- report buttons (shared) ---------- */
  function bindReports(root, what) {
    var forms = root.querySelectorAll(".re-x-report");
    Array.prototype.forEach.call(forms, function (form) {
      if (form.getAttribute("data-bound")) return;
      form.setAttribute("data-bound", "1");
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        if (!window.confirm("Report this for review? It will come down until we can take a look.")) return;
        var btn = form.querySelector("button");
        if (btn) btn.disabled = true;
        var fd = new FormData(form);
        fd.append("kind", "report");
        fd.append("what", what);
        fetch("/api/realestate-extras.php", { method: "POST", body: fd, credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
          .then(function (r) { return r.json(); })
          .then(function () {
            var card = form.closest(".re-x-card");
            if (card) { card.innerHTML = '<p class="cn-report__done">Thanks. We’ll take a look.</p>'; window.setTimeout(function () { card.remove(); }, 1400); }
          })
          .catch(function () { if (btn) btn.disabled = false; });
      });
    });
  }

  /* ---------- open houses ---------- */
  function ohCard(it) {
    var link = safeLink(it.link);
    var city = CITIES[it.city] || "";
    var host = [];
    if (it.agent_name) host.push(esc(it.agent_name));
    if (it.brokerage) host.push(esc(it.brokerage));
    return '<article class="cn-card re-x-card re-oh-card" data-city="' + esc(it.city) + '">' +
      '<p class="re-oh-card__time">' + esc(timeLabel(it.start)) + " – " + esc(timeLabel(it.end)) + "</p>" +
      '<h4 class="cn-card__title">' + esc(it.address) + (city ? ' <span class="cm-chip cm-chip--city">' + esc(city) + "</span>" : "") + "</h4>" +
      (it.price_label ? '<p class="re-card__price">' + esc(it.price_label) + "</p>" : "") +
      (it.note ? '<p class="cn-card__desc">' + esc(it.note) + "</p>" : "") +
      (host.length ? '<p class="re-card__by">Hosted by <strong>' + host.join(", ") + "</strong></p>" : "") +
      '<p class="cn-card__actions">' +
      (link ? '<a class="btn btn--gold re-contact" href="' + esc(link) + '" target="_blank" rel="noopener noreferrer nofollow ugc">Listing details</a>' : "") +
      '<form class="cn-report re-x-report"><input type="hidden" name="id" value="' + esc(it.id) + '"><button type="submit" class="cn-report__btn">Report a problem</button></form></p></article>';
  }

  function renderOpenHouses(items) {
    var list = document.getElementById("re-oh-list");
    var empty = document.getElementById("re-oh-empty");
    var sel = document.getElementById("re-oh-city");
    if (!list) return;
    var city = sel ? sel.value : "";
    var now = nowStamp();
    var rows = (items || []).filter(function (it) {
      // past open houses drop off at read time, even if the feed file is stale
      var end = String(it.ends_at || (it.date + " " + it.end + ":00"));
      return end >= now && (!city || it.city === city);
    });
    rows.sort(function (a, b) {
      var ak = a.date + " " + a.start, bk = b.date + " " + b.start;
      return ak < bk ? -1 : (ak > bk ? 1 : 0);
    });
    if (!rows.length) {
      list.innerHTML = "";
      if (empty) {
        empty.hidden = false;
        empty.textContent = (items && items.length && city)
          ? "No open houses are listed for that town right now."
          : "No open houses are listed right now. Agents, add yours below and it shows here until it ends.";
      }
      return;
    }
    if (empty) empty.hidden = true;
    var html = "", last = "";
    rows.forEach(function (it) {
      if (it.date !== last) {
        if (last) html += "</div>";
        html += '<h3 class="re-oh-day">' + esc(dayHeading(it.date)) + '</h3><div class="re-oh-day__cards">';
        last = it.date;
      }
      html += ohCard(it);
    });
    html += "</div>";
    list.innerHTML = html;
    bindReports(list, "openhouse");
  }

  /* ---------- agents ---------- */
  function agCard(a) {
    var site = safeLink(a.website);
    var phone = String(a.phone || "").trim();
    var digits = phone.replace(/\D/g, "");
    var towns = (a.towns || []).map(function (t) { return '<span class="cm-chip cm-chip--city">' + esc(CITIES[t] || t) + "</span>"; }).join(" ");
    return '<article class="cn-card re-x-card re-ag-card" data-towns="' + esc((a.towns || []).join(",")) + '">' +
      '<h4 class="cn-card__title">' + esc(a.name) + "</h4>" +
      '<p class="cn-card__meta">' + esc(a.brokerage) + "</p>" +
      (towns ? '<p class="cn-card__chips">' + towns + "</p>" : "") +
      (a.bio ? '<p class="cn-card__desc">' + esc(a.bio) + "</p>" : "") +
      '<p class="cn-card__actions">' +
      (digits.length >= 10 ? '<a class="re-phone" href="tel:+1' + esc(digits.slice(-10)) + '">' + esc(phone) + "</a>" : "") +
      (site ? ' <a class="btn re-contact" href="' + esc(site) + '" target="_blank" rel="noopener noreferrer nofollow ugc">Website</a>' : "") +
      '<form class="cn-report re-x-report"><input type="hidden" name="id" value="' + esc(a.id) + '"><button type="submit" class="cn-report__btn">Report a problem</button></form></p></article>';
  }

  function renderAgents(items) {
    var list = document.getElementById("re-ag-list");
    var empty = document.getElementById("re-ag-empty");
    var sel = document.getElementById("re-ag-city");
    if (!list) return;
    var city = sel ? sel.value : "";
    var rows = (items || []).filter(function (a) { return !city || (a.towns || []).indexOf(city) !== -1; });
    rows.sort(function (a, b) { return String(a.name).toLowerCase() < String(b.name).toLowerCase() ? -1 : 1; });
    if (!rows.length) {
      list.innerHTML = "";
      if (empty) {
        empty.hidden = false;
        empty.textContent = (items && items.length && city)
          ? "No agents serving that town have joined yet."
          : "No agents have joined yet. Agents, add yourself below. It’s free.";
      }
      return;
    }
    if (empty) empty.hidden = true;
    list.innerHTML = rows.map(agCard).join("");
    bindReports(list, "agent");
  }

  /* ---------- add forms ---------- */
  function bindForm(form, onDone) {
    if (!form) return;
    var details = form.closest("details");
    var thanks = details ? details.querySelector(".re-extra-thanks") : null;
    var err = form.querySelector(".submit-error");
    function showError(msg, field) {
      err.hidden = false;
      err.textContent = msg;
      if (field && field.focus) field.focus();
    }
    form.addEventListener("submit", function (e) {
      e.preventDefault();
      err.hidden = true;
      var req = form.querySelectorAll("input[required], select[required], textarea[required]");
      for (var i = 0; i < req.length; i++) {
        var el = req[i];
        if (el.type === "checkbox") continue;
        if (!String(el.value || "").trim()) {
          var lab = form.querySelector("label[for='" + el.id + "']");
          var nm = lab ? lab.textContent.replace(/\s*\((optional|public|private)[^)]*\)/g, "").replace(/\s+/g, " ").trim() : "This field";
          showError("Please fill in: " + nm + ".", el);
          return;
        }
      }
      var email = form.querySelector("[name='email']");
      if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        showError("Please enter a valid email address. It stays private.", email);
        return;
      }
      var towns = form.querySelectorAll("[name='towns[]']");
      if (towns.length) {
        var any = false;
        Array.prototype.forEach.call(towns, function (t) { if (t.checked) any = true; });
        if (!any) { showError("Please choose at least one town you serve.", towns[0]); return; }
        var ph = form.querySelector("[name='phone']"), st = form.querySelector("[name='site_link']");
        if (!(ph && ph.value.trim()) && !(st && st.value.trim())) { showError("Please add a phone number or a website so people can reach you.", ph); return; }
      }
      var auth = form.querySelector("[name='auth_ok']");
      if (auth && !auth.checked) { showError("Please check the box confirming this is accurate and you are authorized.", auth); return; }
      var agree = form.querySelector(".legal-agree__input[name='legal_agree']");
      if (agree && !agree.checked) {
        var ae = form.querySelector(".legal-agree__error");
        if (ae) ae.hidden = false;
        showError("Please confirm you have read and agree to the Legal Statements.", agree);
        return;
      }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      var fd = new FormData(form);
      fetch(form.getAttribute("action"), { method: "POST", body: fd, credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
        .then(function (r) { return r.json().then(function (d) { return { ok: r.ok && d && d.ok, d: d || {} }; }); })
        .then(function (r) {
          btn.disabled = false;
          btn.textContent = prev;
          if (!r.ok) { showError(r.d.message || "Something went wrong. Please try again."); return; }
          form.hidden = true;
          if (thanks) {
            thanks.hidden = false;
            thanks.querySelector("[data-thanks-message]").textContent = r.d.message || "";
            var box = thanks.querySelector("[data-thanks-manage]");
            if (box && r.d.manage_url) {
              box.hidden = false;
              box.querySelector("[data-thanks-manage-url]").value = r.d.manage_url;
            }
            thanks.focus();
          }
          if (r.d.state === "published") onDone();
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = prev;
          showError("We couldn’t reach the server. Please check your connection and try again.");
        });
    });
    if (thanks) {
      var copy = thanks.querySelector("[data-thanks-copy]");
      if (copy) copy.addEventListener("click", function () {
        var inp = thanks.querySelector("[data-thanks-manage-url]");
        inp.select();
        try {
          if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(inp.value);
          else document.execCommand("copy");
          copy.textContent = "Copied";
        } catch (e2) { /* select-only fallback */ }
      });
      var again = thanks.querySelector("[data-thanks-again]");
      if (again) again.addEventListener("click", function () {
        form.reset();
        thanks.hidden = true;
        var box = thanks.querySelector("[data-thanks-manage]");
        if (box) box.hidden = true;
        var c = thanks.querySelector("[data-thanks-copy]");
        if (c) c.textContent = "Copy link";
        form.hidden = false;
      });
    }
  }

  ready(function () {
    var ohCache = null, agCache = null;
    function loadOh() {
      return getJson("/data/re-openhouses.json").then(function (d) { ohCache = d && Array.isArray(d.items) ? d.items : []; renderOpenHouses(ohCache); });
    }
    function loadAg() {
      return getJson("/data/re-agents.json").then(function (d) { agCache = d && Array.isArray(d.items) ? d.items : []; renderAgents(agCache); });
    }
    loadOh();
    loadAg();
    var ohSel = document.getElementById("re-oh-city");
    if (ohSel) ohSel.addEventListener("change", function () { renderOpenHouses(ohCache || []); });
    var agSel = document.getElementById("re-ag-city");
    if (agSel) agSel.addEventListener("change", function () { renderAgents(agCache || []); });

    var date = document.getElementById("oh-date");
    if (date) {
      var t = new Date();
      date.min = isoLocal(t);
      var mx = new Date(); mx.setDate(mx.getDate() + 45);
      date.max = isoLocal(mx);
    }
    bindForm(document.getElementById("re-oh-form"), loadOh);
    bindForm(document.getElementById("re-agent-form"), loadAg);

    // Deep links such as #oh-add or #agent-add open the form.
    function openFromHash() {
      var h = (location.hash || "").replace("#", "");
      var d = h ? document.getElementById(h) : null;
      if (d && d.tagName === "DETAILS") d.open = true;
    }
    window.addEventListener("hashchange", openFromHash);
    openFromHash();
  });
})();
