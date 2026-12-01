(function () {
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }

  function fmtDate(iso) {
    if (!iso) return "";
    var p = String(iso).split("-");
    if (p.length !== 3) return iso;
    var d = new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]));
    return d.toLocaleDateString("en-US", { month: "long", day: "numeric", year: "numeric" });
  }

  function esc(s) {
    return String(s || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function mono(name) {
    var ch = String(name || "?").replace(/^\s+/, "").charAt(0);
    return (ch || "?").toUpperCase();
  }

  function logoHtml(item, cls) {
    if (item.has_logo && item.logo_url) {
      return '<div class="' + cls + '"><img src="' + esc(item.logo_url) + '" alt="" width="88" height="88"></div>';
    }
    return '<div class="' + cls + '"><span class="deals-logo__mono" aria-hidden="true">' + esc(mono(item.business_name)) + "</span></div>";
  }

  ready(function () {
    var grid = document.getElementById("deals-grid");
    var empty = document.getElementById("deals-empty");
    var status = document.getElementById("deals-status");
    if (!grid) return;

    var all = [];
    var town = "all";
    var category = "all";
    var seen = {};
    var params = new URLSearchParams(window.location.search || "");
    if (params.get("town")) town = params.get("town");
    if (params.get("category")) category = params.get("category");

    function setPressed() {
      var chips = document.querySelectorAll(".deals-chip");
      for (var i = 0; i < chips.length; i++) {
        var btn = chips[i];
        var on = (btn.getAttribute("data-town") && btn.getAttribute("data-town") === town) ||
          (btn.getAttribute("data-category") && btn.getAttribute("data-category") === category);
        btn.classList.toggle("is-on", !!on);
        btn.setAttribute("aria-pressed", on ? "true" : "false");
      }
    }

    function visible() {
      return all.filter(function (d) {
        if (town !== "all" && d.town !== town) return false;
        if (category !== "all" && d.category !== category) return false;
        return true;
      });
    }

    function track(id, event) {
      try {
        fetch("/api/deals.php?action=track", {
          method: "POST",
          credentials: "same-origin",
          headers: { "Content-Type": "application/json", Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
          body: JSON.stringify({ id: id, event: event })
        }).catch(function () {});
      } catch (e) {}
    }

    function observeViews() {
      if (!("IntersectionObserver" in window)) {
        visible().forEach(function (d) { if (!seen[d.id]) { seen[d.id] = 1; track(d.id, "view"); } });
        return;
      }
      var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
          if (!en.isIntersecting) return;
          var id = Number(en.target.getAttribute("data-deal-id") || 0);
          if (id && !seen[id]) {
            seen[id] = 1;
            track(id, "view");
          }
          io.unobserve(en.target);
        });
      }, { threshold: 0.55 });
      var cards = grid.querySelectorAll("[data-deal-id]");
      for (var i = 0; i < cards.length; i++) io.observe(cards[i]);
    }

    function byId(id) {
      for (var i = 0; i < all.length; i++) if (all[i].id === id) return all[i];
      return null;
    }

    var coupon = document.getElementById("deals-coupon");
    var lastFocus = null;

    function closeCoupon() {
      if (!coupon) return;
      coupon.hidden = true;
      coupon.setAttribute("aria-hidden", "true");
      document.documentElement.classList.remove("deals-coupon-open");
      document.body.style.overflow = "";
      if (lastFocus && lastFocus.focus) lastFocus.focus();
    }

    function openCoupon(item) {
      if (!coupon || !item) return;
      lastFocus = document.activeElement;
      coupon.querySelector("[data-coupon-biz]").textContent = item.business_name || "";
      coupon.querySelector("[data-coupon-offer]").textContent = item.offer_headline || "";
      coupon.querySelector("[data-coupon-expires]").textContent = item.end_date ? ("Expires " + fmtDate(item.end_date)) : "";
      coupon.querySelector("[data-coupon-code]").textContent = item.redemption_code || "";
      var fine = coupon.querySelector("[data-coupon-fine]");
      if (fine) {
        fine.textContent = item.offer_details || "";
        fine.hidden = !item.offer_details;
      }
      var logoWrap = coupon.querySelector("[data-coupon-logo]");
      if (logoWrap) logoWrap.innerHTML = logoHtml(item, "deals-coupon__logo").replace('class="deals-coupon__logo"', "");
      // The helper wraps a div; place inner content into the existing logo box.
      if (item.has_logo && item.logo_url) {
        logoWrap.innerHTML = '<img src="' + esc(item.logo_url) + '" alt="">';
      } else {
        logoWrap.innerHTML = '<span class="deals-logo__mono" aria-hidden="true">' + esc(mono(item.business_name)) + "</span>";
      }
      coupon.hidden = false;
      coupon.setAttribute("aria-hidden", "false");
      document.documentElement.classList.add("deals-coupon-open");
      document.body.style.overflow = "hidden";
      var closeBtn = coupon.querySelector("[data-coupon-close]");
      if (closeBtn) closeBtn.focus();
      track(item.id, "tap");
    }

    if (coupon) {
      coupon.addEventListener("click", function (ev) {
        if (ev.target === coupon) closeCoupon();
      });
      var closeBtn = coupon.querySelector("[data-coupon-close]");
      if (closeBtn) closeBtn.addEventListener("click", closeCoupon);
      document.addEventListener("keydown", function (ev) {
        if (ev.key === "Escape" && !coupon.hidden) {
          ev.preventDefault();
          closeCoupon();
        }
      });
    }

    function render() {
      var rows = visible();
      setPressed();
      grid.innerHTML = "";
      if (status) {
        status.textContent = rows.length
          ? (rows.length === 1 ? "1 deal" : rows.length + " deals")
          : "";
      }
      if (!rows.length) {
        grid.hidden = true;
        if (empty) empty.hidden = false;
        return;
      }
      grid.hidden = false;
      if (empty) empty.hidden = true;
      rows.forEach(function (d) {
        var li = document.createElement("li");
        var featured = d.featured ? " deals-card--featured" : "";
        var badges = "";
        if (d.featured) badges += '<span class="deals-badge deals-badge--sponsor">Sponsor</span>';
        if (d.new_this_week) badges += '<span class="deals-badge deals-badge--new">New This Week</span>';
        var site = d.website
          ? ' <a href="' + esc(d.website) + '" rel="noopener noreferrer" target="_blank">' + esc(d.business_name) + "</a>"
          : esc(d.business_name);
        li.innerHTML =
          '<article class="deals-card' + featured + '" data-deal-id="' + d.id + '">' +
          '<div class="deals-card__top">' + logoHtml(d, "deals-logo") +
          '<div class="deals-badges">' + badges + "</div></div>" +
          '<h2 class="deals-card__offer">' + esc(d.offer_headline) + "</h2>" +
          '<p class="deals-card__biz">' + site + "</p>" +
          '<p class="deals-card__meta">' + esc(d.town_label) + " · " + esc(d.category_label) + "</p>" +
          '<p class="deals-card__expires">Expires ' + esc(fmtDate(d.end_date)) + "</p>" +
          (d.offer_details ? '<p class="deals-card__fine">' + esc(d.offer_details) + "</p>" : '<p class="deals-card__fine" hidden></p>') +
          '<button type="button" class="btn btn--gold deals-card__cta" data-open-coupon="' + d.id + '">Show at Register</button>' +
          "</article>";
        grid.appendChild(li);
      });
      var btns = grid.querySelectorAll("[data-open-coupon]");
      for (var b = 0; b < btns.length; b++) {
        btns[b].addEventListener("click", function (ev) {
          var id = Number(ev.currentTarget.getAttribute("data-open-coupon") || 0);
          openCoupon(byId(id));
        });
      }
      observeViews();
    }

    var chips = document.querySelectorAll(".deals-chip");
    for (var c = 0; c < chips.length; c++) {
      chips[c].addEventListener("click", function (ev) {
        var btn = ev.currentTarget;
        if (btn.getAttribute("data-town")) town = btn.getAttribute("data-town");
        if (btn.getAttribute("data-category")) category = btn.getAttribute("data-category");
        var url = new URL(window.location.href);
        if (town === "all") url.searchParams.delete("town"); else url.searchParams.set("town", town);
        if (category === "all") url.searchParams.delete("category"); else url.searchParams.set("category", category);
        history.replaceState({}, "", url.pathname + url.search + url.hash);
        render();
      });
    }

    function openFromHash() {
      var h = (window.location.hash || "").replace(/^#/, "");
      var m = h.match(/^coupon-(\d+)$/);
      if (m) openCoupon(byId(Number(m[1])));
    }

    if (window.FVDD_DEALS && window.FVDD_DEALS.length) {
      all = window.FVDD_DEALS;
      render();
      openFromHash();
      return;
    }

    fetch("/api/deals.php?action=list", { credentials: "same-origin", headers: { Accept: "application/json" } })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        all = (data && data.items) || [];
        render();
      })
      .catch(function () {
        all = [];
        render();
      });
  });
})();
