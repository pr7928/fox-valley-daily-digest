/* Neighborhood Correspondents (/correspondents/): feed + roster from /data/correspondents.json,
   town/beat filters, word counter, and the two forms (volunteer, dispatch). GB-60. */
(function () {
  "use strict";
  var TOWNS = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var BEATS = { neighborhood: "Neighborhood/Subdivision", school: "School" };
  var BEAT_SHORT = { neighborhood: "Neighborhood", school: "School" };
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var state = { town: "all", beat: "all" };
  var minWords = 25; // until the code is checked; the server enforces 50 for adults, 25 for kids
  var data = { dispatches: [], correspondents: [] };

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function roleChip(kid) {
    return kid ? '<span class="cr-chip cr-chip--role cr-chip--kid">Kid Correspondent</span>'
      : '<span class="cr-chip cr-chip--role cr-chip--adult">Adult Correspondent</span>';
  }
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function pretty(iso, year) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso || ""));
    if (!m) return "";
    return MONTHS[+m[2] - 1] + " " + (+m[3]) + (year === false ? "" : ", " + m[1]);
  }
  function safePhoto(u) { u = String(u || ""); return /^\/images\/correspondents\/\d+(?:-thumb)?\.(?:webp|jpg)$/.test(u) ? u : ""; }
  function paras(t) {
    return String(t || "").split(/\n+/).map(function (p) { return p.trim(); }).filter(Boolean)
      .map(function (p) { return "<p>" + esc(p) + "</p>"; }).join("");
  }
  function initials(n) {
    var w = String(n || "").match(/[A-Za-z]+/g) || [];
    return (w.slice(0, 2).map(function (x) { return x[0]; }).join("") || "FV").toUpperCase();
  }

  function beatLine(beat, town, grade) {
    beat = String(beat || "").trim();
    if (grade) return beat ? grade + ", " + beat : grade;
    if (town && beat.toLowerCase().indexOf(town.toLowerCase()) < 0) return beat ? beat + ", " + town : town;
    return beat;
  }
  // Keep in step with dispatch_html() / person_html() in correspondents.py.
  function dispatchCard(it) {
    var ph = it.photo && typeof it.photo === "object" ? it.photo : null, fig = "";
    if (ph && safePhoto(ph.thumb)) {
      var full = safePhoto(ph.src) || safePhoto(ph.thumb), cap = ph.caption || "";
      fig = '<figure class="cr-card__photo"><a href="' + esc(full) + '" target="_blank" rel="noopener noreferrer">' +
        '<img src="' + esc(safePhoto(ph.thumb)) + '" alt="' + esc(cap || ("Photo from " + (it.beat || "the neighborhood"))) + '" loading="lazy" width="' +
        esc(ph.w || 640) + '" height="' + esc(ph.h || 480) + '"></a>' + (cap ? "<figcaption>" + esc(cap) + "</figcaption>" : "") + "</figure>";
    }
    var kid = !!it.kid;
    return '<article class="cr-card ' + (kid ? "cr-card--kid" : "cr-card--adult") + '" id="dispatch-' + esc(it.id) + '" data-town="' + esc(it.town) + '" data-beat="' + esc(it.beat_type) + '" data-kid="' + (kid ? "1" : "0") + '">' +
      '<p class="cr-chips">' + roleChip(kid) + '<span class="cr-chip cr-chip--' + esc(it.town) + '">' + esc(TOWNS[it.town] || "") + "</span>" +
      '<span class="cr-chip">' + esc(BEAT_SHORT[it.beat_type] || "") + "</span>" +
      '<time class="cr-card__date" datetime="' + esc(it.date) + '">' + esc(pretty(it.date)) + "</time></p>" +
      (it.headline ? '<h3 class="cr-card__title">' + esc(it.headline) + "</h3>" : "") + fig +
      '<div class="cr-card__text">' + paras(it.text) + "</div>" +
      '<p class="cr-byline">By <strong>' + esc(it.name) + "</strong>, " + esc(beatLine(it.beat, TOWNS[it.town] || "", kid ? it.grade : "")) + "</p></article>";
  }
  function personCard(p) {
    var since = pretty(p.since), kid = !!p.kid;
    var beat = kid ? p.grade + " · " + p.beat + " · " + (TOWNS[p.town] || "") : p.beat + " · " + (TOWNS[p.town] || "");
    return '<article class="cr-person ' + (kid ? "cr-person--kid" : "cr-person--adult") + '" data-town="' + esc(p.town) + '" data-beat="' + esc(p.beat_type) + '" data-kid="' + (kid ? "1" : "0") + '">' +
      '<span class="cr-person__badge cr-person__badge--' + esc(p.town) + '" aria-hidden="true">' + esc(initials(p.name)) + "</span>" +
      '<div class="cr-person__body">' + roleChip(kid) +
      '<h3 class="cr-person__name">' + esc(p.name) + "</h3>" +
      '<p class="cr-person__beat">' + esc(beat) + "</p>" +
      (p.bio ? '<p class="cr-person__bio">' + esc(p.bio) + "</p>" : "") +
      '<p class="cr-person__meta">' + esc(BEATS[p.beat_type] || "") + (since ? " · Since " + esc(since) : "") + "</p></div></article>";
  }

  function applyFilters() {
    var feed = $("[data-cr-feed]");
    if (!feed) return;
    var cards = $$(".cr-card", feed), shown = 0;
    cards.forEach(function (c) {
      var ok = (state.town === "all" || c.getAttribute("data-town") === state.town) &&
        (state.beat === "all" || (state.beat === "kids" ? c.getAttribute("data-kid") === "1" : state.beat === "adults" ? c.getAttribute("data-kid") === "0" : c.getAttribute("data-beat") === state.beat));
      c.hidden = !ok;
      if (ok) shown++;
    });
    $('[data-cr-empty="feed"]').hidden = cards.length > 0;
    $('[data-cr-empty="filtered"]').hidden = !(cards.length > 0 && shown === 0);
  }
  function render() {
    var feed = $("[data-cr-feed]"), roster = $("[data-cr-roster]");
    var ds = (data.dispatches || []).slice().sort(function (a, b) {
      return String(b.published_at || b.date || "").localeCompare(String(a.published_at || a.date || ""));
    });
    if (feed) feed.innerHTML = ds.map(dispatchCard).join("");
    if (roster) roster.innerHTML = (data.correspondents || []).map(personCard).join("");
    var re = $('[data-cr-empty="roster"]');
    if (re) re.hidden = (data.correspondents || []).length > 0;
    applyFilters();
  }
  function load() {
    if (!window.fetch) return;
    fetch("/data/correspondents.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !Array.isArray(d.dispatches)) return;
        data = { dispatches: d.dispatches || [], correspondents: d.correspondents || [] };
        render();
      }).catch(function () {});
  }
  function initFilters() {
    $$("[data-cr-town]").forEach(function (b) {
      b.addEventListener("click", function () {
        state.town = b.getAttribute("data-cr-town");
        $$("[data-cr-town]").forEach(function (x) { x.setAttribute("aria-pressed", x === b ? "true" : "false"); });
        applyFilters();
      });
    });
    $$("[data-cr-beatf]").forEach(function (b) {
      b.addEventListener("click", function () {
        state.beat = b.getAttribute("data-cr-beatf");
        $$("[data-cr-beatf]").forEach(function (x) { x.setAttribute("aria-pressed", x === b ? "true" : "false"); });
        applyFilters();
      });
    });
    var reset = $("[data-cr-reset]");
    if (reset) reset.addEventListener("click", function () {
      var t = $('[data-cr-town="all"]'), b = $('[data-cr-beatf="all"]');
      if (t) t.click();
      if (b) b.click();
    });
  }

  function words(s) {
    s = String(s || "").replace(/^\s*(test:|\[test\])\s*/i, "").trim();
    return s ? s.split(/\s+/).length : 0;
  }
  function initForms() {
    var ta = $("[data-cr-words]"), count = $("[data-cr-count]");
    if (ta && count) {
      var sync = function () {
        var n = words(ta.value);
        count.textContent = n + (n === 1 ? " word" : " words");
        count.classList.toggle("is-off", n > 0 && (n < minWords || n > 200));
      };
      ta.addEventListener("input", sync); sync();
    }
    var name = $("[data-cr-beat-name]");
    $$("[data-cr-beat-type]").forEach(function (r) {
      r.addEventListener("change", function () {
        if (!name || !r.checked) return;
        name.placeholder = r.value === "school" ? "e.g., Batavia High School" : "e.g., Mill Creek";
      });
    });
    var code = $("[data-cr-code]"), lastChecked = "";
    function setKid(kid, known) {
      var pr = $("[data-cr-kid-prompts]"), ph = $("[data-cr-kid-photo]"), rg = $("[data-cr-range]");
      if (pr) pr.hidden = !kid;
      if (ph) ph.hidden = !kid;
      minWords = known ? (kid ? 25 : 50) : 25;
      if (rg) rg.textContent = !known ? "Adult Correspondents: 50 to 200 words. Kid Correspondents: 25 to 200 words." :
        (kid ? "25 to 200 words. Write it your way; your grown-up reads it first." : "Adult Correspondent: about 50 to 200 words.");
      if (ta) ta.dispatchEvent(new Event("input"));
    }
    function checkCode() {
      var c = code.value.toUpperCase().replace(/[^A-Z0-9]/g, "");
      if (c.indexOf("FVDD") === 0) c = c.slice(4);
      if (c.length !== 8) { setKid(false, false); return; }
      code.value = "FVDD-" + c.slice(0, 4) + "-" + c.slice(4);
      if (c === lastChecked || !window.fetch) return;
      lastChecked = c;
      var fd = new FormData(); fd.set("action", "check_code"); fd.set("code", c);
      fetch("/api/correspondents.php", { method: "POST", body: fd, credentials: "same-origin", headers: { Accept: "application/json" } })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (d && d.ok) setKid(!!d.kid, !!d.valid); })
        .catch(function () {});
    }
    if (code) {
      code.addEventListener("blur", checkCode);
      code.addEventListener("input", function () {
        var c = code.value.toUpperCase().replace(/[^A-Z0-9]/g, "");
        if ((c.indexOf("FVDD") === 0 ? c.length - 4 : c.length) === 8) checkCode();
      });
    }
    $$("[data-cr-prompt]").forEach(function (b) {
      b.addEventListener("click", function () {
        var h = $("#crd-headline");
        if (h && !h.value.trim()) h.value = b.textContent;
        if (ta) ta.focus();
      });
    });
    var kidBeatName = $("[data-cr-kid-beat-name]"), kidBeatLabel = $("[data-cr-kid-beat-label]");
    $$("[data-cr-kid-beat]").forEach(function (r) {
      r.addEventListener("change", function () {
        if (!r.checked || !kidBeatName) return;
        var school = r.value === "school";
        if (kidBeatLabel) kidBeatLabel.textContent = school ? "School" : "Neighborhood";
        if (school) kidBeatName.setAttribute("list", "cr-schools"); else kidBeatName.removeAttribute("list");
        kidBeatName.placeholder = school ? "Start typing a Batavia, Geneva, or St. Charles school" : "e.g., Mill Creek";
      });
    });

    $$("[data-cr-form]").forEach(function (form) {
      var started = $('input[name="started"]', form);
      if (started) started.value = String(Date.now());
      form.addEventListener("submit", function (e) {
        if (!window.fetch || !window.FormData) return;
        e.preventDefault();
        var err = $(".cr-form__error", form);
        err.hidden = true;
        if (form.checkValidity && !form.checkValidity()) { form.reportValidity && form.reportValidity(); return; }
        if (ta && form.contains(ta)) {
          var n = words(ta.value);
          if (n < minWords || n > 200) { err.textContent = "Please write a dispatch of " + minWords + " to 200 words. Yours has " + n + "."; err.hidden = false; return; }
        }
        var btn = $(".cr-submit", form), label = btn ? btn.textContent : "";
        if (btn) { btn.disabled = true; btn.textContent = "Sending…"; }
        fetch(form.getAttribute("action") || "/api/correspondents.php", {
          method: "POST", body: new FormData(form), credentials: "same-origin",
          headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
        }).then(function (r) {
          return r.json().catch(function () { return { ok: false, message: "Something went wrong. Please try again." }; });
        }).then(function (d) {
          if (btn) { btn.disabled = false; btn.textContent = label; }
          if (!d || !d.ok) { err.textContent = (d && d.message) || "Please check the form and try again."; err.hidden = false; return; }
          var t = $(".cr-thanks");
          $("[data-cr-thanks-msg]", t).textContent = d.message || "Thank you!";
          form.reset();
          if (started) started.value = String(Date.now());
          if (code && form.contains(code)) { lastChecked = ""; setKid(false, false); }
          if (ta) ta.dispatchEvent(new Event("input"));
          form.parentNode.appendChild(t);
          t.hidden = false; t.focus();
        }).catch(function () {
          if (btn) { btn.disabled = false; btn.textContent = label; }
          err.textContent = "Your form could not be sent just now. Please try again shortly."; err.hidden = false;
        });
      });
    });
    var again = $("[data-cr-again]");
    if (again) again.addEventListener("click", function () { $(".cr-thanks").hidden = true; });
  }

  function init() {
    try {
      var el = document.getElementById("cr-data");
      if (el) { var d = JSON.parse(el.textContent || "{}"); data = { dispatches: d.dispatches || [], correspondents: d.correspondents || [] }; }
    } catch (e) {}
    initFilters();
    initForms();
    applyFilters();
    load();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
