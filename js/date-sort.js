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

  function sortAll() {
    if (sorting || !document.querySelectorAll) {
      return;
    }
    var today = todayISO();
    var lists = document.querySelectorAll(".story-list, [data-date-sort]");
    sorting = true;
    try {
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
