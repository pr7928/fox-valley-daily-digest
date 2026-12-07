/* Meet a Local Business Owner: form handling (no smooth scroll, ES5). Posts the form with fetch and shows the thank-you in place.
   Checks the photo (8 MB) and the optional video (60 MB, about 3 minutes, 1080p) in the browser; the server checks again. */
(function () {
  "use strict";
  var MAX_VIDEO_SECONDS = 200;
  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function setError(form, msg) {
    var e = $(".nb-form__error", form);
    if (!e) return;
    e.textContent = msg || ""; e.hidden = !msg;
    if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center" });
  }
  function checkVideo(file, done) {
    if (!file) return done(null);
    var url = window.URL && URL.createObjectURL ? URL.createObjectURL(file) : "";
    if (!url) return done(null);
    var v = document.createElement("video"), finished = false;
    function end(msg) { if (finished) return; finished = true; try { URL.revokeObjectURL(url); } catch (e) {} done(msg); }
    v.preload = "metadata"; v.muted = true;
    v.onloadedmetadata = function () {
      if (v.duration && isFinite(v.duration) && v.duration > MAX_VIDEO_SECONDS) end("Videos can be up to about 3 minutes. Please trim it, or send a YouTube link instead.");
      else if (Math.max(v.videoWidth, v.videoHeight) > 1920 || Math.min(v.videoWidth, v.videoHeight) > 1088) end("Videos must be 1080p or smaller. Please choose a lower-resolution clip, or send a YouTube link.");
      else end(null);
    };
    v.onerror = function () { end(null); };
    setTimeout(function () { end(null); }, 4000);
    v.src = url;
  }
  function init() {
    $$("[data-bq-form]").forEach(function (form) {
      var kind = form.getAttribute("data-bq-form");
      var started = $('input[name="started"]', form);
      if (started) started.value = String(Date.now());
      function send() {
        setError(form, "");
        var btn = $(".nb-submit", form);
        if (btn) btn.disabled = true;
        fetch(form.getAttribute("action"), { method: "POST", body: new FormData(form), credentials: "same-origin",
          headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
          .then(function (r) { return r.json().catch(function () { return {}; }); })
          .then(function (d) {
            if (btn) btn.disabled = false;
            if (!d || !d.ok) { setError(form, (d && (d.message || d.error)) || "That could not be saved. Please try again."); return; }
            var box = $('[data-bq-thanks="' + kind + '"]');
            $("[data-bq-thanks-msg]", box).textContent = d.message || "Thank you!";
            var pk = $('input[name="pk"]', form), pkv = pk ? pk.value : "";
            form.reset();
            if (pk) pk.value = pkv;
            form.hidden = true;
            box.hidden = false; if (box.focus) box.focus();
            if (started) started.value = String(Date.now());
          })
          .catch(function () { if (btn) btn.disabled = false; setError(form, "We could not reach the site. Please check your connection and try again."); });
      }
      form.addEventListener("submit", function (e) {
        if (!window.fetch || !window.FormData) return;
        e.preventDefault();
        if (!form.checkValidity()) { setError(form, "Please fill in each required field and tick the boxes at the bottom."); if (form.reportValidity) form.reportValidity(); return; }
        var pf = $("[data-bq-photo]", form), pfile = pf && pf.files && pf.files[0];
        var vf = $("[data-bq-video]", form), file = vf && vf.files && vf.files[0];
        var link = $('input[name="video_link"]', form);
        if (pfile && pfile.size > 8 * 1024 * 1024) { setError(form, "That photo is larger than 8 MB. Please choose a smaller one, or leave the photo out."); return; }
        if (file && file.size > 60 * 1024 * 1024) { setError(form, "That video is larger than 60 MB. Please send a YouTube link instead, or trim the video."); return; }
        if (file && link && link.value.replace(/\s+/g, "") !== "") { setError(form, "Please send either a YouTube link or a video file, not both."); return; }
        checkVideo(file, function (msg) { if (msg) { setError(form, msg); return; } send(); });
      });
      var back = $('[data-bq-thanks="' + kind + '"] a');
      if (back) back.addEventListener("click", function () { form.hidden = false; $('[data-bq-thanks="' + kind + '"]').hidden = true; });
    });
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
