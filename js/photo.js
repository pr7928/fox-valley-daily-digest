/* Fox Valley Daily Digest — Reader Photo submit form and share buttons (progressive enhancement).
   The form works without this file: POST to /api/photo.php, then /photo/?sent=1#thanks.
   Picture of the Week voting is retired; #potw redirects to /photos/#contest. */
(function () {
  var MAX = 10 * 1024 * 1024;
  // Retired Picture of the Week (#potw and old newsletter campaign) → Photo of the Month.
  if (location.hash === "#potw" || /(?:^|[?&])utm_campaign=picture-of-the-week(?:&|$)/.test(location.search)) {
    location.replace("/photos/#contest");
    return;
  }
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
  });
})();
