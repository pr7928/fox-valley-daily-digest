/* Fox Valley Daily Digest: Help a Neighbor panel on /community/ (#help-a-neighbor).
   Free neighbor-to-neighbor help. The daily build bakes the cards into the page; this refreshes them from
   /data/help-neighbor.json, runs the two forms and the private "Offer to Help" / "Ask for Help" relay.
   Emails, phones and addresses are never in the feed. Text only, all escaped. The report form is handled by neighbors.js. */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var CATS = { "home-fix": "Small Home Fix", yard: "Yard Cleanup", other: "Other" };
  var STATUS = { open: "Open", matched: "Matched", completed: "Completed" };
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var KEY = "fvdd-hn-own";
  var items = [], helped = 0;

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function pretty(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || "");
    return m ? MONTHS[+m[2] - 1] + " " + (+m[3]) : "";
  }
  function own() { try { return JSON.parse(localStorage.getItem(KEY) || "{}") || {}; } catch (e) { return {}; } }
  function remember(id, tok) {
    try { var o = own(); o[id] = tok; localStorage.setItem(KEY, JSON.stringify(o)); } catch (e) {}
  }

  /* ---------- cards (keep in step with card_html() in help_neighbor.py) ---------- */
  function card(it) {
    var id = esc(it.id), kind = it.kind === "offer" ? "offer" : "request";
    var status = STATUS[it.status] ? it.status : "open";
    var city = CITIES[it.city] || "", title, chips;
    if (kind === "request") {
      var label = CATS[it.category] || "Other";
      title = label + " Help Needed";
      chips = '<span class="nb-chip">' + esc(label) + "</span>";
    } else {
      title = it.skills || "Neighbor Ready to Help";
      chips = '<span class="nb-chip">Offer to Help</span>';
    }
    if (city) chips += '<span class="nb-chip nb-chip--city">' + esc(city) + "</span>";
    if (kind === "request") chips += '<span class="nb-chip hn-chip--' + status + '">' + STATUS[status] + "</span>";
    var meta = [];
    if (kind === "offer" && it.availability) meta.push("Available: " + esc(it.availability));
    var posted = pretty(it.posted);
    if (posted) meta.push("Posted " + esc(posted));
    var actions = "";
    if (kind === "request" && status === "open") actions += '<button class="nb-btn" type="button" data-hn-relay="' + id + '" aria-expanded="false">Offer to Help</button>';
    else if (kind === "offer") actions += '<button class="nb-btn" type="button" data-hn-relay="' + id + '" aria-expanded="false">Ask for Help</button>';
    else if (kind === "request" && status === "completed") actions += '<span class="hn-donetag">A neighbor helped. Thank you!</span>';
    actions += '<a class="nb-btn hn-manage" href="#" data-hn-manage="' + id + '" hidden></a>' +
      '<form class="nb-report" method="post" action="/api/help-neighbor.php"><input type="hidden" name="report_id" value="' + id +
      '"><button class="nb-report__btn" type="submit">Report</button></form>';
    return '<article class="nb-card hn-card hn-card--' + kind + '" id="hn-' + id + '" data-id="' + id + '" data-kind="' + kind + '" data-status="' + status + '">' +
      '<div class="nb-card__body"><p class="nb-card__chips">' + chips + '</p><h3 class="nb-card__title">' + esc(title) + "</h3>" +
      (meta.length ? '<p class="nb-card__meta">' + meta.join(" · ") + "</p>" : "") +
      (it.message ? '<p class="nb-card__msg">' + esc(it.message) + "</p>" : "") +
      '<p class="nb-card__from">From ' + esc(it.first || "a neighbor") + "</p>" +
      '<div class="nb-card__actions">' + actions + "</div></div></article>";
  }

  function showManageLinks() {
    var o = own();
    $$("[data-hn-manage]").forEach(function (a) {
      var id = a.getAttribute("data-hn-manage"), tok = o[id];
      var c = a.closest(".hn-card");
      if (!tok || !c) { a.hidden = true; return; }
      var req = c.getAttribute("data-kind") === "request" && c.getAttribute("data-status") === "matched";
      a.textContent = req ? "Confirm You Were Helped" : "Manage My Post";
      a.href = "/api/help-neighbor.php?action=manage&id=" + encodeURIComponent(id) + "&t=" + encodeURIComponent(tok);
      a.hidden = false;
    });
  }

  function render() {
    ["request", "offer"].forEach(function (k) {
      var list = $('[data-hn-list="' + k + '"]'), empty = $('[data-hn-empty="' + k + '"]'), count = $('[data-hn-count="' + k + '"]');
      if (!list) return;
      var order = { open: 0, matched: 1, completed: 2 };
      var rows = items.filter(function (it) { return it.kind === k; });
      rows.sort(function (a, b) { return String(b.posted_at || b.posted || "").localeCompare(String(a.posted_at || a.posted || "")); });
      rows.sort(function (a, b) { return (order[a.status] || 0) - (order[b.status] || 0); });
      list.innerHTML = rows.map(card).join("");
      if (empty) empty.hidden = rows.length > 0;
      var active = rows.filter(function (r) { return r.status !== "completed"; }).length;
      if (count) count.textContent = active ? String(active) : "";
    });
    var n = $("[data-hn-helped]");
    if (n) n.textContent = String(helped);
    showManageLinks();
  }

  function load() {
    if (!window.fetch) return;
    fetch("/data/help-neighbor.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (d) {
        if (d && Array.isArray(d.items)) { items = d.items; helped = +d.helped || 0; render(); }
      })
      .catch(function () {});
  }

  /* ---------- forms ---------- */
  function post(form) {
    return fetch(form.getAttribute("action") || "/api/help-neighbor.php", {
      method: "POST", body: new FormData(form), credentials: "same-origin",
      headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: "Something went wrong. Please try again." }; });
    });
  }
  function showError(form, msg) {
    var e = $(".nb-form__error", form);
    if (e) { e.textContent = msg; e.hidden = false; }
  }
  function thanks(d, kind) {
    var t = $(".hn-thanks");
    if (!t) return;
    $("[data-hn-thanks-label]", t).textContent = d.state === "published" ? "Posted" : (d.state === "relayed" ? "Message Sent" : "Received");
    $("[data-hn-thanks-msg]", t).textContent = d.message || "";
    var row = $("[data-hn-thanks-link]", t), a = $("[data-hn-private]", t), txt = $("[data-hn-thanks-linktext]", t);
    var url = d.manage_url || d.confirm_url || "";
    if (url) {
      a.href = url; a.textContent = url; row.hidden = false;
      txt.textContent = d.manage_url ? "Save this private link. It lets you confirm you were helped, or remove your post:" : "Save this private link. After you have been helped, open it to confirm:";
    } else { row.hidden = true; }
    t.hidden = false;
    t.scrollIntoView({ block: "center" });
    t.focus();
  }
  function initForms() {
    $$("[data-hn-form]").forEach(function (form) {
      var started = $('input[name="started"]', form);
      if (started) started.value = String(Date.now());
      form.addEventListener("submit", function (e) {
        if (!window.fetch || !window.FormData) return;
        e.preventDefault();
        if (form.checkValidity && !form.checkValidity()) { form.reportValidity && form.reportValidity(); return; }
        var btn = $(".nb-submit", form), label = btn ? btn.textContent : "";
        var err = $(".nb-form__error", form); if (err) err.hidden = true;
        if (btn) { btn.disabled = true; btn.textContent = "Sending…"; }
        post(form).then(function (d) {
          if (btn) { btn.disabled = false; btn.textContent = label; }
          if (!d || !d.ok) { showError(form, (d && d.message) || "Please check your post and try again."); return; }
          if (d.id && d.manage_token) remember(d.id, d.manage_token);
          form.reset();
          if (started) started.value = String(Date.now());
          var wrap = form.closest("details"); if (wrap) wrap.open = false;
          thanks(d, form.querySelector('[name="kind"]').value);
          if (d.state === "published") load();
        }).catch(function () {
          if (btn) { btn.disabled = false; btn.textContent = label; }
          showError(form, "Your post could not be sent just now. Please try again shortly.");
        });
      });
    });
    var close = $("[data-hn-close]");
    if (close) close.addEventListener("click", function () { $(".hn-thanks").hidden = true; });
  }

  /* ---------- relay (Offer to Help / Ask for Help) ---------- */
  var seq = 0;
  function openRelay(btn) {
    var id = btn.getAttribute("data-hn-relay"), card = btn.closest(".hn-card");
    var open = $(".hn-relay", card);
    if (open) { open.remove(); btn.setAttribute("aria-expanded", "false"); return; }
    var tpl = $("#hn-relay-tpl");
    if (!tpl) return;
    var uid = id + "-" + (++seq);
    var html = tpl.innerHTML.replace(/__ID__/g, uid);
    var wrap = document.createElement("div");
    wrap.innerHTML = html;
    var form = wrap.firstElementChild;
    $("[name=relay_id]", form).value = id;
    var isOffer = card.getAttribute("data-kind") === "offer";
    $("[data-hn-note]", form).textContent = isOffer
      ? "Your message goes to the volunteer privately by email. Your details aren’t shown on the site. Help a Neighbor is always free."
      : "Your message goes to the neighbor privately by email, with how to reach you. Your details aren’t shown on the site. Help a Neighbor is always free.";
    $(".nb-card__body", card).appendChild(form);
    btn.setAttribute("aria-expanded", "true");
    var first = $("input[name=name]", form); if (first) first.focus();
    form.addEventListener("submit", function (ev) {
      ev.preventDefault();
      if (form.checkValidity && !form.checkValidity()) { form.reportValidity && form.reportValidity(); return; }
      var sb = $("button[type=submit]", form); if (sb) sb.disabled = true;
      post(form).then(function (d) {
        if (sb) sb.disabled = false;
        if (!d || !d.ok) { showError(form, (d && d.message) || "Please check your message."); return; }
        var html = '<p class="nb-relay__done" role="status">' + esc(d.message || "Thanks! Your message was sent.") + "</p>";
        if (d.confirm_url) {
          html += '<p class="nb-relay__done">Save this private link. After you have been helped, open it to confirm:<br><a href="' + esc(d.confirm_url) + '">' + esc(d.confirm_url) + "</a></p>";
        }
        form.innerHTML = html;
        if (d.state === "relayed") load();
      }).catch(function () { if (sb) sb.disabled = false; showError(form, "Your message could not be sent just now. Please try again shortly."); });
    });
  }
  function initActions() {
    document.addEventListener("click", function (e) {
      var b = e.target.closest && e.target.closest("[data-hn-relay]");
      if (b) { e.preventDefault(); openRelay(b); }
    });
  }

  function init() {
    if (!$("#help-a-neighbor")) return;
    initForms();
    initActions();
    showManageLinks();
    load();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
