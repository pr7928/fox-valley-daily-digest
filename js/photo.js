/* Fox Valley Daily Digest — Reader Photo of the Day (progressive enhancement).
   The form works without this file: POST to /api/photo.php, then /photo/?sent=1#thanks. */
(function () {
  var MAX = 10 * 1024 * 1024;
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function showThanks(form, thanks, message) {
    form.hidden = true;
    thanks.classList.add("is-shown");
    if (message) {
      var m = thanks.querySelector("[data-rp-message]");
      if (m) m.textContent = message;
    }
    try { thanks.focus({ preventScroll: false }); } catch (e) { thanks.focus(); }
  }
  function enhanceForm(form) {
    var wrap = form.closest(".rp-form-wrap");
    var thanks = wrap && wrap.querySelector(".rp-thanks");
    var err = form.querySelector(".rp-error");
    var file = form.querySelector("input[type=file]");
    var preview = form.querySelector(".rp-preview");
    var url = null;
    function fail(msg) {
      err.hidden = false;
      err.textContent = msg;
      err.scrollIntoView({ block: "center", behavior: "smooth" });
    }
    if (file) {
      file.addEventListener("change", function () {
        err.hidden = true;
        var f = file.files && file.files[0];
        if (!f) { preview.hidden = true; return; }
        if (f.size > MAX) { fail("That photo is larger than 10 MB. Please choose a smaller one."); file.value = ""; preview.hidden = true; return; }
        if (f.type && !/^image\//.test(f.type)) { fail("That file isn’t a photo. Please choose a JPEG, PNG, or HEIC image."); file.value = ""; return; }
        if (url && window.URL) URL.revokeObjectURL(url);
        if (window.URL && /jpe?g|png|webp|gif/i.test(f.type || "")) {
          url = URL.createObjectURL(f);
          preview.querySelector("img").src = url;
          preview.hidden = false;
        } else {
          preview.hidden = true; // HEIC usually can't be previewed in the browser; the server converts it
        }
      });
    }
    if (/[?&]sent=1(?:&|$)/.test(location.search) && thanks) {
      showThanks(form, thanks);
    }
    if (!window.fetch || !window.FormData || !thanks) return;
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      err.hidden = true;
      if (!form.checkValidity || form.checkValidity()) {
        var f = file && file.files && file.files[0];
        if (f && f.size > MAX) { fail("That photo is larger than 10 MB. Please choose a smaller one."); return; }
      } else {
        if (form.reportValidity) form.reportValidity();
        return;
      }
      var btn = form.querySelector("[type=submit]");
      var label = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Uploading…";
      fetch(form.getAttribute("action"), {
        method: "POST",
        body: new FormData(form),
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (res) {
          return res.json().then(function (d) { return { ok: res.ok && d && d.ok, message: (d && d.message) || "" }; },
            function () { return { ok: false, message: res.status === 413 ? "That photo is too large. Please send one under 10 MB." : "" }; });
        })
        .then(function (r) {
          if (r.ok) { form.reset(); if (preview) preview.hidden = true; showThanks(form, thanks, r.message); return; }
          btn.disabled = false;
          btn.textContent = label;
          fail(r.message || "Something went wrong. Please try again.");
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = label;
          fail("We couldn’t reach the server. Check your connection and try again.");
        });
    });
  }

  function voteClient() {
    var k = "fvddPhotoVoteClient";
    try {
      var id = localStorage.getItem(k);
      if (id && id.length >= 12) return id;
      id = (window.crypto && crypto.randomUUID)
        ? crypto.randomUUID().replace(/-/g, "")
        : Date.now().toString(36) + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
      if (id.length < 12) id = (id + "xxxxxxxxxxxx").slice(0, 16);
      localStorage.setItem(k, id);
      return id;
    } catch (e) { return ""; }
  }
  function voteStore(week) {
    var k = "fvddPhotoVotes";
    function read() {
      try { return JSON.parse(localStorage.getItem(k) || "{}") || {}; } catch (e) { return {}; }
    }
    function write(all) { try { localStorage.setItem(k, JSON.stringify(all)); } catch (e) {} }
    return {
      list: function () { var all = read(); return all[week] || []; },
      add: function (photo) {
        var all = read();
        var cur = all[week] || [];
        if (cur.indexOf(photo) === -1) cur.push(photo);
        all[week] = cur;
        write(all);
      }
    };
  }
  function applyVote(form, voted, count) {
    var btn = form.querySelector(".rp-vote__btn");
    var lab = form.querySelector(".rp-vote__label");
    var n = form.querySelector("[data-vote-count]");
    if (n && typeof count === "number") n.textContent = String(count);
    if (!btn) return;
    if (voted) {
      btn.setAttribute("aria-pressed", "true");
      btn.disabled = true;
      if (lab) lab.textContent = "Voted";
      var caption = (btn.getAttribute("aria-label") || "").replace(/^Vote for this photo: /, "").replace(/^You voted for this photo: /, "");
      if (caption) btn.setAttribute("aria-label", "You voted for this photo: " + caption);
    }
  }
  function setStatus(form, msg) {
    var row = form.closest(".rp-vote-row") || form.parentNode;
    if (!row) return;
    var s = row.querySelector(".rp-vote__status");
    if (!s) {
      s = document.createElement("span");
      s.className = "rp-vote__status";
      s.setAttribute("role", "status");
      s.setAttribute("aria-live", "polite");
      row.appendChild(s);
    }
    s.textContent = msg || "";
  }
  function fillLeader(data, meta) {
    var box = document.querySelector("[data-rp-leader]");
    if (!box || !data) return;
    var body = box.querySelector("[data-rp-leader-body]");
    if (!body) return;
    var id = data.leader;
    var photos = (meta && meta.photos) || {};
    var counts = data.counts || {};
    if (!id || !photos[id]) {
      if (!(meta && meta.hasThisWeek)) return;
      var n = 0;
      for (var k in counts) if (Object.prototype.hasOwnProperty.call(counts, k)) n += counts[k] || 0;
      if (n === 0) body.innerHTML = "<p class=\"rp-week__empty\">Be the first to vote on this week’s photos. The leader will appear here.</p>";
      return;
    }
    var p = photos[id];
    var votes = counts[id] || 0;
    var voteWord = votes === 1 ? "1 vote" : votes + " votes";
    body.innerHTML = '<a class="rp-week__shot" href="' + p.href + '">'
      + '<span class="rp-week__media"><img src="' + p.thumb + '" width="240" height="160" alt=""></span>'
      + '<span><p class="rp-week__cap">' + p.caption + '</p>'
      + '<p class="rp-week__by">Photo by ' + p.credit + (p.city ? " · " + p.city : "") + "</p>"
      + '<p class="rp-week__meta">This week’s leader · ' + voteWord + "</p></span></a>";
  }
  function enhanceVotes() {
    var forms = document.querySelectorAll("form.rp-vote");
    if (!forms.length || !window.fetch) return;
    var metaEl = document.getElementById("rp-vote-meta");
    var meta = null;
    if (metaEl) {
      try { meta = JSON.parse(metaEl.textContent || "{}"); } catch (e) { meta = null; }
    }
    var week = (meta && meta.week) || "";
    var store = week ? voteStore(week) : null;
    var started = Date.now();
    var client = voteClient();
    function paint(data) {
      if (!data || !data.ok) return;
      var counts = data.counts || {};
      var mine = data.mine || [];
      if (store) mine.forEach(function (p) { store.add(p); });
      var saved = store ? store.list() : [];
      for (var i = 0; i < forms.length; i++) {
        var f = forms[i];
        var id = f.getAttribute("data-photo");
        var open = f.getAttribute("data-open") === "1";
        var count = Object.prototype.hasOwnProperty.call(counts, id) ? counts[id] : null;
        var voted = mine.indexOf(id) !== -1 || saved.indexOf(id) !== -1;
        if (count !== null || voted) applyVote(f, open && voted, typeof count === "number" ? count : undefined);
      }
      fillLeader(data, meta);
    }
    var body = { action: "tally", client: client };
    fetch("/api/photo-vote.php", {
      method: "POST",
      credentials: "same-origin",
      headers: { Accept: "application/json", "Content-Type": "application/json", "X-Requested-With": "XMLHttpRequest" },
      body: JSON.stringify(body)
    }).then(function (res) { return res.json(); }).then(paint).catch(function () {});

    for (var j = 0; j < forms.length; j++) {
      (function (form) {
        if (form.getAttribute("data-open") !== "1") return;
        if (store && store.list().indexOf(form.getAttribute("data-photo")) !== -1) {
          applyVote(form, true);
        }
        form.addEventListener("submit", function (event) {
          event.preventDefault();
          var btn = form.querySelector(".rp-vote__btn");
          if (!btn || btn.disabled) return;
          btn.disabled = true;
          fetch("/api/photo-vote.php", {
            method: "POST",
            credentials: "same-origin",
            headers: { Accept: "application/json", "Content-Type": "application/json", "X-Requested-With": "XMLHttpRequest" },
            body: JSON.stringify({
              action: "vote",
              photo: form.getAttribute("data-photo"),
              client: client,
              t: Date.now() - started,
              website: (form.querySelector("[name=website]") || {}).value || ""
            })
          })
            .then(function (res) { return res.json().then(function (d) { return d; }, function () { return { ok: false, error: "Something went wrong. Please try again." }; }); })
            .then(function (d) {
              if (d && d.ok) {
                if (store) store.add(form.getAttribute("data-photo"));
                paint(d);
                setStatus(form, d.already ? (d.message || "You already voted for this photo this week.") : (d.message || "Thanks for voting!"));
                return;
              }
              btn.disabled = false;
              setStatus(form, (d && d.error) || "Your vote could not be saved. Please try again.");
            })
            .catch(function () {
              btn.disabled = false;
              setStatus(form, "We couldn’t reach the server. Check your connection and try again.");
            });
        });
      })(forms[j]);
    }
  }
  function enhanceShare() {
    var native = document.querySelectorAll("[data-share-url]");
    for (var i = 0; i < native.length; i++) {
      (function (b) {
        if (!navigator.share) return;
        b.hidden = false;
        b.addEventListener("click", function () {
          navigator.share({ title: document.title, text: b.getAttribute("data-share-text"), url: b.getAttribute("data-share-url") }).catch(function () {});
        });
      })(native[i]);
    }
    var copies = document.querySelectorAll("[data-copy-url]");
    for (var j = 0; j < copies.length; j++) {
      (function (b) {
        b.addEventListener("click", function () {
          var u = b.getAttribute("data-copy-url");
          var msg = b.parentNode.querySelector(".rp-share__msg");
          function done() { if (msg) msg.textContent = "Link copied"; }
          if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(u).then(done, function () { window.prompt("Copy this link:", u); });
          else window.prompt("Copy this link:", u);
        });
      })(copies[j]);
    }
  }
  ready(function () {
    var forms = document.querySelectorAll(".rp-form");
    for (var i = 0; i < forms.length; i++) enhanceForm(forms[i]);
    enhanceShare();
    enhanceVotes();
  });
})();
