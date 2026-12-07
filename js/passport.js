/* Fox Valley Passport (/passport/ and /passport/claim/). ES5 so older iPhones and tablets work.
   Partners, the prize and the map come from GET /api/passport.php; nothing is hard-coded. */
(function () {
  "use strict";
  var API = "/api/passport.php";
  var TOWN_ORDER = { "batavia": 0, "geneva": 1, "st-charles": 2 };
  var TOWN_COLOR = { "batavia": "#0B6E6B", "geneva": "#8B3044", "st-charles": "#1B4F91" };

  function $(sel, root) { return (root || document).querySelector(sel); }
  function each(list, fn) { for (var i = 0; i < list.length; i++) fn(list[i], i); }
  function param(name) {
    var m = new RegExp("[?&]" + name + "=([^&#]*)").exec(window.location.search);
    return m ? decodeURIComponent(m[1].replace(/\+/g, " ")) : "";
  }
  function text(el, s) { if (el) el.textContent = s; }
  function el(tag, cls, txt) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (txt != null) e.textContent = txt;
    return e;
  }

  /* ---------- forms ---------- */
  var shownAt = Date.now();
  function setStarted() { shownAt = Date.now(); }
  function showError(form, msg) {
    var e = $(".pp-form__error", form);
    if (!e) return;
    e.textContent = msg;
    e.hidden = !msg;
  }
  function done(form, data) {
    var card = form.parentNode;
    var box = $("[data-pp-done]", card);
    if (!box) return;
    text($("[data-pp-done-msg]", box), data.message || "Thank you!");
    var kick = $(".pp-done__kick", box);
    if (kick && !kick.getAttribute("data-default")) kick.setAttribute("data-default", kick.textContent);
    if (kick) text(kick, data.state === "already" ? "Already Checked In Today" : kick.getAttribute("data-default"));
    var kind = form.getAttribute("data-pp-form");
    if ((kind === "checkin" || kind === "free") && typeof data.count === "number") {
      text($("[data-pp-count]", box), String(data.count));
      text($("[data-pp-count-label]", box), (data.count === 1 ? "entry" : "entries") + " in the " + (data.monthLabel || "monthly") + " drawing");
      text($("[data-pp-done-draw]", box), data.drawDate ? "The winner is drawn on " + data.drawDate + "." : "");
    }
    if (kind === "claim" && data.claimCode) text($("[data-pp-claim-code]", box), data.claimCode);
    form.hidden = true;
    box.hidden = false;
    try { box.focus(); } catch (e) {}
  }
  function bind(form) {
    form.addEventListener("submit", function (ev) {
      ev.preventDefault();
      showError(form, "");
      var bad = null;
      each(form.querySelectorAll("input[required], select[required], textarea[required]"), function (i) {
        if (!bad && i.type !== "checkbox" && !String(i.value || "").replace(/\s/g, "")) bad = i;
      });
      if (bad) {
        var lab = form.querySelector('label[for="' + bad.id + '"]');
        showError(form, "Please fill in " + (lab ? lab.textContent.replace(/\(.*\)/, "").trim() : "every field") + ".");
        try { bad.focus(); } catch (e) {}
        return;
      }
      var btn = $('button[type="submit"]', form);
      if (btn) { btn.disabled = true; btn.setAttribute("aria-busy", "true"); }
      var xhr = new XMLHttpRequest();
      xhr.open("POST", API, true);
      xhr.setRequestHeader("Accept", "application/json");
      xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
      xhr.onreadystatechange = function () {
        if (xhr.readyState !== 4) return;
        if (btn) { btn.disabled = false; btn.removeAttribute("aria-busy"); }
        var data = null;
        try { data = JSON.parse(xhr.responseText); } catch (e) {}
        if (data && data.ok) { done(form, data); return; }
        showError(form, (data && data.message) || "Something went wrong. Please try again.");
      };
      var fd = new FormData(form);
      fd.append("elapsed", String(Date.now() - shownAt));  /* time on page, measured on this device */
      xhr.send(fd);
    });
  }

  /* ---------- partners, prize, map ---------- */
  function renderPartners(list) {
    var box = $("[data-pp-list]");
    if (!box) return;
    box.innerHTML = "";
    list.sort(function (a, b) {
      return (TOWN_ORDER[a.townSlug] - TOWN_ORDER[b.townSlug]) || a.name.localeCompare(b.name);
    });
    var last = null, ul = null;
    each(list, function (p) {
      if (p.townSlug !== last) {
        last = p.townSlug;
        var h = el("h3", "pp-list__town pp-list__town--" + p.townSlug, p.town);
        box.appendChild(h);
        ul = el("ul", "pp-list__ul");
        box.appendChild(ul);
      }
      var li = el("li", "pp-list__item");
      li.appendChild(el("p", "pp-list__name", p.name));
      if (p.blurb) li.appendChild(el("p", "pp-list__blurb", p.blurb));
      if (p.address) li.appendChild(el("p", "pp-list__addr", p.address));
      if (p.website) {
        var a = el("a", "pp-list__site", "Visit Website");
        a.href = p.website; a.target = "_blank"; a.rel = "noopener noreferrer";
        li.appendChild(a);
      }
      ul.appendChild(li);
    });
    box.hidden = false;
  }
  function renderMap(list) {
    var pts = list.filter(function (p) { return p.lat != null && p.lng != null; });
    var wrap = $("[data-pp-mapwrap]");
    if (!wrap || !pts.length || !window.L) return;
    wrap.hidden = false;
    var map = L.map("pp-map", { scrollWheelZoom: false, tap: false });
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", { maxZoom: 19, attribution: "© OpenStreetMap" }).addTo(map);
    if (window.FVDDMapCtrlZoom) FVDDMapCtrlZoom(map, map.getContainer());
    var bounds = [];
    each(pts, function (p) {
      var icon = L.divIcon({ html: '<span class="pp-pin" style="background:' + (TOWN_COLOR[p.townSlug] || "#0B3D5C") + '"></span>',
                             className: "pp-pin-wrap", iconSize: [30, 38], iconAnchor: [15, 34], popupAnchor: [0, -30] });
      var pop = el("div", "pp-pop");
      pop.appendChild(el("strong", "", p.name));
      pop.appendChild(el("span", "", (p.address || p.town)));
      L.marker([p.lat, p.lng], { icon: icon, title: p.name, alt: p.name, keyboard: true }).bindPopup(pop).addTo(map);
      bounds.push([p.lat, p.lng]);
    });
    if (bounds.length === 1) map.setView(bounds[0], 15); else map.fitBounds(bounds, { padding: [30, 30] });
  }
  function load() {
    if (!$("[data-pp-prize]")) return;
    var xhr = new XMLHttpRequest();
    xhr.open("GET", API, true);
    xhr.setRequestHeader("Accept", "application/json");
    xhr.onreadystatechange = function () {
      if (xhr.readyState !== 4) return;
      var d = null;
      try { d = JSON.parse(xhr.responseText); } catch (e) {}
      if (!d || !d.ok) return;
      text($("[data-pp-month]"), d.monthLabel);
      if (d.prize) {
        text($("[data-pp-prize]"), d.prize.description);
        var by = $("[data-pp-prize-by]");
        text(by, "Donated by " + d.prize.shop + (d.prize.town ? " in " + d.prize.town : ""));
        by.hidden = false;
      }
      var dr = $("[data-pp-draw]");
      if (dr && d.open) { text(dr, "Winner drawn " + d.drawDate + "."); dr.hidden = false; }
      if (d.open) {
        var c = $("[data-pp-closed]"); if (c) c.hidden = true;
        var s = $("[data-pp-soon]"); if (s) s.hidden = true;
        renderPartners(d.partners || []);
        renderMap(d.partners || []);
      }
    };
    xhr.send();
  }

  function init() {
    setStarted();
    each(document.querySelectorAll("form[data-pp-form]"), bind);
    var code = param("code");
    var ci = $("#pp-code");
    if (code && ci) {
      ci.value = code.toUpperCase().slice(0, 16);
      var sec = $("#check-in");
      if (sec && sec.scrollIntoView) sec.scrollIntoView();
      var f = $("#pp-first");
      if (f) { try { f.focus({ preventScroll: true }); } catch (e) { f.focus(); } }
    }
    var tok = $("[data-pp-token]");
    if (tok) tok.value = param("t");
    each(document.querySelectorAll("[data-pp-again]"), function (b) {
      b.addEventListener("click", function () {
        var card = b.closest ? b.closest(".pp-card") : b.parentNode.parentNode;
        var form = $("form", card), box = $("[data-pp-done]", card);
        var c = $("#pp-code", card); if (c) c.value = "";
        box.hidden = true; form.hidden = false; setStarted();
        if (c) c.focus();
      });
    });
    load();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init); else init();
})();
