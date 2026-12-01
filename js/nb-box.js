/* "From Your Neighbors" panel inside the This Week's Poll card (neighbors.py sidebar_wrap).
   Two tabs share one card, so the sidebar never grows. Rotates through up to three
   recent posts (an active lost pet first); pauses on hover/focus and stays still
   for reduced-motion users. Refreshes from /data/neighbors.json; hidden when empty. */
(function () {
  "use strict";
  var box = document.querySelector("[data-nb-box]");
  if (!box) return;
  var prefix = box.getAttribute("data-prefix") || "";
  var src = box.getAttribute("data-src") || prefix + "data/neighbors.json";
  var tabs = box.querySelectorAll(".nb-combo__tab");
  var panes = { poll: box.querySelector("#nbx-pane-poll"), nb: box.querySelector("#nbx-pane-nb") };
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var SPECIES = { dog: "Dog", cat: "Cat", bird: "Bird", rabbit: "Rabbit", other: "Other" };
  var MILESTONES = { birthday: "Birthday", anniversary: "Anniversary", graduation: "Graduation", "new-baby": "New Baby", "eagle-scout": "Eagle Scout", other: "Other" };
  var TAB = { shoutout: "shout-outs", pet: "pets", milestone: "milestones" };
  var reduce = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  var idx = 0, timer = null, paused = false, userPicked = false;

  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function select(which, focus) {
    Array.prototype.forEach.call(tabs, function (t) {
      var on = t.id === "nbx-tab-" + which;
      t.setAttribute("aria-selected", on ? "true" : "false");
      t.setAttribute("tabindex", on ? "0" : "-1");
      if (on && focus) t.focus();
    });
    Object.keys(panes).forEach(function (k) {
      if (!panes[k]) return;
      if (k === which) panes[k].removeAttribute("data-nb-off"); else panes[k].setAttribute("data-nb-off", "");
      panes[k].setAttribute("aria-hidden", k === which ? "false" : "true");
      if ("inert" in panes[k]) panes[k].inert = k !== which;
    });
  }
  Array.prototype.forEach.call(tabs, function (t, i) {
    t.addEventListener("click", function () { userPicked = true; select(t.id.replace("nbx-tab-", ""), false); });
    t.addEventListener("keydown", function (e) {
      if (["ArrowRight", "ArrowLeft", "Right", "Left", "Home", "End"].indexOf(e.key) < 0) return;
      e.preventDefault();
      var n = tabs[(e.key === "Home") ? 0 : (e.key === "End") ? tabs.length - 1 : (i + (/Right/.test(e.key) ? 1 : -1) + tabs.length) % tabs.length];
      userPicked = true;
      select(n.id.replace("nbx-tab-", ""), true);
    });
  });

  function slides() { return box.querySelectorAll("[data-nb-slide]"); }
  function go(n) {
    var s = slides();
    if (!s.length) return;
    idx = (n + s.length) % s.length;
    Array.prototype.forEach.call(s, function (el, i) { el.hidden = i !== idx; });
    Array.prototype.forEach.call(box.querySelectorAll(".nb-dot"), function (d, i) { d.setAttribute("aria-current", i === idx ? "true" : "false"); });
  }
  function start() {
    clearInterval(timer);
    if (reduce || slides().length < 2) return;
    timer = setInterval(function () { if (!paused && !document.hidden) go(idx + 1); }, 8000);
  }
  box.addEventListener("mouseenter", function () { paused = true; });
  box.addEventListener("mouseleave", function () { paused = false; });
  box.addEventListener("focusin", function () { paused = true; });
  box.addEventListener("focusout", function () { paused = false; });
  box.addEventListener("click", function (e) {
    var d = e.target.closest && e.target.closest("[data-nb-go]");
    if (d) { go(+d.getAttribute("data-nb-go")); start(); }
  });

  function rotation(items) {
    var live = items.filter(function (it) { return !it.reunited; });
    live.sort(function (a, b) { return String(b.posted_at || b.posted || "").localeCompare(String(a.posted_at || a.posted || "")); });
    var out = [];
    var lost = live.filter(function (it) { return it.board === "pet" && it.kind === "lost"; })[0];
    if (lost) out.push(lost);
    ["pet", "shoutout", "milestone"].forEach(function (b) {
      var it = live.filter(function (x) { return x.board === b && out.indexOf(x) < 0; })[0];
      if (it && out.length < 3) out.push(it);
    });
    return out;
  }
  function slideHtml(it) {
    var label, title, city = CITIES[it.city] || "";
    if (it.board === "pet") { label = (it.kind === "lost" ? "Lost " : "Found ") + (SPECIES[it.species] || "Pet"); title = it.title || label; }
    else if (it.board === "milestone") { label = MILESTONES[it.kind] || "Milestone"; title = it.title || ""; }
    else { label = "Shout-Out"; title = "Thank You, " + (it.title || ""); }
    var msg = String(it.message || "");
    if (msg.length > 150) msg = msg.slice(0, 147).replace(/\s+\S*$/, "") + "…";
    return '<div class="nb-slide" data-nb-slide data-board="' + esc(it.board) + '"><div class="nb-slide__head"><p class="nb-slide__label">' + esc(label) + (city ? " · " + esc(city) : "") +
      '</p><p class="nb-slide__title">' + esc(title) + '</p></div><div class="nb-slide__body"><p class="nb-slide__msg">' + esc(msg) + '</p><a class="nb-slide__link" href="' +
      esc(prefix) + "community/#" + (TAB[it.board] || "shout-outs") + '">See the Community Board <span aria-hidden="true">→</span></a></div></div>';
  }
  function apply(items) {
    var rot = rotation(items || []);
    var wrap = box.querySelector(".nb-combo__slides"), foot = box.querySelector(".nb-combo__foot");
    if (!wrap) return;
    var sig = rot.map(function (it) { return it.id + "|" + it.title + "|" + it.message; }).join("\n");
    if (sig === box.getAttribute("data-nb-sig")) return;
    box.setAttribute("data-nb-sig", sig);
    wrap.innerHTML = rot.map(slideHtml).join("");
    foot.innerHTML = rot.length > 1 ? '<p class="nb-combo__dots">' + rot.map(function (_, i) {
      return '<button type="button" class="nb-dot" aria-label="Show post ' + (i + 1) + " of " + rot.length + '" data-nb-go="' + i + '"></button>';
    }).join("") + "</p>" : "";
    box.classList.toggle("nb-combo--empty", !rot.length);
    if (!rot.length) select("poll", false);
    else if (!userPicked && rot[0].board === "pet" && rot[0].kind === "lost") select("nb", false);
    go(0); start();
  }

  box.classList.add("nb-combo--js");
  var initialOn = box.querySelector('#nbx-tab-nb[aria-selected="true"]') ? "nb" : "poll";
  select(initialOn, false);
  go(0); start();
  if (window.fetch) {
    fetch(src + (src.indexOf("?") < 0 ? "?" : "&") + "t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (d) { if (d && Array.isArray(d.items)) apply(d.items); })
      .catch(function () {});
  }
})();
