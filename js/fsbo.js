/* Fox Valley Daily Digest: For Sale By Owner (board, list-your-home form, help request, contact, manage). ES5. */
(function () {
  "use strict";
  var API = "/api/fsbo.php";
  var MAX_PHOTOS = 20, MAX_VIDEOS = 2;
  var MAX_PHOTO_BYTES = 25 * 1024 * 1024, MAX_VIDEO_BYTES = 100 * 1024 * 1024;
  var TOWNS = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };

  function ready(fn) { if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn); else fn(); }
  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function esc(s) { return String(s == null ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;"); }
  function num(n) { var v = Number(n); return (v % 1 === 0) ? String(v) : String(v); }
  function money(n) { return "$" + String(Math.round(Number(n))).replace(/\B(?=(\d{3})+(?!\d))/g, ","); }

  /* ------------------------------------------------------------ board */
  function safeUrl(u, re) { u = String(u || ""); return re.test(u) ? u : ""; }
  function cardHtml(it, base) {
    var photo = safeUrl(it.photo, /^\/images\/fsbo\/[0-9a-f]{12}\/\d+-t\.webp$/);
    var url = safeUrl(it.url, /^\/real-estate\/for-sale-by-owner\/listing\/\?ref=[0-9a-f]{12}$/);
    if (!photo || !url) return "";
    var bits = [];
    if (it.beds != null) bits.push(num(it.beds) + " bd");
    if (it.baths != null) bits.push(num(it.baths) + " ba");
    if (it.sqft) bits.push(String(it.sqft).replace(/\B(?=(\d{3})+(?!\d))/g, ",") + " sq ft");
    var extra = [];
    if (it.photos > 1) extra.push(it.photos + " photos");
    if (it.videos) extra.push(it.videos + (it.videos > 1 ? " videos" : " video"));
    return '<li class="fsbo-card-item">' +
      '<a class="fsbo-card-item__photo" href="' + esc(url) + '" tabindex="-1" aria-hidden="true"><img src="' + esc(photo) + '" alt="" width="480" height="360" loading="lazy">' +
      (extra.length ? '<span class="fsbo-card-item__count">' + esc(extra.join(" · ")) + '</span>' : "") + '</a>' +
      '<div class="fsbo-card-item__body"><p class="fsbo-card-item__town">' + esc(TOWNS[it.city] || "") + '</p>' +
      '<p class="fsbo-card-item__price">' + esc(it.price_label || money(it.price)) + '</p>' +
      '<h3 class="fsbo-card-item__title"><a href="' + esc(url) + '">' + esc(it.headline) + '</a></h3>' +
      (bits.length ? '<p class="fsbo-card-item__meta">' + esc(bits.join(" · ")) + '</p>' : "") +
      '<a class="fsbo-card-item__more" href="' + esc(url) + '">See Photos &amp; Details</a></div></li>';
  }
  function initBoard() {
    var boards = $all("[data-fsbo-board]");
    if (!boards.length) return;
    var xhr = new XMLHttpRequest();
    xhr.open("GET", "/data/fsbo.json?_=" + Date.now());
    xhr.onload = function () {
      var data;
      try { data = JSON.parse(xhr.responseText); } catch (e) { return; }
      var items = (data && data.items) || [];
      boards.forEach(function (b) {
        var limit = parseInt(b.getAttribute("data-limit") || "0", 10);
        var grid = $("[data-fsbo-grid]", b), empty = $("[data-fsbo-empty]", b), more = $("[data-fsbo-more]", b);
        var shown = limit ? items.slice(0, limit) : items;
        var html = shown.map(function (it) { return cardHtml(it); }).join("");
        if (!html) { if (grid) { grid.innerHTML = ""; grid.hidden = true; } if (empty) empty.hidden = false; if (more) more.hidden = true; return; }
        if (grid) { grid.innerHTML = html; grid.hidden = false; }
        if (empty) empty.hidden = true;
        if (more) more.hidden = !(limit && items.length > limit);
      });
    };
    xhr.send();
  }

  /* ------------------------------------------------------------ tokens + posting */
  var tokenCache = { value: "", at: 0 };
  function getToken(cb) {
    var age = Date.now() - tokenCache.at;
    if (tokenCache.value && age < 5400000) {
      var wait = Math.max(0, 5200 - age);
      return setTimeout(function () { cb(tokenCache.value); }, wait);
    }
    var x = new XMLHttpRequest();
    x.open("GET", API + "?action=token&_=" + Date.now());
    x.onload = function () {
      try { var j = JSON.parse(x.responseText); tokenCache = { value: j.token || "", at: Date.now() }; } catch (e) { tokenCache = { value: "", at: 0 }; }
      setTimeout(function () { cb(tokenCache.value); }, 5200);
    };
    x.onerror = function () { cb(""); };
    x.send();
  }
  function warmToken() { var x = new XMLHttpRequest(); x.open("GET", API + "?action=token&_=" + Date.now()); x.onload = function () { try { tokenCache = { value: JSON.parse(x.responseText).token || "", at: Date.now() }; } catch (e) {} }; x.send(); }

  function post(fd, onProgress, cb) {
    var x = new XMLHttpRequest();
    x.open("POST", API);
    x.setRequestHeader("Accept", "application/json");
    x.setRequestHeader("X-Requested-With", "XMLHttpRequest");
    if (onProgress && x.upload) x.upload.onprogress = function (e) { if (e.lengthComputable) onProgress(e.loaded / e.total); };
    x.onload = function () {
      var j = null;
      try { j = JSON.parse(x.responseText); } catch (e) {}
      if (!j) j = { ok: false, error: x.status >= 500 ? "The server had a problem. Please try again." : "Unexpected response. Please try again." };
      cb(j, x.status);
    };
    x.onerror = function () { cb({ ok: false, error: "Network problem. Please check your connection and try again." }, 0); };
    x.ontimeout = function () { cb({ ok: false, error: "That took too long. Please try again." }, 0); };
    x.timeout = 20 * 60 * 1000;
    x.send(fd);
  }

  function showErr(form, msg) {
    var el = $(".submit-error", form);
    if (!el) return;
    el.textContent = msg; el.hidden = !msg;
    if (msg) { try { el.scrollIntoView({ block: "center", behavior: "smooth" }); } catch (e) {} }
  }

  /* simple forms: help, contact, report */
  function initSimple() {
    $all("form[data-fsbo-form]").forEach(function (form) {
      var kind = form.getAttribute("data-fsbo-form");
      if (kind === "listing") return;
      if (kind === "help") warmToken();
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        if (kind !== "report" && form.checkValidity && !form.checkValidity()) { if (form.reportValidity) form.reportValidity(); return; }
        var btn = $("button[type=submit]", form);
        if (btn) btn.disabled = true;
        showErr(form, "");
        var send = function (token) {
          var fd = new FormData(form);
          if (kind !== "report") fd.set("form_token", token || (fd.get("form_token") || ""));
          post(fd, null, function (j) {
            if (btn) btn.disabled = false;
            if (!j.ok) { if (kind === "report") { var r = $(".fsbo-report__msg", form); if (r) r.textContent = j.error || "Could not send."; } else showErr(form, j.error || "Could not send."); return; }
            if (kind === "report") { var m = $(".fsbo-report__msg", form); if (m) m.textContent = j.message; if (btn) btn.hidden = true; return; }
            var thanks = form.parentNode.querySelector("[data-fsbo-thanks]");
            if (thanks) { thanks.textContent = j.message; thanks.hidden = false; thanks.focus(); }
            form.hidden = true;
          });
        };
        if (kind === "contact") { var t = $("input[name=form_token]", form); getTokenWith(t ? t.value : "", send); }
        else if (kind === "report") send("");
        else getToken(send);
      });
    });
    $all("[data-fsbo-manage]").forEach(function (b) {
      b.addEventListener("click", function () {
        var wrap = $("[data-fsbo-key]");
        var msg = $("[data-fsbo-manage-msg]");
        var c = b.getAttribute("data-confirm");
        if (c && !window.confirm(c)) return;
        var fd = new FormData();
        fd.set("action", "manage"); fd.set("key", wrap.getAttribute("data-fsbo-key")); fd.set("do", b.getAttribute("data-fsbo-manage"));
        $all("[data-fsbo-manage]").forEach(function (x) { x.disabled = true; });
        post(fd, null, function (j) {
          if (msg) { msg.textContent = j.message || j.error || ""; msg.focus(); }
          if (j.ok) setTimeout(function () { window.location.reload(); }, 1400);
          else $all("[data-fsbo-manage]").forEach(function (x) { x.disabled = false; });
        });
      });
    });
  }
  function getTokenWith(initial, cb) {
    // contact form: token was rendered with the page; make sure it is at least 5 s old
    var m = /^(\d+)\./.exec(initial || "");
    var age = m ? Date.now() - parseInt(m[1], 10) * 1000 : 0;
    if (initial && age < 7000 * 1000 && age > -60000) return setTimeout(function () { cb(initial); }, Math.max(0, 5500 - age));
    getToken(cb);
  }

  /* gallery */
  function initGallery() {
    var main = $("#fsbo-main");
    if (!main) return;
    $all("[data-fsbo-thumb]").forEach(function (a) {
      a.addEventListener("click", function (e) {
        e.preventDefault();
        main.src = a.getAttribute("href");
        main.setAttribute("width", a.getAttribute("data-w")); main.setAttribute("height", a.getAttribute("data-h"));
        main.alt = a.getAttribute("data-alt") || "";
        $all("[data-fsbo-thumb]").forEach(function (o) { o.removeAttribute("aria-current"); });
        a.setAttribute("aria-current", "true");
      });
    });
  }

  /* ------------------------------------------------------------ listing form */
  function resizeImage(file, cb) {
    var type = (file.type || "").toLowerCase();
    var canDecode = /^image\/(jpeg|png|webp)$/.test(type) || /\.(jpe?g|png|webp)$/i.test(file.name);
    if (!canDecode && !/heic|heif/i.test(type + file.name)) return cb(file);
    var url = (window.URL || window.webkitURL).createObjectURL(file);
    var img = new Image();
    img.onload = function () {
      try {
        var w = img.naturalWidth, h = img.naturalHeight, edge = 2000;
        if (!w || !h) throw new Error("size");
        if (Math.max(w, h) <= edge && file.size < 2.5 * 1024 * 1024 && /jpeg|jpg/i.test(type)) { (window.URL || window.webkitURL).revokeObjectURL(url); return cb(file); }
        var s = Math.min(1, edge / Math.max(w, h));
        var c = document.createElement("canvas");
        c.width = Math.max(1, Math.round(w * s)); c.height = Math.max(1, Math.round(h * s));
        var ctx = c.getContext("2d");
        ctx.fillStyle = "#fff"; ctx.fillRect(0, 0, c.width, c.height);
        ctx.drawImage(img, 0, 0, c.width, c.height);
        (window.URL || window.webkitURL).revokeObjectURL(url);
        if (c.toBlob) c.toBlob(function (b) { cb(b && b.size ? b : file, true); }, "image/jpeg", 0.86);
        else cb(file);
      } catch (e) { (window.URL || window.webkitURL).revokeObjectURL(url); cb(file); }
    };
    img.onerror = function () { (window.URL || window.webkitURL).revokeObjectURL(url); cb(file); };
    img.src = url;
  }

  function initListingForm() {
    var form = $("#fsbo-form");
    if (!form) return;
    warmToken();
    var photoIn = $("#fsbo-photos"), videoIn = $("#fsbo-videos"), list = $("#fsbo-files"), note = $("#fsbo-file-note");
    var typeSel = $("#fsbo-type"), bedsWrap = $all("[data-fsbo-res]", form);
    var contactSel = $all("input[name=contact_mode]", form), phone = $("#fsbo-phone");
    var items = []; // {file, kind, li, done, name}
    var state = { key: "", ref: "", busy: false };

    function syncType() {
      var res = typeSel && typeSel.value !== "land";
      bedsWrap.forEach(function (w) { w.hidden = !res; var i = $("input", w); if (i) i.required = !!res; });
    }
    if (typeSel) { typeSel.addEventListener("change", syncType); syncType(); }
    function syncContact() {
      var mode = "form";
      contactSel.forEach(function (r) { if (r.checked) mode = r.value; });
      if (phone) phone.required = (mode === "phone");
    }
    contactSel.forEach(function (r) { r.addEventListener("change", syncContact); }); syncContact();

    var desc = $("#fsbo-desc"), count = $("#fsbo-desc-count");
    if (desc && count) { var upd = function () { count.textContent = String(desc.value.length); }; desc.addEventListener("input", upd); upd(); }

    function counts() { var p = 0, v = 0; items.forEach(function (i) { if (i.kind === "photo") p++; else v++; }); return { p: p, v: v }; }
    function updateNote() { var c = counts(); if (note) note.textContent = c.p + " of " + MAX_PHOTOS + " photos · " + c.v + " of " + MAX_VIDEOS + " videos"; }

    function addFiles(files, kind) {
      var msgs = [];
      Array.prototype.forEach.call(files, function (f) {
        var c = counts();
        if (kind === "photo") {
          if (c.p >= MAX_PHOTOS) { msgs.push("You can add up to " + MAX_PHOTOS + " photos."); return; }
          if (f.size > MAX_PHOTO_BYTES) { msgs.push("“" + f.name + "” is over 25 MB."); return; }
          if (!/^image\//.test(f.type) && !/\.(jpe?g|png|webp|heic|heif)$/i.test(f.name)) { msgs.push("“" + f.name + "” isn’t a JPEG, PNG, WebP, or HEIC photo."); return; }
        } else {
          if (c.v >= MAX_VIDEOS) { msgs.push("You can add up to " + MAX_VIDEOS + " videos."); return; }
          if (f.size > MAX_VIDEO_BYTES) { msgs.push("“" + f.name + "” is over 100 MB. Try a shorter clip or a lower quality setting."); return; }
          if (!/^video\//.test(f.type) && !/\.(mp4|mov|m4v|webm)$/i.test(f.name)) { msgs.push("“" + f.name + "” isn’t an MP4, MOV, or WebM video."); return; }
        }
        var li = document.createElement("li");
        var it = { file: f, kind: kind, li: li, done: false };
        if (kind === "photo" && /^image\/(jpeg|png|webp)$/i.test(f.type)) {
          var im = document.createElement("img"); im.alt = ""; im.src = (window.URL || window.webkitURL).createObjectURL(f); li.appendChild(im);
        } else { var d = document.createElement("span"); d.className = "fsbo-files__vid"; d.textContent = kind === "photo" ? "Photo" : "Video"; li.appendChild(d); }
        li.insertAdjacentHTML("beforeend", '<span class="fsbo-files__name">' + esc(f.name) + '</span><span class="fsbo-files__state">Ready</span>');
        var rm = document.createElement("button"); rm.type = "button"; rm.className = "fsbo-files__rm"; rm.setAttribute("aria-label", "Remove " + f.name); rm.textContent = "×";
        rm.addEventListener("click", function () { if (state.busy || it.done) return; items.splice(items.indexOf(it), 1); li.parentNode.removeChild(li); updateNote(); });
        li.appendChild(rm);
        list.appendChild(li); items.push(it);
      });
      updateNote();
      showErr(form, msgs.join(" "));
    }
    if (photoIn) photoIn.addEventListener("change", function () { addFiles(photoIn.files, "photo"); photoIn.value = ""; });
    if (videoIn) videoIn.addEventListener("change", function () { addFiles(videoIn.files, "video"); videoIn.value = ""; });
    updateNote();

    function setState(it, text, cls) { var s = $(".fsbo-files__state", it.li); if (s) s.textContent = text; it.li.className = cls || ""; }
    var prog = $("#fsbo-progress"), bar = prog ? $("progress", prog) : null, plabel = prog ? $("span", prog) : null;
    function progress(label, frac) { if (!prog) return; prog.hidden = false; if (plabel) plabel.textContent = label; if (bar) { if (frac == null) bar.removeAttribute("value"); else bar.value = frac; } }

    function fail(msg) {
      state.busy = false;
      var b = $("button[type=submit]", form); if (b) { b.disabled = false; b.textContent = state.key ? "Try The Uploads Again" : "Submit My Listing"; }
      if (prog) prog.hidden = true;
      showErr(form, msg);
    }

    function uploadNext(idx) {
      var todo = items.filter(function (i) { return !i.done; });
      if (!todo.length) return finish();
      var it = todo[0], n = items.indexOf(it) + 1, total = items.length;
      setState(it, "Preparing…", "");
      var go = function (blob) {
        var fd = new FormData();
        fd.set("action", "upload"); fd.set("key", state.key); fd.set("kind", it.kind);
        fd.append("file", blob, it.file.name);
        setState(it, "Uploading…", "");
        progress("Uploading file " + n + " of " + total + "…", 0);
        post(fd, function (f) { progress("Uploading file " + n + " of " + total + "… " + Math.round(f * 100) + "%", f); }, function (j) {
          if (!j.ok) { setState(it, j.error || "Failed", "is-error"); return fail("“" + it.file.name + "”: " + (j.error || "upload failed") + " Remove it or try again, then press the button once more."); }
          it.done = true; setState(it, "Uploaded", "is-done"); uploadNext();
        });
      };
      if (it.kind === "photo") resizeImage(it.file, go); else go(it.file);
    }

    function finish() {
      progress("Finishing up…", null);
      var fd = new FormData(); fd.set("action", "finish"); fd.set("key", state.key);
      post(fd, null, function (j) {
        if (!j.ok) return fail(j.error || "Could not finish your listing.");
        showConfirmation(j);
      });
    }

    function showConfirmation(j) {
      var box = $("#fsbo-confirm");
      try { window.localStorage.setItem("fsbo-manage-" + j.ref, j.manage_url); } catch (e) {}
      if (box) {
        $("[data-fsbo-confirm-msg]", box).textContent = j.message;
        var a = $("[data-fsbo-manage-url]", box); a.textContent = j.manage_url; a.setAttribute("data-url", j.manage_url);
        var open = $("[data-fsbo-manage-open]", box); open.href = j.manage_url;
        box.hidden = false; form.hidden = true;
        var t = $("#fsbo-confirm-title"); if (t) t.focus();
        try { box.scrollIntoView({ block: "start", behavior: "smooth" }); } catch (e) {}
        var cp = $("[data-fsbo-copy]", box);
        if (cp) cp.addEventListener("click", function () {
          var done = function () { cp.textContent = "Copied!"; };
          if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(j.manage_url).then(done, function () { selectNode(a); });
          else selectNode(a);
        });
      }
    }
    function selectNode(n) { try { var r = document.createRange(); r.selectNodeContents(n); var s = window.getSelection(); s.removeAllRanges(); s.addRange(r); } catch (e) {} }

    form.addEventListener("submit", function (e) {
      e.preventDefault();
      if (state.busy) return;
      showErr(form, "");
      if (form.checkValidity && !form.checkValidity()) { if (form.reportValidity) form.reportValidity(); return; }
      if (counts().p < 1) { showErr(form, "Please add at least one photo."); return; }
      state.busy = true;
      var btn = $("button[type=submit]", form); if (btn) { btn.disabled = true; btn.textContent = "Sending…"; }
      if (state.key) return uploadNext();
      progress("Saving your listing details…", null);
      getToken(function (token) {
        var fd = new FormData(form);
        fd.set("action", "create"); fd.set("form_token", token);
        post(fd, null, function (j) {
          if (!j.ok) return fail(j.error || "Could not save your listing.");
          state.key = j.key; state.ref = j.ref;
          $all("input, select, textarea", form).forEach(function (f) { if (f.type !== "file" && f.type !== "submit") { f.readOnly = true; if (f.tagName === "SELECT" || f.type === "checkbox" || f.type === "radio") f.disabled = false; } });
          uploadNext();
        });
      });
    });
  }

  ready(function () { initBoard(); initSimple(); initGallery(); initListingForm(); });
})();
