/* Golden Hour on the Fox: filters, "Happening now" (Central time) and the bar-owner form. ES5, no smooth scroll (jumps are instant).
   Day / Happening-now filters apply to the happy-hour cards; the Bars & Breweries list answers only to town and type. */
(function () {
  "use strict";
  var TZ = "America/Chicago";
  var DAY_NAMES = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
  var WK = { Sun: 0, Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6 };
  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }

  function centralNow() {
    if (window.__HH_NOW__) return window.__HH_NOW__;           // test hook: {day: 0-6, min: minutes after midnight}
    try {
      var parts = new Intl.DateTimeFormat("en-US", { timeZone: TZ, weekday: "short", hour: "2-digit", minute: "2-digit", hour12: false }).formatToParts(new Date());
      var o = {};
      parts.forEach(function (p) { o[p.type] = p.value; });
      var h = parseInt(o.hour, 10); if (h === 24) h = 0;
      return { day: WK[o.weekday], min: h * 60 + parseInt(o.minute, 10) };
    } catch (e) {
      var d = new Date();
      return { day: d.getDay(), min: d.getHours() * 60 + d.getMinutes() };
    }
  }
  function toMin(t) { var m = /^(\d{1,2}):(\d{2})$/.exec(t || ""); return m ? parseInt(m[1], 10) * 60 + parseInt(m[2], 10) : null; }
  function clock(min) {
    var h = Math.floor(min / 60), m = min % 60, ap = h >= 12 ? "PM" : "AM";
    h = h % 12; if (h === 0) h = 12;
    return h + (m ? ":" + (m < 10 ? "0" : "") + m : "") + " " + ap;
  }
  function dealDays(el) { var v = el.getAttribute("data-days") || ""; return v === "" ? [] : v.split(","); }
  function onDay(el, day) { return dealDays(el).indexOf(String(day)) !== -1; }
  function isNow(el, now) {
    var s = toMin(el.getAttribute("data-start")), e = toMin(el.getAttribute("data-end"));
    if (s === null || e === null) return false;                 // untimed or "until close": never claimed as running now
    return onDay(el, now.day) && now.min >= s && now.min < e;
  }

  var state = { when: "any", town: "all", type: "all" };
  var cards = $$("[data-hh-card]"), bars = $$("[data-hh-bar]");
  var countEl = $("[data-hh-count]"), emptyEl = $("[data-hh-empty]"), emptyMsg = $("[data-hh-empty-msg]");
  var barsCount = $("[data-hh-bars-count]"), barsEmpty = $("[data-hh-bars-empty]");

  function setPressed(group, value) {
    $$('[data-hh-filter="' + group + '"]').forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute("data-value") === value ? "true" : "false"); });
  }
  function match(el) {
    return (state.town === "all" || el.getAttribute("data-town") === state.town) && (state.type === "all" || el.getAttribute("data-type") === state.type);
  }
  function whenLabel() {
    if (state.when === "now") return "right now";
    if (state.when === "any") return "";
    return "on " + DAY_NAMES[parseInt(state.when, 10)] + "s";
  }

  function apply() {
    var now = centralNow(), shown = 0;
    cards.forEach(function (card) {
      var any = false, nowHit = false;
      $$(".hh-deal", card).forEach(function (d) {
        var ok, live = isNow(d, now);
        if (state.when === "any") ok = true;
        else if (state.when === "now") ok = live;
        else ok = onDay(d, parseInt(state.when, 10));
        d.hidden = !ok;
        d.classList.toggle("is-now", state.when === "now" && live);
        if (ok) any = true;
        if (live) nowHit = true;
      });
      var show = match(card) && any;
      card.hidden = !show;
      var badge = $("[data-hh-badge]", card);
      if (badge) badge.hidden = !nowHit;
      if (show) shown++;
    });
    if (countEl) {
      var tail = whenLabel();
      countEl.textContent = shown === 1 ? "Showing 1 venue" + (tail ? " " + tail : "") + "." : "Showing " + shown + " venues" + (tail ? " " + tail : "") + ".";
    }
    if (emptyEl) {
      emptyEl.hidden = shown > 0;
      if (shown === 0 && emptyMsg) {
        emptyMsg.textContent = state.when === "now"
          ? "No listed happy hours are running right now in this selection. Pick a day to plan ahead."
          : "Nothing matches that selection. Try another day, town or type.";
      }
    }
    var b = 0;
    bars.forEach(function (el) { var s = match(el); el.hidden = !s; if (s) b++; });
    if (barsCount) barsCount.textContent = b === 1 ? "Showing 1 place." : "Showing " + b + " places.";
    if (barsEmpty) barsEmpty.hidden = b > 0;
    renderNow(now);
  }

  function renderNow(now) {
    var box = $("[data-hh-nowlist]");
    if (!box) return;
    var items = [];
    $$("[data-hh-card] .hh-deal").forEach(function (d) {
      if (!isNow(d, now)) return;
      var card = d.closest("[data-hh-card]");
      items.push({ id: card.id, name: card.getAttribute("data-name"), end: toMin(d.getAttribute("data-end")) });
    });
    var seen = {}, uniq = [];
    items.forEach(function (it) { if (!seen[it.id]) { seen[it.id] = 1; uniq.push(it); } });
    uniq.sort(function (a, b) { return a.end - b.end; });
    var empty = $("[data-hh-nowempty]");
    box.innerHTML = "";
    uniq.slice(0, 8).forEach(function (it) {
      var li = document.createElement("li"), a = document.createElement("a"), s = document.createElement("span");
      a.href = "#" + it.id; a.textContent = it.name; a.setAttribute("data-hh-jump", "1");
      s.className = "hh-now__until"; s.textContent = " until " + clock(it.end);
      li.appendChild(a); li.appendChild(s); box.appendChild(li);
    });
    if (empty) empty.hidden = uniq.length > 0;
    var more = $("[data-hh-nowmore]");
    if (more) { more.hidden = uniq.length <= 8; more.textContent = uniq.length > 8 ? "and " + (uniq.length - 8) + " more. Use the Happening Now filter to see them all." : ""; }
  }

  function reset() { state = { when: "any", town: "all", type: "all" }; setPressed("when", "any"); setPressed("town", "all"); setPressed("type", "all"); apply(); }

  function initFilters() {
    $$("[data-hh-filter]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var g = btn.getAttribute("data-hh-filter");
        state[g] = btn.getAttribute("data-value");
        setPressed(g, state[g]);
        apply();
      });
    });
    var r = $("[data-hh-reset]");
    if (r) r.addEventListener("click", reset);
    document.addEventListener("click", function (e) {
      var a = e.target.closest ? e.target.closest("[data-hh-jump]") : null;
      if (a) { state.when = "any"; state.town = "all"; state.type = "all"; setPressed("when", "any"); setPressed("town", "all"); setPressed("type", "all"); apply(); }
    });
    apply();
    setInterval(function () { apply(); }, 60000);
  }

  function setError(form, msg) {
    var e = $(".nb-form__error", form);
    if (!e) return;
    e.textContent = msg || ""; e.hidden = !msg;
    if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center" });
  }
  function initForm() {
    var form = $("[data-hh-form]");
    if (!form) return;
    var started = $('input[name="started"]', form);
    if (started) started.value = String(Date.now());
    var box = $("[data-hh-thanks]");
    form.addEventListener("submit", function (e) {
      if (!window.fetch || !window.FormData) return;
      e.preventDefault();
      if (!form.checkValidity()) { setError(form, "Please fill in each required field and tick the boxes at the bottom."); if (form.reportValidity) form.reportValidity(); return; }
      setError(form, "");
      var btn = $(".nb-submit", form);
      if (btn) btn.disabled = true;
      fetch(form.getAttribute("action"), { method: "POST", body: new FormData(form), credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
        .then(function (r) { return r.json().catch(function () { return {}; }); })
        .then(function (d) {
          if (btn) btn.disabled = false;
          if (!d || !d.ok) { setError(form, (d && (d.message || d.error)) || "That could not be saved. Please try again."); return; }
          $("[data-hh-thanks-msg]", box).textContent = d.message || "Thank you!";
          var pk = $('input[name="pk"]', form), pkv = pk ? pk.value : "";
          form.reset();
          if (pk) pk.value = pkv;
          form.hidden = true; box.hidden = false; if (box.focus) box.focus();
          if (started) started.value = String(Date.now());
        })
        .catch(function () { if (btn) btn.disabled = false; setError(form, "We could not reach the site. Please check your connection and try again."); });
    });
    var back = $("a", box);
    if (back) back.addEventListener("click", function (ev) { ev.preventDefault(); form.hidden = false; box.hidden = true; });
  }

  function init() { initFilters(); initForm(); }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init); else init();
})();
