/* Message of the Day: date browsing, instant post, report. */
(function () {
  "use strict";
  var bootEl = document.getElementById("mot-boot");
  var boot = {};
  try { boot = JSON.parse(bootEl ? bootEl.textContent : "{}"); } catch (e) { boot = {}; }

  function $(sel, root) { return (root || document).querySelector(sel); }
  function pad(n) { return n < 10 ? "0" + n : String(n); }
  function todayISO() { return boot.today || new Date().toLocaleDateString("en-CA", { timeZone: "America/Chicago" }); }
  function shiftDay(iso, delta) {
    var p = iso.split("-").map(Number);
    var d = new Date(Date.UTC(p[0], p[1] - 1, p[2] + delta));
    return d.getUTCFullYear() + "-" + pad(d.getUTCMonth() + 1) + "-" + pad(d.getUTCDate());
  }
  function clampDay(day) {
    var today = todayISO();
    if (!/^\d{4}-\d{2}-\d{2}$/.test(day || "")) return today;
    return day > today ? today : day;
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
    var ribbon = (q.origin === "paul") ? "A Message from the Editor" : "Message of the Day";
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

  function renderArchive(rows) {
    var ol = document.querySelector(".mot-arch__list");
    var empty = document.querySelector(".mot-arch__empty");
    if (!ol) return;
    var today = todayISO();
    rows = (rows || []).filter(function (r) { return r && r.day && r.day <= today; });
    if (!rows.length) {
      ol.innerHTML = "";
      ol.hidden = true;
      if (empty) empty.hidden = false;
      return;
    }
    if (empty) empty.hidden = true;
    ol.hidden = false;
    ol.innerHTML = rows.map(function (r) {
      var by = (r.author || "").trim() ? " — " + esc(r.author) : "";
      var current = r.day === currentDay ? " is-current" : "";
      var aria = r.day === currentDay ? ' aria-current="date"' : "";
      return '<li class="mot-arch__item' + current + '">' +
        '<a href="?day=' + esc(r.day) + '" data-mot-day="' + esc(r.day) + '"' + aria + ">" +
        '<span class="mot-arch__date">' + esc(r.label || pretty(r.day)) + "</span>" +
        '<span class="mot-arch__text">' + esc((r.text || "").slice(0, 110)) + by + "</span></a>" +
        archiveCommentsBlock(r.posts || []) +
        "</li>";
    }).join("");
  }

  function navFor(day) {
    var prev = $("#mot-prev");
    var tod = $("#mot-today");
    if (prev) { prev.href = "?day=" + shiftDay(day, -1); prev.classList.remove("is-off"); }
    if (tod) {
      tod.href = "./";
      if (day === todayISO()) tod.setAttribute("aria-current", "date");
      else tod.removeAttribute("aria-current");
    }
    var title = document.querySelector("title");
    if (title) {
      var short = pretty(day).replace(/, \d{4}$/, "");
      title.textContent = "Message of the Day · " + short + " · Fox Valley Daily Digest";
    }
  }

  var currentDay = boot.day || todayISO();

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
      var a = ev.target.closest("a[data-mot-day], #mot-prev, #mot-today");
      if (!a || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
      ev.preventDefault();
      var day = a.getAttribute("data-mot-day");
      if (!day) {
        if (a.id === "mot-today") day = todayISO();
        else if (a.id === "mot-prev") day = shiftDay(currentDay, -1);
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

  var qs = /[?&]day=(\d{4}-\d{2}-\d{2})/.exec(location.search);
  if (qs && qs[1] !== currentDay) currentDay = clampDay(qs[1]);
  bindForm();
  bindReports(document);
  bindNav();
  navFor(currentDay);
  // Refresh from the API so posts posted since the last build show up, and so
  // a ?day= link loads the right quote.
  loadDay(currentDay, false);
})();
