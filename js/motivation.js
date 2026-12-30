/* Quote of the Day: date browsing, instant post, report. */
(function () {
  "use strict";
  var bootEl = document.getElementById("mot-boot");
  var boot = {};
  try { boot = JSON.parse(bootEl ? bootEl.textContent : "{}"); } catch (e) { boot = {}; }

  function $(sel, root) { return (root || document).querySelector(sel); }
  function pad(n) { return n < 10 ? "0" + n : String(n); }
  function todayISO() {
    // Live Chicago date so a new month collapses on the 1st even before a rebuild.
    var clock = new Date().toLocaleDateString("en-CA", { timeZone: "America/Chicago" });
    if (/^\d{4}-\d{2}-\d{2}$/.test(clock)) return clock;
    return boot.today || clock;
  }
  function shiftDay(iso, delta) {
    var p = iso.split("-").map(Number);
    var d = new Date(Date.UTC(p[0], p[1] - 1, p[2] + delta));
    return d.getUTCFullYear() + "-" + pad(d.getUTCMonth() + 1) + "-" + pad(d.getUTCDate());
  }
  function uniqueSorted(days) {
    var seen = {};
    var out = [];
    (days || []).forEach(function (d) {
      if (!/^\d{4}-\d{2}-\d{2}$/.test(d) || seen[d]) return;
      seen[d] = true;
      out.push(d);
    });
    out.sort();
    return out;
  }
  function rememberPublished(days) {
    if (!days || !days.length) return;
    boot.published_days = uniqueSorted((boot.published_days || []).concat(days));
  }
  function publishedDays() {
    var today = todayISO();
    var days = uniqueSorted(boot.published_days || []);
    days = days.filter(function (d) { return d <= today; });
    if (days.length && today >= days[0] && days.indexOf(today) < 0) {
      days.push(today);
      days.sort();
    }
    return days;
  }
  function adjacentPublished(day, dir) {
    var days = publishedDays();
    var i = days.indexOf(day);
    if (i < 0) return null;
    var j = i + dir;
    if (j < 0 || j >= days.length) return null;
    return days[j];
  }
  function clampDay(day) {
    var today = todayISO();
    var days = publishedDays();
    if (!/^\d{4}-\d{2}-\d{2}$/.test(day || "")) return today;
    if (day > today) return today;
    if (days.indexOf(day) >= 0) return day;
    var best = null;
    var i;
    for (i = 0; i < days.length; i++) {
      if (days[i] <= day) best = days[i];
    }
    return best || days[0] || today;
  }
  function pretty(iso) {
    var p = iso.split("-").map(Number);
    var d = new Date(Date.UTC(p[0], p[1] - 1, p[2]));
    var days = ["Monday","Tuesday","Wednesday","Thursday","Friday","Saturday","Sunday"];
    // getUTCDay: 0 Sun .. use a formatter instead
    return d.toLocaleDateString("en-US", { weekday: "long", month: "short", day: "numeric", year: "numeric", timeZone: "UTC" });
  }
  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;").replace(/'/g, "&#39;");
  }
  function relTime(iso) {
    if (!iso) return "";
    var dt = new Date((iso || "").replace(" ", "T"));
    if (isNaN(dt.getTime())) return "";
    var sec = Math.round((Date.now() - dt.getTime()) / 1000);
    if (sec < 45) return "Just now";
    if (sec < 3600) return Math.max(1, Math.floor(sec / 60)) + " min ago";
    if (sec < 86400) {
      var h = Math.floor(sec / 3600);
      return h === 1 ? "1 hour ago" : h + " hours ago";
    }
    if (sec < 172800) return "Yesterday";
    return Math.floor(sec / 86400) + " days ago";
  }
  function townLabel(t) {
    return ({ batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles", other: "Other" })[t] || t || "";
  }

  function quoteHTML(q, day) {
    var author = (q.author || "").trim();
    var by = author ? '<p class="mot-quote__by">— ' + esc(author) + "</p>" : "";
    var ribbon = (q.origin === "paul") ? "A Message from the Editor" : "Quote of the Day";
    return (
      '<figure class="mot-quote" data-origin="' + esc(q.origin || "curated") + '" data-day="' + esc(day) + '">' +
      '<div class="mot-quote__ornament" aria-hidden="true">' +
      '<img class="mot-quote__fox" src="../images/brand/river-fox-icon.svg" width="72" height="72" alt="">' +
      "</div>" +
      '<p class="mot-quote__origin">' + ribbon + "</p>" +
      '<blockquote class="mot-quote__text"><p>' + esc(q.text || "") + "</p></blockquote>" +
      by +
      '<figcaption class="mot-quote__date">' + esc(pretty(day)) + "</figcaption>" +
      "</figure>"
    );
  }

  function postHTML(p) {
    return (
      '<article class="mot-post" id="mot-post-' + esc(p.id) + '" data-id="' + esc(p.id) + '">' +
      '<header class="mot-post__head"><span class="mot-post__name">' + esc(p.display_name || "A neighbor") + "</span>" +
      '<span class="mot-post__town">' + esc(townLabel(p.town)) + "</span>" +
      '<time class="mot-post__when" datetime="' + esc(p.created_at || "") + '">' + esc(relTime(p.created_at)) + "</time></header>" +
      '<p class="mot-post__body">' + esc(p.body || "") + "</p>" +
      '<form class="mot-report" method="post" action="/api/motivation.php">' +
      '<input type="hidden" name="action" value="report">' +
      '<input type="hidden" name="id" value="' + esc(p.id) + '">' +
      '<button class="mot-report__btn" type="submit">Report</button></form></article>'
    );
  }

  function setCount(n) {
    var el = $("#mot-board-count");
    if (!el) return;
    el.textContent = n === 0 ? "No Notes Yet" : (n === 1 ? "1 Neighbor Note" : n + " Neighbor Notes");
  }

  function renderPosts(posts) {
    var list = $("#mot-list");
    var empty = $("#mot-empty");
    if (!list) return;
    posts = posts || [];
    list.innerHTML = posts.map(postHTML).join("");
    list.hidden = posts.length === 0;
    if (empty) empty.hidden = posts.length > 0;
    setCount(posts.length);
    bindReports(list);
  }

  function archiveCommentHTML(p) {
    var name = esc(p.display_name || "A Neighbor");
    var town = townLabel(p.town);
    var townH = town ? '<span class="mot-arch-comment__town">' + esc(town) + "</span>" : "";
    return (
      '<blockquote class="mot-arch-comment">' +
      '<p class="mot-arch-comment__body">' + esc(p.body || "") + "</p>" +
      '<footer class="mot-arch-comment__by">' +
      '<span class="mot-arch-comment__name">' + name + "</span>" +
      townH +
      "</footer></blockquote>"
    );
  }

  function archiveCommentsBlock(posts) {
    posts = posts || [];
    if (!posts.length) return "";
    var label = posts.length === 1 ? "Reader Comments (1)" : "Reader Comments (" + posts.length + ")";
    return (
      '<div class="mot-arch__comments">' +
      '<p class="mot-arch__comments-label">' + label + "</p>" +
      '<div class="mot-arch__comments-list">' + posts.map(archiveCommentHTML).join("") + "</div>" +
      "</div>"
    );
  }

  var MONTH_NAMES = ["January","February","March","April","May","June",
    "July","August","September","October","November","December"];
  var monthOpenPref = {};

  function monthKey(day) {
    return (day || "").slice(0, 7);
  }

  function monthHeading(ym) {
    var parts = (ym || "").split("-");
    var month = parseInt(parts[1], 10);
    if (!parts[0] || !month || month < 1 || month > 12) return ym || "";
    return MONTH_NAMES[month - 1] + " " + parts[0];
  }

  function commentsCountLabel(n) {
    return n === 1 ? "Reader Comments (1)" : "Reader Comments (" + n + ")";
  }

  function rememberOpenMonths() {
    document.querySelectorAll(".mot-arch__month[data-mot-month]").forEach(function (d) {
      var ym = d.getAttribute("data-mot-month");
      if (!ym || d.classList.contains("mot-arch__month--current")) return;
      var btn = d.querySelector(".mot-arch__month-toggle");
      if (btn) monthOpenPref[ym] = btn.getAttribute("aria-expanded") === "true";
    });
  }
  function setMonthOpen(monthEl, open) {
    if (!monthEl) return;
    var ym = monthEl.getAttribute("data-mot-month");
    var btn = monthEl.querySelector(".mot-arch__month-toggle");
    var panel = monthEl.querySelector(".mot-arch__month-panel");
    monthEl.classList.toggle("is-open", !!open);
    if (btn) btn.setAttribute("aria-expanded", open ? "true" : "false");
    if (panel) panel.hidden = !open;
    if (ym) monthOpenPref[ym] = !!open;
  }

  function archiveDayItem(r) {
    var by = (r.author || "").trim() ? " — " + esc(r.author) : "";
    var current = r.day === currentDay ? " is-current" : "";
    var aria = r.day === currentDay ? ' aria-current="date"' : "";
    return '<li class="mot-arch__item' + current + '">' +
      '<a href="?day=' + esc(r.day) + '" data-mot-day="' + esc(r.day) + '"' + aria + ">" +
      '<span class="mot-arch__date">' + esc(r.label || pretty(r.day)) + "</span>" +
      '<span class="mot-arch__text">' + esc(r.text || "") + by + "</span></a>" +
      archiveCommentsBlock(r.posts || []) +
      "</li>";
  }

  function groupRowsByMonth(rows) {
    var groups = [];
    var index = {};
    rows.forEach(function (r) {
      var ym = monthKey(r.day);
      if (!/^\d{4}-\d{2}$/.test(ym)) return;
      if (!index[ym]) {
        index[ym] = [];
        groups.push({ ym: ym, rows: index[ym] });
      }
      index[ym].push(r);
    });
    return groups;
  }

  function monthMessagesLabel(ym) {
    var heading = monthHeading(ym);
    return heading ? heading + " Messages" : ym || "";
  }
  function archiveMonthBlock(ym, rows, today) {
    var heading = monthMessagesLabel(ym);
    var list = '<ol class="mot-arch__list">' + rows.map(archiveDayItem).join("") + "</ol>";
    var currentYm = monthKey(today);
    var titleId = "mot-arch-month-" + esc(ym);
    var panelId = "mot-arch-panel-" + esc(ym);
    var toggleId = "mot-arch-toggle-" + esc(ym);
    if (ym === currentYm) {
      return '<section class="mot-arch__month mot-arch__month--current" data-mot-month="' + esc(ym) +
        '" aria-labelledby="' + titleId + '">' +
        '<h3 class="mot-arch__month-title" id="' + titleId + '">' + esc(heading) + "</h3>" +
        list + "</section>";
    }
    var shouldOpen = monthKey(currentDay) === ym || monthOpenPref[ym] === true;
    return '<div class="mot-arch__month' + (shouldOpen ? " is-open" : "") + '" data-mot-month="' + esc(ym) + '">' +
      '<h3 class="mot-arch__month-title visually-hidden" id="' + titleId + '">' + esc(heading) + "</h3>" +
      '<button type="button" class="mot-arch__month-toggle" id="' + toggleId +
      '" aria-expanded="' + (shouldOpen ? "true" : "false") + '" aria-controls="' + panelId + '">' +
      '<span class="mot-arch__month-toggle-inner">' +
      '<span class="mot-arch__month-label">' + esc(heading) + "</span>" +
      "</span></button>" +
      '<div class="mot-arch__month-panel" id="' + panelId + '" role="region" aria-labelledby="' + titleId + '"' +
      (shouldOpen ? "" : " hidden") + ">" + list + "</div></div>";
  }

  function renderArchive(rows) {
    var wrap = document.querySelector(".mot-arch__months");
    var empty = document.querySelector(".mot-arch__empty");
    if (!wrap) return;
    rememberOpenMonths();
    var today = todayISO();
    // Only published days through today. The current month includes today.
    var allowed = {};
    publishedDays().forEach(function (d) { allowed[d] = true; });
    rows = (rows || []).filter(function (r) {
      return r && r.day && r.day <= today && allowed[r.day];
    });
    if (!rows.length) {
      wrap.innerHTML = "";
      wrap.hidden = true;
      if (empty) empty.hidden = false;
      return;
    }
    if (empty) empty.hidden = true;
    wrap.hidden = false;
    wrap.innerHTML = groupRowsByMonth(rows).map(function (g) {
      return archiveMonthBlock(g.ym, g.rows, today);
    }).join("");
  }

  function setNavLink(el, target, rel) {
    if (!el) return;
    if (target) {
      el.href = target === todayISO() ? "./" : ("?day=" + target);
      if (rel) el.setAttribute("rel", rel);
      el.classList.remove("is-off");
      el.removeAttribute("aria-disabled");
      el.removeAttribute("tabindex");
    } else {
      el.removeAttribute("href");
      if (rel) el.setAttribute("rel", rel);
      el.classList.add("is-off");
      el.setAttribute("aria-disabled", "true");
      el.setAttribute("tabindex", "-1");
    }
  }
  function navFor(day) {
    var tod = $("#mot-today");
    var note = $("#mot-days-note");
    var prevDay = adjacentPublished(day, -1);
    var nextDay = adjacentPublished(day, 1);
    setNavLink($("#mot-prev"), prevDay, "prev");
    setNavLink($("#mot-next"), nextDay, "next");
    if (tod) {
      tod.href = "./";
      if (day === todayISO()) tod.setAttribute("aria-current", "date");
      else tod.removeAttribute("aria-current");
    }
    if (note) {
      if (!prevDay) {
        note.hidden = false;
        note.textContent = "This is the first Quote of the Day";
      } else {
        note.hidden = true;
        note.textContent = "";
      }
    }
    var title = document.querySelector("title");
    if (title) {
      var short = pretty(day).replace(/, \d{4}$/, "");
      title.textContent = "Quote of the Day · " + short + " · Fox Valley Daily Digest";
    }
  }

  // GB-578 (Dec. 29, 2026): a plain /motivation/ visit always opens on today's quote.
  // The baked boot.day can lag when a stale copy of the page is live, which kept
  // showing an earlier day's quote. Archive links still use ?day=.
  var currentDay = todayISO();

  function loadDay(day, push) {
    var requested = day;
    day = clampDay(day);
    currentDay = day;
    navFor(day);
    var dayInput = $("#mot-day");
    if (dayInput) dayInput.value = day;
    if (window.history) {
      var url = day === todayISO() ? "./" : ("?day=" + day);
      var qsDay = (function () {
        var m = /[?&]day=(\d{4}-\d{2}-\d{2})/.exec(location.search);
        return m ? m[1] : "";
      })();
      if (push && history.pushState) {
        history.pushState({ day: day }, "", url);
      } else if (history.replaceState && ((requested && requested !== day) || (qsDay && qsDay !== day))) {
        // A future ?day= (or other URL trick) is rewritten so it cannot linger.
        history.replaceState({ day: day }, "", url);
      }
    }
    fetch("/api/motivation.php?day=" + encodeURIComponent(day) + "&archive=1", {
      credentials: "same-origin",
      headers: { Accept: "application/json" },
      cache: "no-store"
    }).then(function (r) { return r.json(); }).then(function (data) {
      if (!data || !data.ok) return;
      if (data.today) boot.today = data.today;
      if (data.published_days) rememberPublished(data.published_days);
      if (data.first_day) boot.first_day = data.first_day;
      if (data.day && data.day !== day) {
        day = clampDay(data.day);
        currentDay = day;
        requested = day;
      }
      navFor(currentDay);
      var slot = $("#mot-quote-slot");
      if (slot && data.quote) slot.innerHTML = quoteHTML(data.quote, data.day || day);
      renderPosts(data.posts || []);
      if (data.archive) renderArchive(data.archive);
    }).catch(function () { /* keep the baked-in day */ });
  }

  function bindReports(root) {
    (root || document).querySelectorAll(".mot-report").forEach(function (form) {
      if (form.getAttribute("data-bound")) return;
      form.setAttribute("data-bound", "1");
      form.addEventListener("submit", function (ev) {
        ev.preventDefault();
        var fd = new FormData(form);
        fetch("/api/motivation.php", {
          method: "POST",
          body: fd,
          credentials: "same-origin",
          headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
        }).then(function (r) { return r.json(); }).then(function (data) {
          var btn = form.querySelector("button");
          if (btn) { btn.disabled = true; btn.textContent = "Reported"; }
          var art = form.closest(".mot-post");
          if (data && data.hidden && art) {
            art.classList.add("is-hidden");
            var list = $("#mot-list");
            if (list && art.parentNode === list) {
              art.remove();
              var left = list.querySelectorAll(".mot-post").length;
              renderPosts(Array.prototype.map.call(list.querySelectorAll(".mot-post"), function () { return null; }));
              // simpler: just reload the day
              loadDay(currentDay, false);
            }
          }
        }).catch(function () {
          form.submit();
        });
      });
    });
  }

  function bindForm() {
    var form = $("#mot-form");
    if (!form) return;
    var started = $("#mot-started");
    if (started) started.value = String(Date.now());
    var body = $("#mot-body");
    var count = $("#mot-count");
    if (body && count) {
      var upd = function () { count.textContent = String((body.value || "").length); };
      body.addEventListener("input", upd);
      upd();
    }
    var err = form.querySelector(".mot-form__error");
    var ok = form.querySelector(".mot-form__ok");
    function showErr(msg) {
      if (err) { err.hidden = !msg; err.textContent = msg || ""; }
      if (ok) ok.hidden = true;
    }
    function showOk(msg) {
      if (ok) { ok.hidden = !msg; ok.textContent = msg || ""; }
      if (err) err.hidden = true;
    }
    form.addEventListener("submit", function (ev) {
      ev.preventDefault();
      showErr("");
      var fd = new FormData(form);
      var name = String(fd.get("display_name") || "").trim();
      var town = String(fd.get("town") || "");
      var text = String(fd.get("body") || "").trim();
      if (name.length < 1) return showErr("Please enter a first name or display name.");
      if (!town) return showErr("Please choose a town.");
      if (text.length < 10 || text.length > 500) return showErr("Please write a response of 10 to 500 characters.");
      var btn = form.querySelector(".mot-submit");
      if (btn) btn.disabled = true;
      fetch(form.getAttribute("action") || "/api/motivation.php", {
        method: "POST",
        body: fd,
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, status: r.status, body: j }; }); })
        .then(function (res) {
          if (btn) btn.disabled = false;
          var data = res.body || {};
          if (!data.ok) {
            showErr(data.message || data.error || "Please check your note and try again.");
            return;
          }
          if (data.state === "published" && data.post) {
            var list = $("#mot-list");
            var empty = $("#mot-empty");
            if (list) {
              list.hidden = false;
              list.insertAdjacentHTML("afterbegin", postHTML(data.post));
              bindReports(list);
              var n = list.querySelectorAll(".mot-post").length;
              setCount(n);
            }
            if (empty) empty.hidden = true;
            form.reset();
            if (started) started.value = String(Date.now());
            var dayInput = $("#mot-day");
            if (dayInput) dayInput.value = currentDay;
            if (count) count.textContent = "0";
            showOk("Thanks. Your note is on the page.");
          } else {
            form.reset();
            if (started) started.value = String(Date.now());
            var dayInput2 = $("#mot-day");
            if (dayInput2) dayInput2.value = currentDay;
            showOk(data.message || "Thanks. We received your note.");
          }
        }).catch(function () {
          if (btn) btn.disabled = false;
          form.submit();
        });
    });
  }

  function bindNav() {
    document.addEventListener("click", function (ev) {
      var toggle = ev.target.closest(".mot-arch__month-toggle");
      if (toggle) {
        ev.preventDefault();
        var monthEl = toggle.closest(".mot-arch__month");
        var open = toggle.getAttribute("aria-expanded") !== "true";
        setMonthOpen(monthEl, open);
        return;
      }
      var a = ev.target.closest("a[data-mot-day], #mot-prev, #mot-next, #mot-today");
      if (!a || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
      if (a.getAttribute("aria-disabled") === "true" || a.classList.contains("is-off")) {
        ev.preventDefault();
        return;
      }
      ev.preventDefault();
      var day = a.getAttribute("data-mot-day");
      if (!day) {
        if (a.id === "mot-today") day = todayISO();
        else if (a.id === "mot-prev") day = adjacentPublished(currentDay, -1);
        else if (a.id === "mot-next") day = adjacentPublished(currentDay, 1);
      }
      if (day) loadDay(day, true);
    });
    window.addEventListener("popstate", function (ev) {
      var day = (ev.state && ev.state.day) || (function () {
        var m = /[?&]day=(\d{4}-\d{2}-\d{2})/.exec(location.search);
        return m ? clampDay(m[1]) : todayISO();
      })();
      loadDay(day, false);
    });
  }

  function wantsTop() {
    var hash = location.hash;
    return !hash || hash === "#" || hash === "#top";
  }
  function stayAtTop() {
    // Sidebar "Share Your Take" (and a plain /motivation/ visit) should show
    // the day's message first, not the form or a restored scroll position.
    if (!wantsTop()) return;
    var active = document.activeElement;
    if (active && (active.tagName === "INPUT" || active.tagName === "SELECT" || active.tagName === "TEXTAREA")) {
      try { active.blur(); } catch (e) {}
    }
    var topEl = document.getElementById("top");
    if (topEl && typeof topEl.focus === "function") {
      try { topEl.focus({ preventScroll: true }); } catch (e) {}
    }
    if (typeof window.scrollTo === "function") window.scrollTo(0, 0);
  }
  stayAtTop();
  if (typeof requestAnimationFrame === "function") requestAnimationFrame(stayAtTop);
  window.addEventListener("pageshow", stayAtTop);

  var qs = /[?&]day=(\d{4}-\d{2}-\d{2})/.exec(location.search);
  if (qs) currentDay = clampDay(qs[1]);
  bindForm();
  bindReports(document);
  bindNav();
  navFor(currentDay);
  // Refresh from the API so posts posted since the last build show up, and so
  // a ?day= link loads the right quote.
  loadDay(currentDay, false);
})();
