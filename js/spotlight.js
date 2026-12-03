(function () {
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  ready(function () {
    var form = document.getElementById("spl-form");
    if (!form) return;
    var thanks = document.querySelector(".spl-thanks");
    var err = form.querySelector(".spl-form__error");
    var why = form.querySelector("[name='why']");
    var count = form.querySelector("[data-why-count]");
    var started = form.querySelector("[name='started']");
    if (started) started.value = String(Date.now());
    if (why && count) {
      var upd = function () { count.textContent = String((why.value || "").length); };
      why.addEventListener("input", upd);
      upd();
    }
    function showError(text, field) {
      err.hidden = false;
      err.textContent = text;
      if (field && field.focus) field.focus();
      else err.scrollIntoView({ block: "center" });
    }

    /* ---- optional photo / short video vignette ---- */
    var PHOTO_MAX = 10 * 1024 * 1024;
    var VIDEO_MAX = 60 * 1024 * 1024;
    var VIDEO_SECONDS = 30;
    var VIDEO_TOLERANCE = 0.05;
    var photoIn = form.querySelector("[data-spl-photo]");
    var videoIn = form.querySelector("[data-spl-video]");
    var photoPrev = form.querySelector("[data-spl-photo-preview]");
    var videoPrev = form.querySelector("[data-spl-video-preview]");
    var progress = form.querySelector("[data-spl-progress]");
    var urls = { photo: null, video: null };
    function revoke(kind) {
      if (urls[kind] && window.URL) { URL.revokeObjectURL(urls[kind]); urls[kind] = null; }
    }
    function fmtMB(n) { return (n / 1048576 >= 10 ? Math.round(n / 1048576) : Math.round(n / 104857.6) / 10) + " MB"; }
    function isPhoto(f) { return /^image\/(jpeg|png|webp|heic|heif)$/i.test(f.type || "") || /\.(jpe?g|png|webp|heic|heif)$/i.test(f.name || ""); }
    function isVideo(f) { return /^video\/(mp4|quicktime|webm|x-m4v)$/i.test(f.type || "") || /\.(mp4|m4v|mov|webm)$/i.test(f.name || ""); }
    function clearPhoto() {
      if (photoIn) photoIn.value = "";
      resetPhoto();
    }
    function resetPhoto() {
      revoke("photo");
      if (photoPrev) {
        photoPrev.hidden = true;
        var im = photoPrev.querySelector("img");
        if (im) { im.removeAttribute("src"); im.hidden = true; }
        var nm = photoPrev.querySelector("[data-spl-name]");
        if (nm) nm.textContent = "";
      }
    }
    function clearVideo() {
      if (videoIn) videoIn.value = "";
      resetVideo();
    }
    function resetVideo() {
      revoke("video");
      if (videoPrev) {
        videoPrev.hidden = true;
        var v = videoPrev.querySelector("video");
        if (v) { v.onerror = null; v.onloadedmetadata = null; v.pause(); v.removeAttribute("src"); v.load(); v.hidden = true; }
        var nm = videoPrev.querySelector("[data-spl-name]");
        if (nm) nm.textContent = "";
      }
    }
    if (photoIn) {
      photoIn.addEventListener("change", function () {
        err.hidden = true;
        resetPhoto();
        var f = photoIn.files && photoIn.files[0];
        if (!f) return;
        if (f.size > PHOTO_MAX) { showError("That photo is " + fmtMB(f.size) + ". Please choose one under 10 MB.", photoIn); photoIn.value = ""; return; }
        if (!isPhoto(f)) { showError("That file isn\u2019t a photo we can use. Please choose a JPEG, PNG, WebP or HEIC image.", photoIn); photoIn.value = ""; return; }
        var im = photoPrev.querySelector("img");
        var nm = photoPrev.querySelector("[data-spl-name]");
        if (window.URL && im) {
          urls.photo = URL.createObjectURL(f);
          im.onerror = function () { im.hidden = true; };
          im.onload = function () { im.hidden = false; };
          im.src = urls.photo;
        }
        if (nm) nm.textContent = f.name + " \u00b7 " + fmtMB(f.size);
        photoPrev.hidden = false;
      });
      var pc = form.querySelector("[data-spl-photo-clear]");
      if (pc) pc.addEventListener("click", function () { clearPhoto(); photoIn.focus(); });
    }
    if (videoIn) {
      videoIn.addEventListener("change", function () {
        err.hidden = true;
        resetVideo();
        var f = videoIn.files && videoIn.files[0];
        if (!f) return;
        if (f.size > VIDEO_MAX) { showError("That video is " + fmtMB(f.size) + ". Please choose one under 60 MB (30 seconds or shorter).", videoIn); videoIn.value = ""; return; }
        if (!isVideo(f)) { showError("That file isn\u2019t a video we can use. Please choose an MP4, MOV or WebM video.", videoIn); videoIn.value = ""; return; }
        var v = videoPrev.querySelector("video");
        var nm = videoPrev.querySelector("[data-spl-name]");
        var note = " \u00b7 " + fmtMB(f.size);
        if (nm) nm.textContent = f.name + note;
        videoPrev.hidden = false;
        if (window.URL && v) {
          urls.video = URL.createObjectURL(f);
          v.onloadedmetadata = function () {
            v.hidden = false;
            if (isFinite(v.duration) && v.duration > VIDEO_SECONDS + VIDEO_TOLERANCE) {
              showError("That video is " + (Math.round(v.duration * 10) / 10) + " seconds long. Videos must be 30 seconds or shorter. Please trim it and try again.", videoIn);
              clearVideo();
              return;
            }
            if (nm && isFinite(v.duration)) nm.textContent = f.name + " \u00b7 " + Math.round(v.duration) + " sec" + note;
          };
          v.onerror = function () {
            v.hidden = true;
            if (nm) nm.textContent = f.name + note + " \u00b7 Preview isn\u2019t available in this browser, but it will still upload.";
          };
          v.src = urls.video;
        }
      });
      var vc = form.querySelector("[data-spl-video-clear]");
      if (vc) vc.addEventListener("click", function () { clearVideo(); videoIn.focus(); });
    }
    function setProgress(text, pct) {
      if (!progress) return;
      progress.hidden = !text;
      var t = progress.querySelector("[data-spl-progress-text]");
      var b = progress.querySelector("[data-spl-progress-bar]");
      if (t) t.textContent = text || "";
      if (b) b.style.width = (pct == null ? 0 : pct) + "%";
    }
    function hasMedia() {
      return !!((photoIn && photoIn.files && photoIn.files[0]) || (videoIn && videoIn.files && videoIn.files[0]));
    }
    function send(btn, prev) {
      var fd = new FormData(form);
      var big = hasMedia();
      var xhr = new XMLHttpRequest();
      xhr.open("POST", form.getAttribute("action") || "/api/spotlight.php");
      xhr.setRequestHeader("Accept", "application/json");
      xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
      xhr.withCredentials = true;
      xhr.timeout = big ? 15 * 60 * 1000 : 60 * 1000;
      function finish() { btn.disabled = false; btn.textContent = prev; setProgress("", 0); }
      xhr.upload.onprogress = function (e) {
        if (!big || !e.lengthComputable) return;
        var pct = Math.round(e.loaded / e.total * 100);
        setProgress(pct >= 100 ? "Upload complete. Checking your files\u2026" : "Uploading\u2026 " + pct + "%", pct);
        btn.textContent = pct >= 100 ? "Checking\u2026" : "Uploading " + pct + "%";
      };
      xhr.onload = function () {
        var data = {};
        try { data = JSON.parse(xhr.responseText) || {}; } catch (e) { data = {}; }
        finish();
        if (!(xhr.status >= 200 && xhr.status < 300 && data.ok)) {
          showError(data.message || (xhr.status === 413 ? "That upload is too large. Photos can be up to 10 MB and videos up to 60 MB." : "Something went wrong. Please try again."));
          return;
        }
        form.hidden = true;
        thanks.hidden = false;
        var msg = thanks.querySelector("[data-thanks-message]");
        if (msg && data.message) msg.textContent = data.message;
        thanks.focus();
        thanks.scrollIntoView({ block: "center" });
      };
      xhr.onerror = xhr.ontimeout = function () {
        finish();
        if (big) { showError("The upload didn\u2019t finish. Please check your connection and try again, or send your nomination without the video."); return; }
        form.submit();
      };
      if (big) setProgress("Uploading\u2026 0%", 0);
      xhr.send(fd);
    }
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      err.hidden = true;
      var biz = form.querySelector("[name='business_name']");
      var town = form.querySelector("[name='town']");
      var email = form.querySelector("[name='nominator_email']");
      if (!biz.value.trim() || biz.value.trim().length < 2) { showError("Please enter the business name.", biz); return; }
      if (!town.value) { showError("Please choose a town.", town); return; }
      var len = why.value.trim().length;
      if (len < 20) { showError("Please tell us a little more, at least 20 characters, about why they should be featured.", why); return; }
      if (len > 600) { showError("Please keep your reason to 600 characters or fewer.", why); return; }
      if (email && email.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        showError("Please enter a valid email address, or leave it blank.", email); return;
      }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      send(btn, prev);
    });
    var again = document.querySelector(".spl-again");
    if (again) again.addEventListener("click", function (e) {
      e.preventDefault();
      form.reset();
      clearPhoto();
      clearVideo();
      setProgress("", 0);
      if (started) started.value = String(Date.now());
      if (count) count.textContent = "0";
      thanks.hidden = true;
      form.hidden = false;
      form.querySelector("[name='business_name']").focus();
    });
  });
})();

