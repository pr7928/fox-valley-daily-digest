/* Newsletters page + Manage page. ES5 for older iOS Safari. Talks to /api/newsletters.php only.
   Nothing here changes anyone's subscription directly: the server verifies the email first. */
(function () {
  "use strict";
  var API = "/api/newsletters.php";

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  function post(data, cb) {
    var body = [];
    Object.keys(data).forEach(function (k) {
      var v = data[k];
      if (v instanceof Array) { v.forEach(function (x) { body.push(encodeURIComponent(k + "[]") + "=" + encodeURIComponent(x)); }); }
      else { body.push(encodeURIComponent(k) + "=" + encodeURIComponent(v)); }
    });
    var x = new XMLHttpRequest();
    x.open("POST", API, true);
    x.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
    x.setRequestHeader("X-Requested-With", "XMLHttpRequest");
    x.setRequestHeader("Accept", "application/json");
    x.onreadystatechange = function () {
      if (x.readyState !== 4) return;
      var j = null;
      try { j = JSON.parse(x.responseText); } catch (e) { j = null; }
      cb(j || { ok: false, message: "We could not reach the server. Please try again." }, x.status);
    };
    x.onerror = function () { cb({ ok: false, message: "We could not reach the server. Please try again." }, 0); };
    x.send(body.join("&"));
  }

  function say(form, text, ok) {
    var m = $("[data-nl-msg]", form);
    if (!m) return;
    m.textContent = text || "";
    m.className = "nl-msg" + (text ? (ok ? " is-ok" : " is-error") : "");
  }
  function busy(form, on) {
    $all("button", form).forEach(function (b) { b.disabled = on; });
  }
  function emailOk(v) { return /^[^\s@,;<>]+@[^\s@,;<>]+\.[^\s@,;<>]+$/.test(v) && v.length <= 254; }

  function wireSignup(form) {
    var kind = form.getAttribute("data-nl-form");
    form.addEventListener("submit", function (e) {
      e.preventDefault();
      var email = (form.elements.email.value || "").replace(/^\s+|\s+$/g, "");
      if (!emailOk(email)) { say(form, "Please enter a valid email address.", false); form.elements.email.focus(); return; }
      var data = { action: form.elements.action.value, email: email, website: form.elements.website ? form.elements.website.value : "" };
      if (kind === "subscribe") {
        var picked = $all('input[name="newsletters[]"]:checked', form).map(function (i) { return i.value; });
        if (!picked.length) { say(form, "Please pick at least one newsletter.", false); return; }
        data.newsletters = picked;
        data.legal_agree = "1";
      }
      say(form, "Working on it…", true);
      busy(form, true);
      post(data, function (j) {
        busy(form, false);
        say(form, j.message || (j.ok ? "Done." : "Something went wrong."), !!j.ok);
        if (j.ok && form.elements.email) form.elements.email.value = "";
      });
    });
  }

  function renderItems(box, items) {
    box.innerHTML = "";
    items.forEach(function (it) {
      var lab = document.createElement("label");
      lab.className = "nl-item" + (it.requested ? " nl-item--new" : "");
      var id = "nlm-" + it.id;
      lab.setAttribute("for", id);
      var inp = document.createElement("input");
      inp.type = "checkbox"; inp.className = "nl-item__box"; inp.id = id; inp.name = "newsletters[]"; inp.value = it.id;
      inp.checked = !!it.checked;
      var body = document.createElement("span"); body.className = "nl-item__body";
      var top = document.createElement("span"); top.className = "nl-item__top";
      var nm = document.createElement("span"); nm.className = "nl-item__name"; nm.textContent = it.name;
      var wh = document.createElement("span"); wh.className = "nl-item__when"; wh.textContent = it.schedule;
      top.appendChild(nm); top.appendChild(wh);
      if (it.requested) { var fl = document.createElement("span"); fl.className = "nl-item__flag"; fl.textContent = "You Asked For This"; nm.appendChild(fl); }
      var ds = document.createElement("span"); ds.className = "nl-item__desc"; ds.textContent = it.description;
      body.appendChild(top); body.appendChild(ds);
      lab.appendChild(inp); lab.appendChild(body);
      box.appendChild(lab);
    });
  }

  function wireManage(form) {
    var intro = $("[data-nl-manage-intro]");
    var who = $("[data-nl-who]", form);
    var box = $("[data-nl-items]", form);
    var token = "";
    try { token = window.sessionStorage.getItem("fvNlToken") || ""; } catch (e) {}
    if (!token) {
      var m = /[?&]t=([a-f0-9]{64})/.exec(window.location.search);
      token = m ? m[1] : "";
      try { if (token && window.history && history.replaceState) history.replaceState(null, "", window.location.pathname); } catch (e2) {}
    }
    if (!token) {
      intro.innerHTML = 'This page needs the private link from your email. <a href="../#manage">Get a new link</a>.';
      return;
    }
    post({ action: "load", token: token }, function (j) {
      if (!j.ok) {
        intro.innerHTML = "";
        intro.appendChild(document.createTextNode((j.message || "This link is not valid.") + " "));
        var a = document.createElement("a"); a.href = "../#manage"; a.textContent = "Get a new link"; intro.appendChild(a);
        return;
      }
      intro.textContent = "Choose what you want to receive, then save.";
      who.textContent = "Choices for " + j.email + (j.status === "unsubscribed" ? " (currently unsubscribed from everything)" : "");
      renderItems(box, j.items || []);
      form.hidden = false;
    });
    function save(all) {
      var picked = $all('input[name="newsletters[]"]:checked', form).map(function (i) { return i.value; });
      if (!all && !picked.length) { say(form, "Pick at least one newsletter, or choose Unsubscribe From Everything.", false); return; }
      var data = { action: "save", token: token };
      if (all) { data.unsubscribe_all = "1"; } else { data.newsletters = picked; }
      say(form, "Saving…", true);
      busy(form, true);
      post(data, function (r) {
        busy(form, false);
        say(form, r.message || "Done.", !!r.ok);
        if (r.ok && all) { $all("input.nl-item__box", form).forEach(function (i) { i.checked = false; }); }
      });
    }
    form.addEventListener("submit", function (e) { e.preventDefault(); save(false); });
    $("[data-nl-unsub-all]", form).addEventListener("click", function () {
      if (window.confirm("Unsubscribe from every Fox Valley Daily Digest newsletter?")) save(true);
    });
  }


  function fitFrames() {
    $all("[data-nl-sample-frame]").forEach(function (frame) {
      try {
        var doc = frame.contentDocument || frame.contentWindow.document;
        var h = Math.max(doc.documentElement.scrollHeight, doc.body.scrollHeight, 800);
        frame.style.height = h + "px";
      } catch (e) {}
    });
  }

  function init() {
    $all("form[data-nl-form]").forEach(function (f) {
      var k = f.getAttribute("data-nl-form");
      if (k === "save") wireManage(f); else wireSignup(f);
    });
    var note = $("[data-nl-notice]");
    if (note && window.XMLHttpRequest) {
      var x = new XMLHttpRequest();
      x.open("GET", API + "?action=status", true);
      x.onreadystatechange = function () {
        if (x.readyState !== 4) return;
        try {
          var j = JSON.parse(x.responseText);
          if (j && j.ok && j.live === false) {
            note.innerHTML = 'Heads up: sign-ups on this page open very soon. You can already join the Weekend Newsletter on the <a href="/newsletter.html">Newsletter page</a>.';
            note.hidden = false;
          }
        } catch (e) {}
      };
      x.send();
    }
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init); else init();
  $all("[data-nl-sample-frame]").forEach(function (frame) {
    frame.addEventListener("load", fitFrames);
  });
  window.addEventListener("resize", fitFrames);
  if (document.readyState === "complete") fitFrames();
  else window.addEventListener("load", function () { fitFrames(); setTimeout(fitFrames, 600); });
  /* Sample pop-up on /newsletters/ (Dec 15, 2026). "See a sample" opens the sample in a pop-up on this page,
     so the reader never leaves and the boxes they ticked stay ticked. Without this script the link opens the sample page. */
  function wireSamplePop() {
    var pop = $("[data-nl-sample-popup]");
    var links = $all("a[data-nl-sample-pop]");
    if (!pop || !links.length) return;
    var frame = $("[data-nl-pop-frame]", pop);
    var title = $("#nl-pop-title", pop);
    var full = $("[data-nl-pop-full]", pop);
    var closeBtn = $(".nl-pop__close", pop);
    var opener = null;

    function emailSrc(href) {
      if (!href || /email\.html(?:[?#]|$)/.test(href)) return href;
      return href.replace(/[?#].*$/, "").replace(/\/?$/, "/") + "email.html";
    }
    function openPop(a) {
      var href = a.getAttribute("href") || "";
      var name = a.getAttribute("data-nl-sample-name") || "newsletter";
      opener = a;
      title.textContent = "Sample: " + name;
      frame.setAttribute("title", "Sample " + name);
      frame.setAttribute("src", emailSrc(href));
      if (full) full.setAttribute("href", href);
      pop.hidden = false;
      document.documentElement.className += (document.documentElement.className ? " " : "") + "nl-pop-open";
      if (closeBtn) closeBtn.focus();
    }
    function closePop() {
      if (pop.hidden) return;
      pop.hidden = true;
      frame.setAttribute("src", "about:blank");
      document.documentElement.className = document.documentElement.className.replace(/\s*\bnl-pop-open\b/, "");
      if (opener && opener.focus) opener.focus({ preventScroll: true });
    }
    links.forEach(function (a) {
      a.addEventListener("click", function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        e.preventDefault();
        openPop(a);
      });
    });
    pop.addEventListener("click", function (e) {
      var t = e.target;
      while (t && t !== pop) {
        if (t.getAttribute && t.hasAttribute("data-nl-pop-close")) { e.preventDefault(); closePop(); return; }
        t = t.parentNode;
      }
    });
    document.addEventListener("keydown", function (e) {
      if (pop.hidden) return;
      var k = e.key || "";
      if (k === "Escape" || k === "Esc" || e.keyCode === 27) { e.preventDefault(); closePop(); return; }
      if (k === "Tab" || e.keyCode === 9) {
        /* Keep keyboard focus inside the pop-up while it is open. */
        var f = [];
        if (full) f.push(full);
        if (closeBtn) f.push(closeBtn);
        f.push(frame);
        var i = f.indexOf(document.activeElement);
        if (e.shiftKey && i <= 0) { e.preventDefault(); f[f.length - 1].focus(); }
        else if (!e.shiftKey && i === f.length - 1) { e.preventDefault(); f[0].focus(); }
      }
    });
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", wireSamplePop); else wireSamplePop();
})();
