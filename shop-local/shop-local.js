/* Shop Local (private preview): town / category / search filters and the free listing form.
   The form works without this file (plain multipart POST to /api/shops.php). In-page jumps are instant (no smooth scroll). */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  ready(function () {
    var cards = Array.prototype.slice.call(document.querySelectorAll(".sl-card"));
    var groups = Array.prototype.slice.call(document.querySelectorAll(".sl-group"));
    var townBtns = Array.prototype.slice.call(document.querySelectorAll(".ctr-town-btn"));
    var catSel = document.getElementById("sl-cat-filter");
    var search = document.getElementById("sl-search");
    var countEl = document.getElementById("sl-count");
    var emptyEl = document.getElementById("sl-empty");
    var clearBtn = document.getElementById("sl-clear");
    var jumps = Array.prototype.slice.call(document.querySelectorAll(".sl-jump__a"));
    var sideTown = Array.prototype.slice.call(document.querySelectorAll(".ctr-town-list a[data-town]"));
    var sideCat = Array.prototype.slice.call(document.querySelectorAll(".ctr-cat-list a[data-cat]"));
    var state = { town: "all", cat: "all", q: "" };

    function writeUrl(hash) {
      var p = new URLSearchParams();
      if (state.town !== "all") p.set("town", state.town);
      if (state.cat !== "all") p.set("cat", state.cat);
      var qs = p.toString();
      // A filter chosen in the sidebar shows the results: point the hash at the list so the
      // sitewide hash re-pin (main.js) does not pull the reader back to the sidebar box.
      try { history.replaceState(null, "", location.pathname + (qs ? "?" + qs : "") + (hash || location.hash)); } catch (e) {}
    }
    function apply() {
      var q = state.q.trim().toLowerCase();
      var shown = 0;
      var perGroup = {};
      cards.forEach(function (c) {
        var ok = (state.town === "all" || c.getAttribute("data-city") === state.town) &&
          (state.cat === "all" || c.getAttribute("data-cat") === state.cat) &&
          (!q || (c.getAttribute("data-name") || "").indexOf(q) !== -1);
        c.hidden = !ok;
        if (ok) { shown++; perGroup[c.getAttribute("data-cat")] = (perGroup[c.getAttribute("data-cat")] || 0) + 1; }
      });
      groups.forEach(function (g) {
        var k = g.getAttribute("data-cat-group");
        var n = perGroup[k] || 0;
        g.hidden = n === 0;
        var nEl = g.querySelector("[data-group-n]");
        if (nEl) nEl.textContent = String(n);
      });
      jumps.forEach(function (a) {
        var n = perGroup[a.getAttribute("data-jump")] || 0;
        a.hidden = n === 0;
        var s = a.querySelector("span");
        if (s) s.textContent = String(n);
      });
      townBtns.forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute("data-city") === state.town ? "true" : "false"); });
      if (catSel) catSel.value = state.cat;
      sideTown.forEach(function (a) {
        if (a.getAttribute("data-town") === state.town) a.setAttribute("aria-current", "true"); else a.removeAttribute("aria-current");
      });
      sideCat.forEach(function (a) {
        var k = a.getAttribute("data-cat") || "all";
        if (k === state.cat) a.setAttribute("aria-current", "true"); else a.removeAttribute("aria-current");
      });
      var filtered = state.town !== "all" || state.cat !== "all" || q;
      if (countEl) {
        var where = state.town !== "all" ? " in " + CITIES[state.town] : "";
        countEl.textContent = (filtered ? "Showing " + shown + " of " + cards.length : cards.length) + " independent shop" + ((filtered ? shown : cards.length) === 1 ? "" : "s") + where + ".";
      }
      if (emptyEl) emptyEl.hidden = shown !== 0;
      if (clearBtn) clearBtn.hidden = !filtered;
    }
    function readUrl() {
      var p = new URLSearchParams(location.search);
      var t = p.get("town") || "all";
      var c = p.get("cat") || "all";
      state.town = CITIES[t] ? t : "all";
      var ck = c.replace(/[^a-z-]/g, "");
      var catKnown = catSel ? !!catSel.querySelector('option[value="' + ck + '"]')
        : sideCat.some(function (a) { return a.getAttribute("data-cat") === ck; });
      state.cat = ck && catKnown ? c : "all";
    }
    function jumpTo(id) {
      var el = document.getElementById(id);
      if (el) { el.scrollIntoView({ behavior: "auto", block: "start" }); }
    }
    townBtns.forEach(function (b) {
      b.addEventListener("click", function () { state.town = b.getAttribute("data-city"); apply(); writeUrl(); });
    });
    if (catSel) catSel.addEventListener("change", function () { state.cat = catSel.value; apply(); writeUrl(); });
    if (search) search.addEventListener("input", function () { state.q = search.value; apply(); });
    sideTown.forEach(function (a) {
      a.addEventListener("click", function (e) { e.preventDefault(); state.town = a.getAttribute("data-town"); apply(); writeUrl("#find-a-shop"); jumpTo("find-a-shop"); });
    });
    sideCat.forEach(function (a) {
      a.addEventListener("click", function (e) { e.preventDefault(); state.cat = a.getAttribute("data-cat") || "all"; apply(); writeUrl("#find-a-shop"); jumpTo("find-a-shop"); });
    });
    Array.prototype.slice.call(document.querySelectorAll("[data-town-link]")).forEach(function (a) {
      a.addEventListener("click", function (e) { e.preventDefault(); state.town = a.getAttribute("data-town-link"); apply(); writeUrl("#find-a-shop"); jumpTo("find-a-shop"); });
    });
    if (clearBtn) clearBtn.addEventListener("click", function () {
      state = { town: "all", cat: "all", q: "" };
      if (search) search.value = "";
      apply(); writeUrl();
    });
    readUrl();
    apply();

    /* ---- phone-only "Filters" bar (Paul pt1520u, Dec 13, 2026): on phones (max-width 767px) move the
       "Find a Local Shop" box above the store list, collapsed behind a "Filters" button. On tablets and
       desktops the box goes back to its place in the sidebar, fully shown, and the button stays hidden. ---- */
    (function () {
      var finder = document.getElementById("sl-finder");
      var toggle = document.getElementById("sl-mfilter-toggle");
      var panel = document.getElementById("sl-mfilter-panel");
      var list = document.getElementById("find-a-shop");
      if (!finder || !toggle || !panel || !list || !window.matchMedia) return;
      var home = finder.parentNode;
      var homeNext = finder.nextSibling;
      var badge = toggle.querySelector("[data-sl-mfilter-count]");
      var mq = window.matchMedia("(max-width: 767px)");
      if (!toggle.querySelector(".sl-mfilter-toggle__icon")) {
        var ic = document.createElement("span");
        ic.className = "sl-mfilter-toggle__icon";
        ic.setAttribute("aria-hidden", "true");
        toggle.insertBefore(ic, toggle.firstChild);
      }
      function setOpen(open) {
        finder.classList.toggle("is-open", open);
        toggle.setAttribute("aria-expanded", open ? "true" : "false");
      }
      function updateCount() {
        var n = 0;
        if (state.town !== "all") n++;
        if (state.cat !== "all") n++;
        if (state.q.trim()) n++;
        if (badge) { badge.textContent = String(n); badge.hidden = n === 0; }
        toggle.setAttribute("aria-label", n ? "Filters, " + n + " active" : "Filters");
      }
      function place() {
        if (mq.matches) {
          if (finder.nextSibling !== list || finder.parentNode !== list.parentNode) list.parentNode.insertBefore(finder, list);
          finder.classList.add("sl-finder--top");
          document.body.classList.add("sl-mfilters-ready");
          setOpen(finder.classList.contains("is-open"));
        } else {
          if (finder.parentNode !== home || finder.nextSibling !== homeNext) home.insertBefore(finder, homeNext);
          finder.classList.remove("sl-finder--top");
          document.body.classList.remove("sl-mfilters-ready");
          finder.classList.remove("is-open");
          toggle.setAttribute("aria-expanded", "false");
        }
        updateCount();
      }
      toggle.addEventListener("click", function () { setOpen(!finder.classList.contains("is-open")); });
      finder.addEventListener("click", function () { setTimeout(updateCount, 0); });
      if (search) search.addEventListener("input", function () { setTimeout(updateCount, 0); });
      if (clearBtn) clearBtn.addEventListener("click", function () { setTimeout(updateCount, 0); });
      // "Back to Filters" links: on phones, open the bar before the browser jumps to it.
      document.addEventListener("click", function (e) {
        var a = e.target && e.target.closest ? e.target.closest('a[href="#sl-finder"]') : null;
        if (a && mq.matches) setOpen(true);
      }, true);
      if (mq.addEventListener) mq.addEventListener("change", place);
      else if (mq.addListener) mq.addListener(place);
      place();
    })();

    /* ---- live listings: published user submissions from live-shops.json (rewritten by /api/shops.php on publish,
       like data/contractors.json for Local Contractors). Cards already baked into the page are not added twice. ---- */
    var CATS = {
      "boutiques-clothing": "Boutiques & Clothing", "gifts-specialty": "Gifts & Specialty", "antiques-resale": "Antiques & Resale",
      "home-decor-furniture": "Home Decor & Furniture", "books-music-games": "Books, Music & Games", "art-crafts": "Art & Crafts",
      "florists-garden": "Florists & Garden", "specialty-food-wine": "Specialty Food & Wine", "jewelry": "Jewelry", "pets": "Pets",
      "sporting-goods-bikes": "Sporting Goods & Bikes", "toys-baby": "Toys & Baby", "health-beauty": "Health & Beauty",
      "hardware": "Hardware", "other": "Other Shops"
    };
    var CAT_ORDER = Object.keys(CATS);
    function el(tag, cls, text) {
      var e = document.createElement(tag);
      if (cls) e.className = cls;
      if (text != null) e.textContent = text;
      return e;
    }
    function safeWeb(u) {
      u = String(u || "").trim();
      return /^https?:\/\/[^\s"'<>]+$/i.test(u) ? u : "";
    }
    function linkLabel(u) {
      var h = "";
      try { h = new URL(u).hostname.toLowerCase().replace(/^www\./, "").replace(/^m\./, ""); } catch (e) {}
      if (h === "facebook.com" || h === "fb.com") return "Facebook";
      if (h === "instagram.com") return "Instagram";
      if (h.slice(-8) === "etsy.com") return "Etsy Shop";
      return "Website";
    }
    function sortName(n) {
      n = String(n || "").toLowerCase();
      return n.indexOf("the ") === 0 ? n.slice(4) : n;
    }
    function buildCard(it) {
      var city = CITIES[it.city] ? it.city : "batavia";
      var cat = CATS[it.category] ? it.category : "other";
      var a = el("article", "cn-card sl-card");
      a.id = String(it.id || "");
      a.setAttribute("data-city", city);
      a.setAttribute("data-cat", cat);
      a.setAttribute("data-name", [it.name || "", CATS[cat], it.address || ""].join(" ").toLowerCase());
      var logo = safeWeb(location.origin + String(it.logo || ""));
      if (it.logo && /^\/api\/shops-logo\.php\?id=\d+$/.test(String(it.logo))) {
        var img = el("img", "sl-card__logo");
        img.src = it.logo;
        img.alt = (it.name || "Shop") + " logo";
        img.width = 64; img.height = 64; img.loading = "lazy";
        a.appendChild(img);
      }
      var chips = el("p", "cn-card__chips");
      chips.appendChild(el("span", "cm-chip cm-chip--city", CITIES[city]));
      chips.appendChild(document.createTextNode(" "));
      chips.appendChild(el("span", "cm-chip", CATS[cat]));
      a.appendChild(chips);
      a.appendChild(el("h4", "cn-card__title sl-card__name", it.name || ""));
      if (it.address) {
        var ad = el("p", "sl-card__addr", it.address + " ");
        var map = el("a", "sl-card__map", "Map");
        map.href = "https://www.google.com/maps/search/?api=1&query=" + encodeURIComponent((it.name || "") + " " + it.address);
        map.target = "_blank"; map.rel = "noopener noreferrer";
        ad.appendChild(map);
        a.appendChild(ad);
      }
      if (it.description) a.appendChild(el("p", "cn-card__desc", it.description));
      if (it.hours) {
        var hrs = el("p", "sl-card__hours");
        hrs.appendChild(el("strong", "", "Hours:"));
        hrs.appendChild(document.createTextNode(" " + it.hours));
        a.appendChild(hrs);
      }
      var contact = [];
      var phone = String(it.phone || "").trim();
      if (/^\(\d{3}\) \d{3}-\d{4}$/.test(phone)) {
        var t = el("a", "", phone);
        t.href = "tel:+1" + phone.replace(/\D/g, "");
        contact.push(t);
      }
      var seen = {};
      ["website", "facebook", "instagram"].forEach(function (k) {
        var u = safeWeb(it[k]);
        if (u && !seen[u]) {
          seen[u] = true;
          var l = el("a", "", linkLabel(u));
          l.href = u; l.target = "_blank"; l.rel = "noopener noreferrer nofollow";
          contact.push(l);
        }
      });
      if (contact.length) {
        var cp = el("p", "ctr-card__contact sl-card__contact");
        contact.forEach(function (c, i) {
          if (i) {
            cp.appendChild(document.createTextNode(" "));
            var dot = el("span", "", "·");
            dot.setAttribute("aria-hidden", "true");
            cp.appendChild(dot);
            cp.appendChild(document.createTextNode(" "));
          }
          cp.appendChild(c);
        });
        a.appendChild(cp);
      }
      return a;
    }
    function groupFor(cat) {
      var g = document.querySelector('.sl-group[data-cat-group="' + cat + '"]');
      if (g) return g;
      var board = document.getElementById("sl-board");
      if (!board) return null;
      g = el("section", "sl-group");
      g.id = "cat-" + cat;
      g.setAttribute("data-cat-group", cat);
      g.setAttribute("aria-labelledby", "cat-" + cat + "-title");
      var h = el("h3", "sl-group__title");
      h.id = "cat-" + cat + "-title";
      h.appendChild(document.createTextNode(CATS[cat] + " "));
      h.appendChild(el("span", "sl-group__n", "0")).setAttribute("data-group-n", "");
      g.appendChild(h);
      g.appendChild(el("div", "sl-list"));
      var top = el("p", "sl-group__top");
      top.innerHTML = '<a href="#sl-finder">Back to Filters</a> · <a href="#top">Back to Top <span aria-hidden="true">↑</span></a>';
      g.appendChild(top);
      var idx = CAT_ORDER.indexOf(cat);
      var after = null;
      Array.prototype.forEach.call(board.querySelectorAll(".sl-group"), function (x) {
        if (after === null && CAT_ORDER.indexOf(x.getAttribute("data-cat-group")) > idx) after = x;
      });
      board.insertBefore(g, after);
      groups.push(g);
      if (!document.querySelector('.sl-jump__a[data-jump="' + cat + '"]')) {
        var nav = document.querySelector(".sl-jump");
        if (nav) {
          var j = el("a", "sl-jump__a");
          j.href = "#cat-" + cat;
          j.setAttribute("data-jump", cat);
          j.appendChild(document.createTextNode(CATS[cat] + " "));
          j.appendChild(el("span", "", "0"));
          var jafter = null;
          Array.prototype.forEach.call(nav.querySelectorAll(".sl-jump__a"), function (x) {
            if (jafter === null && CAT_ORDER.indexOf(x.getAttribute("data-jump")) > idx) jafter = x;
          });
          nav.insertBefore(j, jafter);
          jumps.push(j);
        }
      }
      return g;
    }
    function mergeLive(items) {
      var added = 0;
      (items || []).forEach(function (it) {
        var id = String(it.id || "");
        if (!/^u-\d+$/.test(id) || document.getElementById(id)) return;
        var cat = CATS[it.category] ? it.category : "other";
        var g = groupFor(cat);
        var list = g && g.querySelector(".sl-list");
        if (!list) return;
        var card = buildCard(it);
        var before = null;
        Array.prototype.forEach.call(list.querySelectorAll(".sl-card"), function (c) {
          if (before === null) {
            var n = (c.querySelector(".sl-card__name") || {}).textContent || "";
            if (sortName(n) > sortName(it.name)) before = c;
          }
        });
        list.insertBefore(card, before);
        cards.push(card);
        added++;
      });
      if (added) apply();
    }
    if (window.fetch) {
      fetch("live-shops.json", { cache: "no-store", credentials: "same-origin" })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) { if (d && d.items) mergeLive(d.items); })
        .catch(function () {});
    }

    /* ---- form ---- */
    var form = document.getElementById("shops-form");
    if (!form) return;
    var thanks = document.querySelector(".submit-thanks");
    var err = form.querySelector(".submit-error");
    var desc = form.querySelector("[name='description']");
    var count = form.querySelector("[data-desc-count]");
    if (desc && count) {
      var upd = function () { count.textContent = String((desc.value || "").length); };
      desc.addEventListener("input", upd);
      upd();
    }
    function showError(msg, field) {
      err.hidden = false;
      err.textContent = msg;
      if (field && field.focus) field.focus();
      else err.scrollIntoView({ behavior: "auto", block: "center" });
    }
    function hostOk(val, hosts) {
      var v = val.trim();
      if (!v) return true;
      if (!/^https?:\/\//i.test(v)) v = "https://" + v;
      var m = /^https?:\/\/([^\/?#:]+)/i.exec(v);
      var h = m ? m[1].toLowerCase() : "";
      return hosts.indexOf(h) !== -1;
    }
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      err.hidden = true;
      var agree = form.querySelector(".legal-agree__input[name='legal_agree']");
      var confirmBox = form.querySelector("[name='owner_confirm']");
      var email = form.querySelector("[name='email']");
      var fb = form.querySelector("[name='facebook_url']");
      var ig = form.querySelector("[name='instagram_url']");
      var logo = form.querySelector("[name='logo']");
      if (!form.checkValidity()) { form.reportValidity(); return; }
      if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) { showError("Please enter a valid email address. It stays private and is never shown.", email); return; }
      if (fb && !hostOk(fb.value, ["facebook.com", "www.facebook.com", "m.facebook.com", "fb.com"])) { showError("Please enter a facebook.com link, or leave it blank.", fb); return; }
      if (ig && !hostOk(ig.value, ["instagram.com", "www.instagram.com"])) { showError("Please enter an instagram.com link, or leave it blank.", ig); return; }
      if (logo && logo.files && logo.files[0] && logo.files[0].size > 2097152) { showError("Please upload a logo or photo under 2 MB.", logo); return; }
      if (confirmBox && !confirmBox.checked) { showError("Please confirm you are the owner or are authorized to list this shop.", confirmBox); return; }
      if (agree && !agree.checked) { showError("Please confirm you have read and agree to the Legal Statements.", agree); return; }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      fetch(form.getAttribute("action") || "/api/shops.php", {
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
          var msg = thanks.querySelector("[data-thanks-message]");
          if (msg) msg.textContent = r.data.message || "";
          thanks.focus();
          thanks.scrollIntoView({ behavior: "auto", block: "start" });
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = prev;
          form.submit();
        });
    });
  });
})();
