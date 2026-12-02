/* Breaking-news alerts: opt-in button, states, and town picker.
   Standard Web Push + VAPID, no outside service. Permission is asked ONLY when someone taps the button.
   Plain ES5 so it runs the same in Chrome, Edge, Firefox and Safari (macOS, and iOS 16.4+ as a home-screen app).
   Works on any element with [data-push-card] (compact sidebar card), [data-push-panel] (full /alerts/ page),
   or [data-push-header] (the compact bell in the site header). */
(function () {
  "use strict";
  var API = "/api/push.php";
  var SW = "/sw.js";
  var TOWN_KEY = "fvdd-push-towns";
  var ALL = ["batavia", "geneva", "st-charles"];
  var roots = [];
  var headers = [];
  var state = "loading";
  var busy = false;
  var errorText = "";

  function qsa(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn); else fn();
  }

  // ---- environment ----
  var ua = navigator.userAgent || "";
  var isIOS = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
  function isStandalone() {
    try { if (window.navigator.standalone === true) return true; } catch (e) {}
    try { return !!(window.matchMedia && window.matchMedia("(display-mode: standalone)").matches); } catch (e2) { return false; }
  }
  function hasPush() {
    return "serviceWorker" in navigator && "PushManager" in window && "Notification" in window;
  }

  // ---- helpers ----
  function urlB64ToBytes(s) {
    var pad = "====".slice(0, (4 - (s.length % 4)) % 4);
    var b = atob((s + pad).replace(/-/g, "+").replace(/_/g, "/"));
    var out = new Uint8Array(b.length);
    for (var i = 0; i < b.length; i++) out[i] = b.charCodeAt(i);
    return out;
  }
  function loadTowns() {
    try {
      var v = JSON.parse(localStorage.getItem(TOWN_KEY) || "null");
      if (v && v.length) return v.filter(function (t) { return ALL.indexOf(t) > -1; });
    } catch (e) {}
    return ALL.slice();
  }
  function saveTowns(t) { try { localStorage.setItem(TOWN_KEY, JSON.stringify(t)); } catch (e) {} }
  function pickedTowns() {
    var panel = roots.filter(function (r) { return r.hasAttribute("data-push-panel"); })[0];
    if (!panel) return loadTowns();
    var out = qsa("input[data-push-town]:checked", panel).map(function (i) { return i.value; });
    return out.length ? out : ALL.slice();
  }
  function post(body) {
    return fetch(API, {
      method: "POST", credentials: "same-origin",
      headers: { "Content-Type": "application/json", "Accept": "application/json" },
      body: JSON.stringify(body)
    }).then(function (r) {
      return r.json().then(function (j) {
        if (!r.ok || !j.ok) throw new Error((j && j.error) || "Something went wrong. Please try again.");
        return j;
      }, function () { throw new Error("Something went wrong. Please try again."); });
    });
  }
  function getReg(create) {
    if (create) return navigator.serviceWorker.register(SW, { scope: "/" }).then(function () { return navigator.serviceWorker.ready; });
    return navigator.serviceWorker.getRegistration("/");
  }

  // ---- rendering ----
  var COPY = {
    loading: { note: "Checking…", btn: "", short: "", btnOff: true },
    off: { note: "Free alerts on your phone or computer. Turn them off anytime.", shortNote: "Free on your phone or computer. Turn off anytime.", btn: "Get Breaking News Alerts", short: "Get Alerts" },
    working: { note: "Turning alerts on…", shortNote: "Turning on…", btn: "One Moment…", short: "One Moment…", btnOff: true },
    on: { note: "Alerts are on for this device. You will only hear about serious local news.", shortNote: "Alerts are on. You'll only hear about serious local news.", btn: "Turn Off Alerts", short: "Turn Off" },
    blocked: { note: "Notifications are blocked for this site. Allow them in your browser or phone settings, then come back and tap the button.", btn: "Alerts Are Blocked", short: "Blocked", btnOff: true },
    unsupported: { note: "This browser can’t receive alerts. Try Chrome, Edge, Firefox, or Safari on a newer device.", btn: "Not Available", short: "Not Available", btnOff: true },
    ios: { note: "On iPhone and iPad, alerts work after you add this site to your Home Screen.", btn: "How To Turn On Alerts", short: "How To" },
    iosold: { note: "Alerts need iOS or iPadOS 16.4 or newer. Update your device, then add this site to your Home Screen.", btn: "Not Available", short: "Not Available", btnOff: true },
    error: { note: "", btn: "Try Again", short: "Try Again" }
  };

  function render() {
    var c = COPY[state] || COPY.off;
    roots.forEach(function (root) {
      root.setAttribute("data-push-state", state);
      var note = root.querySelector("[data-push-note]");
      if (note) {
        var text = state === "error" ? errorText : c.note;
        if (state !== "error" && root.hasAttribute("data-push-card") && c.shortNote) text = c.shortNote;
        note.textContent = text;
      }
      var btn = root.querySelector("[data-push-toggle]");
      if (btn) {
        btn.textContent = (root.hasAttribute("data-push-card") ? c.short : c.btn) || "Get Alerts";
        btn.disabled = !!c.btnOff;
        btn.setAttribute("aria-disabled", c.btnOff ? "true" : "false");
        btn.setAttribute("aria-pressed", state === "on" ? "true" : "false");
        btn.hidden = state === "loading" || (state === "ios" && root.hasAttribute("data-push-panel")); // the full page always shows the steps
      }
      var howto = root.querySelector("[data-push-howto]");
      if (howto) howto.hidden = !(state === "ios" && (root.getAttribute("data-howto-open") === "1" || root.hasAttribute("data-push-panel")));
      var towns = root.querySelector("[data-push-towns]");
      if (towns) towns.hidden = state === "unsupported" || state === "iosold" || state === "blocked" || state === "ios";
    });
    renderHeader();
  }
  function headerLabel() {
    if (state === "on") return "Alerts Are On. Manage Breaking News Alerts";
    if (state === "working") return "Turning Alerts On";
    if (state === "blocked") return "Alerts Are Blocked. Open Breaking News Alerts";
    if (state === "ios" || state === "iosold" || state === "unsupported") return "Breaking News Alerts";
    return "Get Breaking News Alerts";
  }
  function renderHeader() {
    headers.forEach(function (el) {
      el.setAttribute("data-push-state", state);
      el.setAttribute("aria-label", headerLabel());
      if (state === "on") el.setAttribute("title", "Alerts Are On");
      else el.removeAttribute("title");
    });
  }
  function setState(s, err) { state = s; errorText = err || ""; render(); }

  // ---- actions ----
  function currentSub() {
    return getReg(false).then(function (reg) { return reg ? reg.pushManager.getSubscription() : null; });
  }
  function detect() {
    if (isIOS && !isStandalone()) {
      // Safari tab on iPhone/iPad: Apple only allows web push for the installed Home Screen app.
      return setState("ios");
    }
    if (!hasPush()) return setState(isIOS ? "iosold" : "unsupported");
    if (Notification.permission === "denied") return setState("blocked");
    if (Notification.permission !== "granted") return setState("off");
    currentSub().then(function (sub) {
      if (!sub) return setState("off");
      // Make sure the server still knows this browser; the browser can also quietly drop subscriptions.
      post({ action: "status", endpoint: sub.endpoint }).then(function (j) {
        if (j.subscribed) {
          if (j.towns && j.towns.length) { saveTowns(j.towns); syncTownBoxes(j.towns); }
          setState("on");
        } else {
          post({ action: "subscribe", subscription: sub.toJSON(), towns: loadTowns() }).then(function () { setState("on"); },
            function () { setState("off"); });
        }
      }, function () { setState("on"); });
    }, function () { setState("off"); });
  }
  function syncTownBoxes(towns) {
    qsa("input[data-push-town]").forEach(function (i) { i.checked = towns.indexOf(i.value) > -1; });
  }
  function askPermission() {
    // Must run directly inside the tap. Safari older versions only support the callback form.
    return new Promise(function (resolve) {
      var p;
      try { p = Notification.requestPermission(resolve); } catch (e) { p = Notification.requestPermission(); }
      if (p && typeof p.then === "function") p.then(resolve);
    });
  }
  function turnOn() {
    if (busy) return;
    busy = true;
    var towns = pickedTowns();
    saveTowns(towns);
    var perm = askPermission();   // called synchronously from the click handler
    setState("working");
    perm.then(function (result) {
      if (result === "denied") { setState("blocked"); throw 0; }
      if (result !== "granted") { setState("off"); throw 0; }
      return Promise.all([getReg(true), fetch(API, { credentials: "same-origin" }).then(function (r) { return r.json(); })]);
    }).then(function (pair) {
      var reg = pair[0], key = pair[1];
      if (!key || !key.publicKey) throw new Error("Alerts aren’t switched on yet. Please try again later.");
      return reg.pushManager.getSubscription().then(function (existing) {
        return existing || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlB64ToBytes(key.publicKey) });
      });
    }).then(function (sub) {
      return post({ action: "subscribe", subscription: sub.toJSON(), towns: towns }).then(function () {
        setState("on");
      }, function (e) {
        sub.unsubscribe()["catch"](function () {});
        throw e;
      });
    })["catch"](function (e) {
      if (e === 0) return;
      setState("error", (e && e.message && e.name !== "AbortError" && e.name !== "NotAllowedError") ? e.message
        : "We couldn’t turn alerts on. Check that notifications are allowed for this site, then try again.");
    }).then(function () { busy = false; });
  }
  function turnOff() {
    if (busy) return;
    busy = true;
    currentSub().then(function (sub) {
      if (!sub) return null;
      var ep = sub.endpoint;
      return post({ action: "unsubscribe", endpoint: ep })["catch"](function () {}).then(function () { return sub.unsubscribe(); });
    }).then(function () { setState("off"); }, function () { setState("off"); }).then(function () { busy = false; });
  }
  function onToggle(root) {
    if (state === "on") return turnOff();
    if (state === "ios") {
      root.setAttribute("data-howto-open", root.getAttribute("data-howto-open") === "1" ? "0" : "1");
      return render();
    }
    if (state === "off" || state === "error") return turnOn();
  }
  function onTownChange() {
    var towns = pickedTowns();
    saveTowns(towns);
    if (state !== "on") return;
    currentSub().then(function (sub) {
      if (sub) return post({ action: "update", endpoint: sub.endpoint, towns: towns });
    })["catch"](function () {});
  }

  function onHeaderClick(ev) {
    // Already on, or this browser can't subscribe here: go to /alerts/ to manage or read the how-to.
    if (state === "on" || state === "ios" || state === "iosold" || state === "unsupported" || state === "blocked") return;
    ev.preventDefault();
    if (state === "loading" || state === "working") return;
    if (state === "off" || state === "error") turnOn();
  }

  ready(function () {
    roots = qsa("[data-push-card], [data-push-panel]");
    headers = qsa("[data-push-header]");
    if (!roots.length && !headers.length) return;
    var saved = loadTowns();
    syncTownBoxes(saved);
    roots.forEach(function (root) {
      var btn = root.querySelector("[data-push-toggle]");
      if (btn) btn.addEventListener("click", function () { onToggle(root); });
      qsa("input[data-push-town]", root).forEach(function (i) { i.addEventListener("change", onTownChange); });
    });
    headers.forEach(function (el) { el.addEventListener("click", onHeaderClick); });
    render();
    detect();
  });
})();
