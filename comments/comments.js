/* Comments page: two forms (comment, suggestion). Validation, counter, ?page= / ?ref= prefill, spam guards,
   on-page thank-you, instant section jumps (#comments, #suggestions). ES5 for older iOS Safari. */
(function () {
  "use strict";
  var root = document.querySelector("[data-cm-root]");
  if (!root) return;
  var MAX = 3000, MIN = 10;
  var SECTION_IDS = { comments: 1, suggestions: 1 };

  /* ---------- instant jumps and deep links (#comments, #suggestions) ---------- */
  function hashId() { return (location.hash || "").replace(/^#/, ""); }
  function jump(id) {
    var el = document.getElementById(id);
    if (!el) return;
    document.documentElement.style.setProperty("scroll-behavior", "auto", "important");
    el.scrollIntoView({ behavior: "auto", block: "start" });
  }
  function pin() { if (SECTION_IDS[hashId()]) jump(hashId()); }
  document.addEventListener("click", function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var t = e.target; if (t && t.nodeType !== 1) t = t.parentNode;
    var a = t && t.closest ? t.closest("a[href^='#']") : null;
    if (!a) return;
    var id = (a.getAttribute("href") || "").slice(1);
    if (!SECTION_IDS[id]) return;
    e.preventDefault();
    if (history.pushState) history.pushState(null, "", "#" + id); else location.hash = id;
    jump(id);
  }, true);
  window.addEventListener("hashchange", pin);
  if (SECTION_IDS[hashId()]) {
    document.documentElement.style.setProperty("scroll-behavior", "auto", "important");
    pin();
    window.addEventListener("load", function () { pin(); setTimeout(pin, 150); setTimeout(pin, 500); });
  }

  /* ---------- shared helpers ---------- */
  function cleanPage(v) {
    v = (v || "").replace(/^\s+|\s+$/g, "");
    if (!v || v.length > 300) return "";
    if (/^\/(?!\/)/.test(v)) return v;
    if (/^https?:\/\/[^\s]+$/i.test(v)) return v;
    return "";
  }
  var prefillValue = (function () {
    var q = {}, s = (location.search || "").replace(/^\?/, "").split("&"), i, kv;
    for (i = 0; i < s.length; i++) {
      kv = s[i].split("=");
      try { q[decodeURIComponent(kv[0])] = decodeURIComponent((kv[1] || "").replace(/\+/g, " ")); } catch (e) {}
    }
    var v = cleanPage(q.page || q.ref || "");
    if (!v && document.referrer) {
      try {
        var u = new URL(document.referrer);
        if (u.origin === location.origin && u.pathname.indexOf("/preview-") !== 0 && u.pathname.indexOf("/comments") !== 0) v = u.pathname + u.search;
      } catch (e) {}
    }
    return v;
  })();
  function fieldOf(el) { while (el && !(el.classList && el.classList.contains("field"))) el = el.parentNode; return el; }
  function setErr(el, text) {
    var f = fieldOf(el), p = f && f.querySelector(".field-error");
    if (!f) return;
    if (text) {
      f.classList.add("is-invalid"); el.setAttribute("aria-invalid", "true");
      if (p) { p.textContent = text; p.hidden = false; }
    } else {
      f.classList.remove("is-invalid"); el.removeAttribute("aria-invalid");
      if (p) { p.textContent = ""; p.hidden = true; }
    }
  }
  var rules = [
    ["first_name", function (v) { return v.length < 1 ? "Please enter your first name." : ""; }],
    ["email", function (v) { return !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v) ? "Please enter a valid email address." : ""; }],
    ["category", function (v) { return !v ? "Please choose what this is about." : ""; }],
    ["page_url", function (v) { return v && !cleanPage(v) && !/^[\w.-]+\.[a-z]{2,}(\/\S*)?$/i.test(v) ? "Please enter a page address, or leave this blank." : ""; }],
    ["message", function (v) {
      if (v.replace(/\s+/g, " ").length < MIN) return "Please write a little more (at least " + MIN + " characters).";
      if (v.length > MAX) return "Please shorten it to " + MAX.toLocaleString("en-US") + " characters or fewer.";
      return "";
    }]
  ];
  function trim(v) { return (v || "").replace(/^\s+|\s+$/g, ""); }

  /* ---------- one setup per section ---------- */
  function setup(section) {
    var form = section.querySelector(".cm-form");
    var thanks = section.querySelector(".cm-thanks");
    var again = section.querySelector(".cm-again");
    var intro = section.querySelector(".cm-intro-block");
    var msg = form.elements["message"];
    var count = section.querySelector("[data-cm-count]");
    var countWrap = section.querySelector(".cm-count");
    var statusEl = section.querySelector(".cm-status");
    var submitBtn = form.querySelector(".cm-send");
    var startedEl = form.elements["started"];
    var pageEl = form.elements["page_url"];
    var endpoint = form.getAttribute("data-endpoint") || "/api/comments.php";

    function stamp() { startedEl.value = String(new Date().getTime()); }
    stamp();
    if (prefillValue) pageEl.value = prefillValue;

    function updateCount() {
      var n = msg.value.length;
      count.textContent = n.toLocaleString("en-US");
      if (countWrap) countWrap.classList.toggle("is-near", n > MAX - 200);
    }
    msg.addEventListener("input", updateCount);
    updateCount();

    function setStatus(kind, text) {
      statusEl.textContent = text || "";
      statusEl.className = "cm-status" + (kind === "error" ? " is-error" : "");
    }
    function validate() {
      var firstBad = null, i, el, err;
      for (i = 0; i < rules.length; i++) {
        el = form.elements[rules[i][0]];
        err = rules[i][1](trim(el.value));
        setErr(el, err);
        if (err && !firstBad) firstBad = el;
      }
      return firstBad;
    }
    rules.forEach(function (rule) {
      var el = form.elements[rule[0]];
      el.addEventListener("blur", function () { if (el.value !== "" || el.required) setErr(el, rule[1](trim(el.value))); });
      el.addEventListener("input", function () { if (fieldOf(el).classList.contains("is-invalid")) setErr(el, ""); });
      el.addEventListener("change", function () { if (fieldOf(el).classList.contains("is-invalid")) setErr(el, ""); });
    });

    function showThanks() {
      form.hidden = true; intro.hidden = true; thanks.hidden = false;
      thanks.focus();
      if (thanks.scrollIntoView) thanks.scrollIntoView({ block: "center", behavior: "auto" });
    }
    again.addEventListener("click", function () {
      form.reset();
      if (prefillValue) pageEl.value = prefillValue;
      updateCount(); stamp(); setStatus("", "");
      thanks.hidden = true; form.hidden = false; intro.hidden = false;
      form.elements["first_name"].focus();
    });

    /* Document-level capture so the field checks run before legal-consent.js (which then handles the Legal Statements box). */
    document.addEventListener("submit", function (e) {
      if (e.target !== form) return;
      e.preventDefault();
      setStatus("", "");
      var bad = validate();
      if (bad) { setStatus("error", "Please fix the highlighted fields and try again."); try { bad.focus(); } catch (x) {} return; }
      var fd = new FormData(form);
      if (!fd.get("legal_agree")) return; /* legal-consent.js shows its own error */
      submitBtn.disabled = true;
      var label = submitBtn.textContent; submitBtn.textContent = "Sending…";
      var ctrl = typeof AbortController === "function" ? new AbortController() : null;
      var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, 20000) : null;
      var fail = "Sorry, that could not be sent just now. Your words are still here, so please try again shortly.";
      fetch(endpoint, { method: "POST", body: fd, headers: { Accept: "application/json" }, signal: ctrl ? ctrl.signal : undefined, credentials: "same-origin" })
        .then(function (res) { return res.json().then(function (d) { return { ok: res.ok, d: d }; }, function () { return { ok: false, d: {} }; }); })
        .then(function (o) {
          if (o.ok && o.d && o.d.ok) { showThanks(); return; }
          setStatus("error", (o.d && o.d.message) || fail);
        })
        .catch(function () { setStatus("error", fail); })
        .then(function () { if (timer) clearTimeout(timer); submitBtn.disabled = false; submitBtn.textContent = label; });
    }, true);
  }

  var sections = root.querySelectorAll("[data-cm-section]");
  for (var i = 0; i < sections.length; i++) setup(sections[i]);
})();