(function () {
  /* Reader Photos and Video Vignettes: renders the screened list from /api/spotlight.php?media=1. */
  var URL_OK = /^\/images\/spotlight-media\/\d+-[0-9a-f]{8}(?:-thumb|-poster)?\.(?:jpg|mp4)$/;
  function esc(v) {
    return String(v == null ? "" : v).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function ratio(w, h, dflt) {
    w = +w; h = +h;
    return w > 0 && h > 0 ? w + " / " + h : dflt;
  }
  function card(it) {
    var media = "";
    var cap = it.caption ? '<figcaption class="spl-mcard__cap">' + esc(it.caption) + "</figcaption>" : "";
    if (it.kind === "video") {
      if (!URL_OK.test(it.src || "")) return "";
      var poster = URL_OK.test(it.poster || "") ? ' poster="' + esc(it.poster) + '"' : "";
      var dur = it.duration ? Math.floor(it.duration / 60) + ":" + ("0" + (it.duration % 60)).slice(-2) : "";
      media = '<div class="spl-mcard__media spl-mcard__media--video" style="aspect-ratio:' + esc(ratio(it.w, it.h, "16 / 9")) + '">' +
        '<video controls playsinline preload="metadata"' + poster + ' aria-label="' + esc(it.alt) + '" data-src="' + esc(it.src) + '"></video></div>';
      if (dur) cap += '<p class="spl-mcard__len">Video \u00b7 ' + dur + "</p>";
    } else {
      var th = URL_OK.test(it.thumb || "") ? it.thumb : it.src;
      if (!URL_OK.test(th || "")) return "";
      var full = URL_OK.test(it.src || "") ? it.src : th;
      var dims = it.w > 0 && it.h > 0 ? ' width="' + (+it.w) + '" height="' + (+it.h) + '"' : "";
      media = '<a class="spl-mcard__media spl-mcard__media--photo" href="' + esc(full) + '" target="_blank" rel="noopener noreferrer">' +
        '<img src="' + esc(th) + '"' + dims + ' loading="lazy" decoding="async" alt="' + esc(it.alt) + '">' +
        '<span class="visually-hidden"> (opens full size in a new tab)</span></a>';
    }
    var credit = it.credit ? '<span class="spl-mcard__by">Shared by ' + esc(it.credit) + "</span>" : "";
    var town = /^[a-z-]+$/.test(it.town || "") ? it.town : "";
    return '<article class="spl-mcard spl-mcard--' + (it.kind === "video" ? "video" : "photo") + '" data-id="' + (+it.id) + '">' +
      "<figure class=\"spl-mcard__fig\">" + media + cap + "</figure>" +
      '<div class="spl-mcard__body"><p class="spl-mcard__biz">' + esc(it.business) + "</p>" +
      '<p class="spl-mcard__meta"><span class="spl-town spl-town--' + town + '">' + esc(it.town_label || "") + "</span>" + credit + "</p></div></article>";
  }
  function lazyVideos(root) {
    var vids = root.querySelectorAll("video[data-src]");
    function load(v) {
      var src = v.getAttribute("data-src");
      if (!src) return;
      v.removeAttribute("data-src");
      var s = document.createElement("source");
      s.src = src;
      s.type = "video/mp4";
      v.appendChild(s);
      v.load();
    }
    if (!("IntersectionObserver" in window)) { Array.prototype.forEach.call(vids, load); return; }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (e) {
        if (e.isIntersecting) { io.unobserve(e.target); load(e.target); }
      });
    }, { rootMargin: "300px 0px" });
    Array.prototype.forEach.call(vids, function (v) { io.observe(v); });
  }
  var lastSig = "";
  function render(grid, empty, items) {
    var sig = items.map(function (i) { return i.id + ":" + i.src; }).join("|");
    if (sig === lastSig) return;
    lastSig = sig;
    var html = items.map(card).join("");
    grid.innerHTML = html;
    var any = html !== "";
    grid.hidden = !any;
    if (empty) empty.hidden = any;
    if (any) lazyVideos(grid);
  }
  ready(function () {
    var grid = document.querySelector("[data-spl-readers]");
    if (!grid) return;
    var empty = document.querySelector("[data-spl-readers-empty]");
    function load() {
      fetch("/api/spotlight.php?media=1&t=" + Math.floor(Date.now() / 60000), { credentials: "same-origin", headers: { Accept: "application/json" } })
        .then(function (r) { return r.ok ? r.json() : { items: [] }; })
        .then(function (d) { render(grid, empty, (d && d.items) || []); })
        .catch(function () { /* keep what is showing */ });
    }
    load();
    setInterval(function () { if (!document.hidden) load(); }, 5 * 60 * 1000);
  });
})();
