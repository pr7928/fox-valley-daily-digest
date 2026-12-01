/* Fox Valley Daily Digest service worker: breaking-news push only.
   It does NOT cache pages or files and has no fetch handler, so it never changes how the site loads.
   Plain ES5 so it runs the same in Chrome, Edge, Firefox and Safari (macOS and iOS 16.4+ home-screen app). */
"use strict";
var SW_VERSION = "1";
var ICON = "/images/icon-192.png";
var BADGE = "/images/push-badge-96.png";
var HOME = "/";

self.addEventListener("install", function () { self.skipWaiting(); });
self.addEventListener("activate", function (event) { event.waitUntil(self.clients.claim()); });

function safeUrl(u) {
  try {
    var x = new URL(String(u || ""), self.location.origin);
    return x.protocol === "https:" || x.protocol === "http:" ? x.href : HOME;
  } catch (e) { return HOME; }
}

self.addEventListener("push", function (event) {
  var d = {};
  try { d = event.data ? event.data.json() : {}; } catch (e) {
    try { d = { body: event.data.text() }; } catch (e2) { d = {}; }
  }
  var title = String(d.title || "Breaking News").slice(0, 80);
  var opts = {
    body: String(d.body || "Open Fox Valley Daily Digest for the latest.").slice(0, 200),
    icon: ICON,
    badge: BADGE,
    tag: String(d.tag || "fvdd-breaking").slice(0, 64),
    renotify: true,
    timestamp: d.ts || Date.now(),
    data: { url: safeUrl(d.url) },
    lang: "en-US",
    dir: "ltr"
  };
  event.waitUntil(self.registration.showNotification(title, opts));
});

self.addEventListener("notificationclick", function (event) {
  event.notification.close();
  var url = safeUrl(event.notification.data && event.notification.data.url);
  event.waitUntil(
    self.clients.matchAll({ type: "window", includeUncontrolled: true }).then(function (list) {
      for (var i = 0; i < list.length; i++) {
        if (list[i].url === url && "focus" in list[i]) return list[i].focus();
      }
      return self.clients.openWindow(url);
    })
  );
});

/* The browser rotated the subscription: save the new one so alerts keep coming. */
self.addEventListener("pushsubscriptionchange", function (event) {
  event.waitUntil(
    fetch("/api/push.php", { credentials: "omit" }).then(function (r) { return r.json(); }).then(function (k) {
      var old = event.oldSubscription;
      var opts = (old && old.options) ? old.options : { userVisibleOnly: true, applicationServerKey: urlB64(k.publicKey) };
      return self.registration.pushManager.subscribe(opts);
    }).then(function (sub) {
      return fetch("/api/push.php", {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "subscribe", subscription: sub.toJSON() })
      });
    })["catch"](function () {})
  );
});

function urlB64(s) {
  var pad = "====".slice(0, (4 - (s.length % 4)) % 4);
  var b = atob((s + pad).replace(/-/g, "+").replace(/_/g, "/"));
  var out = new Uint8Array(b.length);
  for (var i = 0; i < b.length; i++) out[i] = b.charCodeAt(i);
  return out;
}
