/* Date order for story lists (t643u): items that have not ended yet, by
   START date, soonest first (ongoing ranges sort by their first day), then
   past items (most recent first), then undated. Uses America/Chicago.
   Lists marked data-drop-ended hide items whose range already ended.
   Same-date ties keep original order. Mirrors date_order.py.
   Sorts within each list only — does not move .city-block sections or
   homepage .ts-card grids (My Fox Valley may put the reader's town first). */
(function () {
  "use strict";
  var sorting = false;
  var timer = null;

  function todayISO() {
    try {
      return new Intl.DateTimeFormat("en-CA", {
        timeZone: "America/Chicago",
        year: "numeric",
        month: "2-digit",
        day: "2-digit"
      }).format(new Date());
    } catch (e) {
      var d = new Date();
      var m = d.getMonth() + 1;
      var day = d.getDate();
      return d.getFullYear() + "-" + (m < 10 ? "0" : "") + m + "-" + (day < 10 ? "0" : "") + day;
    }
  }

  function ymd(value) {
    var s = String(value || "").trim();
    var m = /^(\d{4}-\d{2}-\d{2})/.exec(s);
    if (m) {
      return m[1];
    }
    m = /^(\d{4})[/-](\d{1,2})[/-](\d{1,2})/.exec(s);
    if (m) {
      return m[1] + "-" + (m[2].length < 2 ? "0" : "") + m[2] + "-" + (m[3].length < 2 ? "0" : "") + m[3];
    }
    return "";
  }

  function spanOf(el) {
    var start = ymd(el.getAttribute("data-date"));
    var end = ymd(el.getAttribute("data-date-end")) || start;
    if (!start) {
      var t = el.querySelector && el.querySelector("time[datetime]");
      if (t) {
        start = ymd(t.getAttribute("datetime"));
        end = start;
      }
    }
    if (end && start && end < start) {
      end = start;
    }
    return { start: start, end: end || start };
  }

  function rank(el, today) {
    var s = spanOf(el);
    if (!s.start) {
      return { bucket: 2, key: "0" };
    }
    if (s.end >= today) {
      return { bucket: 0, key: s.start };
    }
    return { bucket: 1, key: s.end };
  }

  function cmp(a, b, today) {
    var ra = rank(a, today);
    var rb = rank(b, today);
    if (ra.bucket !== rb.bucket) {
      return ra.bucket - rb.bucket;
    }
    if (ra.key === rb.key) {
      return 0;
    }
    // Not ended (0): soonest start first. Past (1): most recent first.
    if (ra.bucket === 1) {
      return ra.key < rb.key ? 1 : -1;
    }
    return ra.key < rb.key ? -1 : 1;
  }

  function dropEnded(list, today) {
    var child = list.firstElementChild;
    while (child) {
      var s = spanOf(child);
      if (s.start && s.end < today) {
        child.hidden = true;
        child.style.display = "none";
      }
      child = child.nextElementSibling;
    }
  }

  function sortList(list, today) {
    var items = [];
    var child = list.firstElementChild;
    var idx = 0;
    while (child) {
      items.push({ el: child, idx: idx });
      idx += 1;
      child = child.nextElementSibling;
    }
    if (items.length < 2) {
      return false;
    }
    var orig = items.slice();
    items.sort(function (a, b) {
      var c = cmp(a.el, b.el, today);
      return c !== 0 ? c : a.idx - b.idx;
    });
    var changed = false;
    var i;
    for (i = 0; i < items.length; i++) {
      if (items[i].el !== orig[i].el) {
        changed = true;
        break;
      }
    }
    if (!changed) {
      return false;
    }
    for (i = 0; i < items.length; i++) {
      list.appendChild(items[i].el);
    }
    return true;
  }

  /* Ongoing multi-day event tiles (Paul, pt1226u): a tile whose item started
     before today (Central) and ends today or later shows TODAY plus a small
     "through <end>" line. Otherwise the tile shows the item's start date.
     Mirrors the tile code in build_web.story_media, and keeps tiles right on
     days between builds. */
  var DOW = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
  var MON = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];

  function parts(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || "");
    if (!m) {
      return null;
    }
    var y = +m[1], mo = +m[2], d = +m[3];
    var dt = new Date(Date.UTC(y, mo - 1, d));
    if (dt.getUTCMonth() !== mo - 1 || dt.getUTCDate() !== d) {
      return null;
    }
    return { dow: DOW[dt.getUTCDay()], day: String(d), mon: MON[mo - 1] };
  }

  function setText(el, text) {
    if (el && el.textContent !== text) {
      el.textContent = text;
    }
  }

  function updateTile(li, today) {
    var tile = null;
    var kids = li.children || [];
    for (var i = 0; i < kids.length; i++) {
      if (kids[i].classList && kids[i].classList.contains("story__tile") &&
          !kids[i].classList.contains("story__tile--icon")) {
        tile = kids[i];
        break;
      }
    }
    if (!tile) {
      return;
    }
    var dow = tile.querySelector(".tile__dow");
    var day = tile.querySelector(".tile__day");
    var mon = tile.querySelector(".tile__mon");
    if (!dow || !day || !mon) {
      return;
    }
    var start = ymd(li.getAttribute("data-date"));
    if (!start) {
      var t = li.querySelector("time[datetime]");
      if (t) {
        start = ymd(t.getAttribute("datetime"));
      }
    }
    var end = ymd(li.getAttribute("data-date-end")) || start;
    if (!start) {
      return;
    }
    if (end < start) {
      end = start;
    }
    var ongoing = start < today && today <= end && end > start;
    var shown = parts(ongoing ? today : start);
    var endP = parts(end);
    if (!shown) {
      return;
    }
    setText(dow, shown.dow);
    setText(day, shown.day);
    setText(mon, shown.mon);
    var line = tile.querySelector(".tile__through");
    if (ongoing && endP) {
      if (!line) {
        line = document.createElement("span");
        line.className = "tile__through";
        tile.insertBefore(line, mon.nextSibling);
      }
      setText(line, "through " + endP.mon + " " + endP.day);
      tile.classList.add("story__tile--ongoing");
    } else {
      if (line && line.parentNode) {
        line.parentNode.removeChild(line);
      }
      tile.classList.remove("story__tile--ongoing");
    }
  }

  function updateTiles(today) {
    var items = document.querySelectorAll("li.story[data-date]");
    for (var i = 0; i < items.length; i++) {
      updateTile(items[i], today);
    }
  }

  function sortAll() {
    if (sorting || !document.querySelectorAll) {
      return;
    }
    var today = todayISO();
    var lists = document.querySelectorAll(".story-list, [data-date-sort]");
    sorting = true;
    try {
      updateTiles(today);
      for (var i = 0; i < lists.length; i++) {
        if (lists[i].hasAttribute("data-drop-ended")) {
          dropEnded(lists[i], today);
        }
        sortList(lists[i], today);
      }
    } finally {
      sorting = false;
    }
  }

  function schedule() {
    if (timer) {
      clearTimeout(timer);
    }
    timer = setTimeout(function () {
      timer = null;
      sortAll();
    }, 40);
  }

  function boot() {
    sortAll();
    if (!window.MutationObserver || !document.body) {
      return;
    }
    var obs = new MutationObserver(function () {
      if (!sorting) {
        schedule();
      }
    });
    obs.observe(document.body, { childList: true, subtree: true });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }

  window.fvDateSort = { sort: sortAll, today: todayISO };
})();
