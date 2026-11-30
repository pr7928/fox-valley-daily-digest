/* Fox Valley Daily Digest — Local Jobs form, town filter, and live board.
   The form works without this file (plain POST to /api/jobs.php). */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var TYPES = { "full-time": "Full-time", "part-time": "Part-time", seasonal: "Seasonal", internship: "Internship" };
  var HIGHLIGHT_MAX = 160;

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function esc(s) {
    return String(s || "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function safeLink(url) {
    url = String(url || "").trim();
    return /^https?:\/\//i.test(url) ? url : "";
  }
  function postedLabel(iso) {
    if (!iso) return "";
    var p = String(iso).slice(0, 10).split("-");
    if (p.length !== 3) return "";
    var months = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
    var mi = parseInt(p[1], 10) - 1;
    if (mi < 0 || mi > 11) return "";
    return months[mi] + " " + parseInt(p[2], 10);
  }

  function renderItem(item) {
    var city = CITIES[item.city] || "";
    var typ = TYPES[item.job_type] || "";
    var pay = item.pay ? esc(item.pay) : "";
    var meta = [];
    if (city) meta.push("<span>" + esc(city) + "</span>");
    if (typ) meta.push("<span>" + esc(typ) + "</span>");
    if (pay) meta.push("<span>" + pay + "</span>");
    if (item.posted) meta.push("<time datetime=\"" + esc(String(item.posted).slice(0, 10)) + "\">Posted " + esc(postedLabel(item.posted)) + "</time>");
    var apply = "";
    var link = item.apply_kind === "link" ? safeLink(item.apply_link) : "";
    if (link) {
      apply = '<a class="cn-join" href="' + esc(link) + '" target="_blank" rel="noopener noreferrer nofollow ugc">Apply</a>';
    } else if (item.apply_kind === "in-person" && item.apply_address) {
      apply = '<span class="job-inperson">Apply in person: ' + esc(item.apply_address) + "</span>";
    }
    var id = String(item.id || "");
    var chips = typ ? '<span class="cm-chip">' + esc(typ) + "</span>" : "";
    if (city) chips += ' <span class="cm-chip cm-chip--city">' + esc(city) + "</span>";
    return (
      '<article class="cn-card job-card" data-id="' + esc(id) + '" data-city="' + esc(item.city || "") + '">' +
        (chips ? '<p class="cn-card__chips">' + chips + "</p>" : "") +
        "<h3 class=\"cn-card__title\">" + esc(item.title || "") + "</h3>" +
        '<p class="job-card__employer">' + esc(item.employer || "") + "</p>" +
        (meta.length ? '<p class="cn-card__meta">' + meta.join(' <span aria-hidden="true">·</span> ') + "</p>" : "") +
        (item.highlight ? '<p class="cn-card__desc job-card__highlight">' + esc(item.highlight) + "</p>" : "") +
        '<p class="cn-card__actions">' + apply +
          '<form class="cn-report" method="post" action="/api/jobs.php">' +
            '<input type="hidden" name="report_id" value="' + esc(id) + '">' +
            '<button type="submit" class="cn-report__btn">Report this listing</button>' +
          "</form></p>" +
        '<p class="cn-report__done" hidden>Thanks. We’ll take a look.</p>' +
      "</article>"
    );
  }

  function currentFilter() {
    var btn = document.querySelector(".job-filter__btn[aria-pressed='true']");
    return btn ? btn.getAttribute("data-city") || "all" : "all";
  }

  function applyFilter() {
    var city = currentFilter();
    var cards = document.querySelectorAll("#jobs-board .job-card");
    var shown = 0;
    for (var i = 0; i < cards.length; i++) {
      var ok = city === "all" || cards[i].getAttribute("data-city") === city;
      cards[i].hidden = !ok;
      if (ok) shown++;
    }
    var empty = document.querySelector(".job-empty-filter");
    var none = document.querySelector(".job-empty");
    if (empty) {
      empty.hidden = !(cards.length && shown === 0);
    }
    if (none && none.getAttribute("data-global") === "1") {
      none.hidden = cards.length > 0;
    }
  }

  function renderBoard(items) {
    var list = document.querySelector("#jobs-board .job-list");
    var empty = document.querySelector(".job-empty");
    if (!list) return;
    if (!items || !items.length) {
      list.innerHTML = "";
      if (empty) { empty.hidden = false; empty.setAttribute("data-global", "1"); }
      applyFilter();
      return;
    }
    if (empty) { empty.hidden = true; empty.setAttribute("data-global", "0"); }
    list.innerHTML = items.map(renderItem).join("");
    applyFilter();
    bindReports(document.getElementById("jobs-board"));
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
        fetch(form.getAttribute("action") || "/api/jobs.php", {
          method: "POST",
          body: new FormData(form),
          credentials: "same-origin",
          headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
        })
          .then(function (res) { return res.json().then(function (data) { return { ok: res.ok && data && data.ok, data: data || {} }; }); })
          .then(function (r) {
            var card = form.closest(".job-card, .job-feature");
            if (r.ok && card) {
              var done = card.querySelector(".cn-report__done");
              form.hidden = true;
              if (done) done.hidden = false;
              window.setTimeout(function () {
                card.remove();
                var feat = document.getElementById("today-job");
                if (feat && !feat.querySelector(".job-feature, .job-card")) {
                  var ph = feat.querySelector(".job-feature-empty");
                  if (ph) ph.hidden = false;
                }
                applyFilter();
                var list = document.querySelector("#jobs-board .job-list");
                var none = document.querySelector(".job-empty");
                if (list && none && !list.querySelector(".job-card")) {
                  none.hidden = false;
                  none.setAttribute("data-global", "1");
                }
              }, 1200);
            } else if (btn) {
              btn.disabled = false;
            }
          })
          .catch(function () { form.submit(); });
      });
    }
  }

  function loadBoard() {
    fetch("/data/jobs.json", { credentials: "same-origin", cache: "no-store" })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (data) {
        if (!data || !Array.isArray(data.items)) return;
        renderBoard(data.items);
      })
      .catch(function () { bindReports(document.getElementById("jobs-board")); bindReports(document.getElementById("today-job")); });
  }

  ready(function () {
    bindReports(document.getElementById("jobs-board"));
    bindReports(document.getElementById("today-job"));
    var filters = document.querySelectorAll(".job-filter__btn");
    for (var f = 0; f < filters.length; f++) {
      filters[f].addEventListener("click", function () {
        for (var i = 0; i < filters.length; i++) filters[i].setAttribute("aria-pressed", "false");
        this.setAttribute("aria-pressed", "true");
        applyFilter();
      });
    }
    loadBoard();

    var form = document.getElementById("jobs-form");
    if (!form) return;
    var thanks = document.querySelector(".submit-thanks");
    var err = form.querySelector(".submit-error");
    var highlight = form.querySelector("[name='highlight']");
    var count = form.querySelector("[data-highlight-count]");
    var applyLinkWrap = form.querySelector("[data-apply-link]");
    var applyAddrWrap = form.querySelector("[data-apply-address]");
    var linkInput = form.querySelector("[name='apply_link']");
    var addrInput = form.querySelector("[name='apply_address']");

    function applyKind() {
      var r = form.querySelector("[name='apply_kind']:checked");
      return r ? r.value : "link";
    }
    function syncApply() {
      var k = applyKind();
      if (applyLinkWrap) applyLinkWrap.hidden = k !== "link";
      if (applyAddrWrap) applyAddrWrap.hidden = k !== "in-person";
      if (linkInput) linkInput.required = k === "link";
      if (addrInput) addrInput.required = k === "in-person";
    }
    var radios = form.querySelectorAll("[name='apply_kind']");
    for (var j = 0; j < radios.length; j++) radios[j].addEventListener("change", syncApply);
    syncApply();

    if (highlight && count) {
      var upd = function () { count.textContent = String((highlight.value || "").length); };
      highlight.addEventListener("input", upd);
      upd();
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
      for (var i = 0; i < fields.length; i++) {
        var el = fields[i];
        if (el.type === "radio") continue;
        if (el.disabled || el.closest("[hidden]")) continue;
        if (!String(el.value || "").trim()) {
          var lab = form.querySelector("label[for='" + el.id + "']");
          var name = lab ? lab.childNodes[0].textContent.trim() : "This field";
          showError("Please fill in: " + name + ".", el);
          return;
        }
      }
      if (highlight && (highlight.value || "").trim().length > HIGHLIGHT_MAX) {
        showError("Please keep the highlight to 160 characters or fewer (about two lines).", highlight);
        return;
      }
      var email = form.querySelector("[name='email']");
      if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        showError("Please enter a valid email address. It stays private.", email);
        return;
      }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      fetch(form.getAttribute("action") || "/api/jobs.php", {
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
            link.setAttribute("href", "/jobs/#board");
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
