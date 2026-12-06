/* Fox Valley Daily Digest: homepage "Neighbor of the Week" box. Keeps the baked box current from
   /data/neighbor-profiles.json and hides it when no pick is in force (a pick shows for 10 days). Text only, escaped via
   textContent. ES5. */
(function () {
  "use strict";
  var box = document.querySelector("[data-gtk-box]");
  if (!box || !window.fetch) return;
  function today() {
    try {
      var p = new Intl.DateTimeFormat("en-US", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date()), o = {};
      p.forEach(function (x) { o[x.type] = x.value; });
      return o.year + "-" + o.month + "-" + o.day;
    } catch (e) { return new Date().toISOString().slice(0, 10); }
  }
  fetch("/data/neighbor-profiles.json?t=" + Date.now(), { cache: "no-store" })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (d) {
      if (!d) return;
      var it = null;
      if (d.featured_id && d.featured_until && String(d.featured_until) > today()) {
        (d.items || []).forEach(function (x) { if (x && x.id === d.featured_id) it = x; });
      }
      if (!it) { box.hidden = true; return; }
      var n = box.querySelector("[data-gtk-box-name]"), l = box.querySelector("[data-gtk-box-line]"), a = box.querySelector(".gtk-box__link");
      if (n) n.textContent = it.name;
      if (l) l.textContent = it.headline;
      if (a) {
        a.setAttribute("href", "/get-to-know/#np-" + it.id);
        var old = a.querySelector(".gtk-box__photo, .gtk-box__initial"), neu;
        if (it.photo && it.photo.src) {
          neu = document.createElement("img"); neu.className = "gtk-box__photo"; neu.alt = ""; neu.width = 56; neu.height = 56;
          neu.src = it.photo.thumb || it.photo.src;
        } else {
          neu = document.createElement("span"); neu.className = "gtk-box__initial"; neu.setAttribute("aria-hidden", "true");
          neu.textContent = (String(it.name || "?").replace(/^\s+/, "").charAt(0) || "?").toUpperCase();
        }
        if (old) a.replaceChild(neu, old); else a.insertBefore(neu, a.firstChild);
      }
      box.hidden = false;
    })
    .catch(function () {});
})();
