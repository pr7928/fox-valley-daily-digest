/* Fox Valley Daily Digest — Let's Connect form + live board.
   The form works without this file (plain POST to /api/connect.php). */
(function () {
  "use strict";
  var CATS = {
    "walking-running": "Walking & running",
    biking: "Biking",
    "book-club": "Book club",
    "games-trivia": "Games & trivia",
    coffee: "Coffee & conversation",
    volunteering: "Volunteering",
    "arts-crafts": "Arts & crafts",
    music: "Music",
    outdoors: "Outdoors & nature",
    food: "Food & dining",
    "parents-kids": "Parents & kids",
    seniors: "Seniors",
    fitness: "Fitness",
    other: "Other"
  };
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles", all: "All three towns" };
  var SIZES = { "2-4": "2–4 people", "5-10": "5–10 people", "10-plus": "10 or more", any: "Any size" };

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function pad(n) { return (n < 10 ? "0" : "") + n; }
  function esc(s) {
    return String(s || "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function safeLink(url) {
    url = String(url || "").trim();
    return /^https?:\/\//i.test(url) ? url : "";
  }
  function whenLabel(item) {
    var kind = item.when_kind || "";
    if (kind === "recurring") {
      return item.when_note ? "Recurring · " + item.when_note : "Recurring";
    }
    if (kind === "flexible") {
      return item.when_note ? "Flexible · " + item.when_note : "Flexible timing";
    }
    var starts = String(item.starts || "");
    if (!starts) return "";
    var d = new Date(starts.length === 10 ? starts + "T00:00:00" : starts.replace(" ", "T"));
    if (isNaN(d.getTime())) return "";
    var days = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
    var months = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
    var label = days[d.getDay()] + ", " + months[d.getMonth()] + " " + d.getDate();
    if (d.getHours() || d.getMinutes()) {
      var h = d.getHours();
      var ap = h >= 12 ? "PM" : "AM";
      var hr = h % 12 || 12;
      var min = d.getMinutes();
      label += " · " + hr + (min ? ":" + pad(min) : "") + " " + ap;
    }
    return label;
  }

  var FLYER_URL = /^\/images\/connect-flyers\/\d+-[0-9a-f]{8}(?:-thumb)?\.(?:webp|jpg)$/;
  /* Must match flyer_html() in fox-valley-digest/connect.py. */
  function flyerHtml(item, title) {
    var fl = item.flyer || {};
    var thumb = String(fl.thumb || "");
    var full = String(fl.src || "");
    if (!FLYER_URL.test(thumb)) return "";
    if (!FLYER_URL.test(full)) full = thumb;
    var w = parseInt(fl.w, 10), h = parseInt(fl.h, 10);
    var dims = w > 0 && h > 0 ? ' width="' + w + '" height="' + h + '"' : "";
    return (
      '<figure class="cn-flyer"><a class="cn-flyer__link" href="' + esc(full) + '" target="_blank" rel="noopener noreferrer">' +
      '<img src="' + esc(thumb) + '"' + dims + ' loading="lazy" decoding="async" alt="Flyer for ' + title + '">' +
      '<span class="cn-flyer__cap">Open Full Size</span></a></figure>'
    );
  }

  function renderItem(item) {
    var title = esc(item.title || "");
    var link = safeLink(item.join_link);
    var cat = CATS[item.category] || "Get-together";
    var city = CITIES[item.city] || "";
    var size = SIZES[item.group_size] || "";
    var when = whenLabel(item);
    var starts = String(item.starts || "");
    var whenHtml = when ? (starts ? '<time datetime="' + esc(starts.slice(0, 16)) + '">' + esc(when) + "</time>" : "<span>" + esc(when) + "</span>") : "";
    var meta = [];
    if (whenHtml) meta.push(whenHtml);
    if (item.place) meta.push("<span>" + esc(item.place) + "</span>");
    if (size) meta.push("<span>" + esc(size) + "</span>");
    if (item.organizer) meta.push("<span>Suggested by " + esc(item.organizer) + "</span>");
    var join = link
      ? ' <a class="cn-join" href="' + esc(link) + '" target="_blank" rel="noopener noreferrer nofollow ugc">How to join</a>'
      : "";
    var id = String(item.id || "");
    var flyer = flyerHtml(item, title);
    return (
      '<article class="' + (flyer ? "cn-card cn-card--flyer" : "cn-card") + '" data-id="' + esc(id) + '">' +
        '<p class="cn-card__chips"><span class="cm-chip">' + esc(cat) + "</span>" +
        (city ? ' <span class="cm-chip cm-chip--city">' + esc(city) + "</span>" : "") + "</p>" +
        "<h3 class=\"cn-card__title\">" + title + "</h3>" +
        (meta.length ? '<p class="cn-card__meta">' + meta.join(' <span aria-hidden="true">·</span> ') + "</p>" : "") +
        (item.description ? '<p class="cn-card__desc">' + esc(item.description) + "</p>" : "") +
        flyer +
        '<p class="cn-card__actions">' + join +
          '<form class="cn-report" method="post" action="/api/connect.php">' +
            '<input type="hidden" name="report_id" value="' + esc(id) + '">' +
            '<button type="submit" class="cn-report__btn">Report this listing</button>' +
          "</form></p>" +
        '<p class="cn-report__done" hidden>Thanks. We’ll take a look.</p>' +
      "</article>"
    );
  }

  function renderBoard(items) {
    var board = document.getElementById("connect-board");
    var empty = document.querySelector(".cn-empty");
    var list = document.querySelector(".cn-list");
    if (!board || !list) return;
    if (!items || !items.length) {
      list.innerHTML = "";
      if (empty) empty.hidden = false;
      return;
    }
    if (empty) empty.hidden = true;
    list.innerHTML = items.map(renderItem).join("");
  }

  function bindReports(root) {
    var forms = (root || document).querySelectorAll(".cn-report");
    for (var i = 0; i < forms.length; i++) {
      forms[i].addEventListener("submit", function (event) {
        event.preventDefault();
        var form = event.currentTarget;
        if (!window.confirm("Report this listing for review? It will come down until we can take a look.")) return;
        var btn = form.querySelector("[type='submit']");
        if (btn) btn.disabled = true;
        fetch(form.getAttribute("action") || "/api/connect.php", {
          method: "POST",
          body: new FormData(form),
          credentials: "same-origin",
          headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
        })
          .then(function (res) { return res.json().then(function (data) { return { ok: res.ok && data && data.ok, data: data || {} }; }); })
          .then(function (r) {
            var card = form.closest(".cn-card");
            if (r.ok && card) {
              var done = card.querySelector(".cn-report__done");
              form.hidden = true;
              if (done) { done.hidden = false; }
              window.setTimeout(function () { card.remove(); maybeEmpty(); }, 1200);
            } else if (btn) {
              btn.disabled = false;
            }
          })
          .catch(function () { form.submit(); });
      });
    }
  }

  function maybeEmpty() {
    var list = document.querySelector(".cn-list");
    var empty = document.querySelector(".cn-empty");
    if (list && empty && !list.querySelector(".cn-card")) empty.hidden = false;
  }

  function loadBoard() {
    fetch("/data/connect.json", { credentials: "same-origin", cache: "no-store" })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (data) {
        if (!data || !Array.isArray(data.items)) return;
        renderBoard(data.items);
        bindReports(document.getElementById("connect-board"));
      })
      .catch(function () { bindReports(document.getElementById("connect-board")); });
  }

  ready(function () {
    var form = document.getElementById("connect-form");
    bindReports(document.getElementById("connect-board"));
    loadBoard();
    if (!form) return;
    var thanks = document.querySelector(".submit-thanks");
    var err = form.querySelector(".submit-error");
    var when = form.querySelector("[name='starts']");
    var whenDt = form.querySelector("[data-when-datetime]");
    var whenRec = form.querySelector("[data-when-recurring]");
    var desc = form.querySelector("[name='description']");
    var count = form.querySelector("[data-desc-count]");

    if (when) {
      var d = new Date();
      when.min = d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate()) + "T00:00";
    }

    function whenKind() {
      var r = form.querySelector("[name='when_kind']:checked");
      return r ? r.value : "datetime";
    }
    function syncWhen() {
      var k = whenKind();
      if (when) when.required = k === "datetime";
      if (whenDt) whenDt.hidden = k !== "datetime";
      if (whenRec) whenRec.hidden = k !== "recurring";
    }
    var radios = form.querySelectorAll("[name='when_kind']");
    for (var j = 0; j < radios.length; j++) radios[j].addEventListener("change", syncWhen);
    syncWhen();

    if (desc && count) {
      var upd = function () { count.textContent = String((desc.value || "").length); };
      desc.addEventListener("input", upd);
      upd();
    }

    /* Optional flyer: same 10 MB limit as Reader Photos, with a preview. */
    var FLYER_MAX = 10 * 1024 * 1024;
    var flyerInput = form.querySelector("[data-cn-flyer]");
    var flyerPrev = form.querySelector("[data-cn-flyer-preview]");
    var flyerUrl = null;
    function flyerIsPdf(f) { return /pdf/i.test(f.type || "") || /\.pdf$/i.test(f.name || ""); }
    function flyerOk(f) {
      return /^image\/(jpeg|png|webp|heic|heif)$/i.test(f.type || "") || /\.(jpe?g|png|webp|heic|heif|pdf)$/i.test(f.name || "") || flyerIsPdf(f);
    }
    function clearFlyerPreview() {
      if (flyerUrl && window.URL) { URL.revokeObjectURL(flyerUrl); flyerUrl = null; }
      if (flyerPrev) {
        flyerPrev.hidden = true;
        var im = flyerPrev.querySelector("img");
        if (im) { im.hidden = true; im.removeAttribute("src"); }
        var nm = flyerPrev.querySelector("[data-cn-flyer-name]");
        if (nm) nm.textContent = "";
      }
    }
    if (flyerInput) {
      flyerInput.addEventListener("change", function () {
        err.hidden = true;
        clearFlyerPreview();
        var f = flyerInput.files && flyerInput.files[0];
        if (!f) return;
        if (f.size > FLYER_MAX) { showError("That flyer is larger than 10 MB. Please choose a smaller file.", flyerInput); flyerInput.value = ""; return; }
        if (!flyerOk(f)) { showError("That file isn’t a flyer we can use. Please choose a JPEG, PNG, WebP, HEIC, or PDF file, or save your flyer as a JPG or PNG.", flyerInput); flyerInput.value = ""; return; }
        if (!flyerPrev) return;
        var im = flyerPrev.querySelector("img");
        var nm = flyerPrev.querySelector("[data-cn-flyer-name]");
        if (im && window.URL && /^image\/(jpeg|png|webp)$/i.test(f.type || "")) {
          flyerUrl = URL.createObjectURL(f);
          im.src = flyerUrl;
          im.hidden = false;
        }
        if (nm) {
          nm.textContent = f.name + (flyerIsPdf(f) ? " · the first page will be used" : "");
        }
        flyerPrev.hidden = false;
      });
      var clearBtn = form.querySelector("[data-cn-flyer-clear]");
      if (clearBtn) clearBtn.addEventListener("click", function () { flyerInput.value = ""; clearFlyerPreview(); flyerInput.focus(); });
      form.addEventListener("reset", clearFlyerPreview);
    }

    function showError(msg, field) {
      err.hidden = false;
      err.textContent = msg;
      if (field && field.focus) field.focus();
      else err.scrollIntoView({ block: "center" });
    }

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      err.hidden = true;
      var fields = form.querySelectorAll("input[required], select[required], textarea[required]");
      for (var f = 0; f < fields.length; f++) {
        var el = fields[f];
        if (el.type === "radio") continue;
        if (el.disabled || el.closest("[hidden]")) continue;
        if (!String(el.value || "").trim()) {
          var lab = form.querySelector("label[for='" + el.id + "']");
          var name = lab ? lab.childNodes[0].textContent.trim() : "This field";
          showError("Please fill in: " + name + ".", el);
          return;
        }
      }
      var email = form.querySelector("[name='email']");
      if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        showError("Please enter a valid email address. It stays private.", email);
        return;
      }
      if (when && when.required && when.value && when.min && when.value < when.min) {
        showError("That date has already passed. Please pick an upcoming date.", when);
        return;
      }
      var flyerFile = flyerInput && flyerInput.files && flyerInput.files[0];
      if (flyerFile && flyerFile.size > FLYER_MAX) {
        showError("That flyer is larger than 10 MB. Please choose a smaller file.", flyerInput);
        return;
      }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      fetch(form.getAttribute("action") || "/api/connect.php", {
        method: "POST",
        body: new FormData(form),
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (res) {
          return res.json().then(function (data) { return { ok: res.ok && data && data.ok, data: data || {} }; });
        })
        .then(function (r) {
          if (!r.ok) {
            btn.disabled = false;
            btn.textContent = prev;
            showError(r.data.message || "Something went wrong. Please try again.");
            return;
          }
          form.hidden = true;
          thanks.hidden = false;
          var label = thanks.querySelector("[data-thanks-label]");
          var msg = thanks.querySelector("[data-thanks-message]");
          var link = thanks.querySelector("[data-thanks-link]");
          var published = r.data.state === "published";
          label.textContent = published ? "Posted" : "Received";
          msg.textContent = r.data.message || "";
          if (published && link) {
            link.hidden = false;
            link.setAttribute("href", "/connect/#board");
            link.textContent = "See it on the board";
          }
          if (published) loadBoard();
          thanks.focus();
          thanks.scrollIntoView({ block: "start" });
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = prev;
          form.submit();
        });
    });
  });
})();
