/* Date order for story lists: today first, then upcoming (soonest first),
   then past (most recent first), then undated. Uses America/Chicago.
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
    var s = String(value || "");
    var m = /^(\d{4}-\d{2}-\d{2})/.exec(s);
    return m ? m[1] : "";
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

  function titleOf(el) {
    var n = el.querySelector && el.querySelector(".story__title, .ts-card__title, a");
    return ((n && n.textContent) || el.textContent || "").replace(/\s+/g, " ").trim();
  }

  function rank(el, today) {
    var s = spanOf(el);
    if (!s.start) {
      return { bucket: 3, key: "0", title: titleOf(el) };
    }
    if (s.start <= today && today <= s.end) {
      return { bucket: 0, key: s.start, title: titleOf(el) };
    }
    if (s.start > today) {
      return { bucket: 1, key: s.start, title: titleOf(el) };
    }
    return { bucket: 2, key: s.end, title: titleOf(el) };
  }

  function cmp(a, b, today) {
    var ra = rank(a, today);
    var rb = rank(b, today);
    if (ra.bucket !== rb.bucket) {
      return ra.bucket - rb.bucket;
    }
    if (ra.bucket === 2) {
      if (ra.key !== rb.key) {
        return ra.key < rb.key ? 1 : -1;
      }
    } else if (ra.key !== rb.key) {
      return ra.key < rb.key ? -1 : 1;
    }
    if (ra.title !== rb.title) {
      return ra.title < rb.title ? -1 : 1;
    }
    return 0;
  }

  function sortList(list, today) {
    var items = [];
    var child = list.firstElementChild;
    while (child) {
      items.push(child);
      child = child.nextElementSibling;
    }
    if (items.length < 2) {
      return false;
    }
    var orig = items.slice();
    items.sort(function (a, b) {
      return cmp(a, b, today);
    });
    var changed = false;
    var i;
    for (i = 0; i < items.length; i++) {
      if (items[i] !== orig[i]) {
        changed = true;
        break;
      }
    }
    if (!changed) {
      return false;
    }
    for (i = 0; i < items.length; i++) {
      list.appendChild(items[i]);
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
