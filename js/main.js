(() => {
  "use strict";

  /* External links open in a new tab; same-site, relative, hash, and PDF links stay here. */
  function isExternalHref(href) {
    if (!href) return false;
    const value = String(href).trim();
    if (/^(#|mailto:|tel:|javascript:)/i.test(value)) return false;
    let url;
    try {
      url = new URL(value, window.location.href);
    } catch (_) {
      return false;
    }
    if (url.protocol !== "http:" && url.protocol !== "https:") return false;
    const host = url.hostname.replace(/^www\./i, "").toLowerCase();
    const here = window.location.hostname.replace(/^www\./i, "").toLowerCase();
    return host !== here;
  }

  function markExternalLinks(root) {
    const scope = root && root.querySelectorAll ? root : document;
    const nodes = [];
    if (root && root.nodeType === 1 && root.matches && root.matches("a[href]")) nodes.push(root);
    scope.querySelectorAll("a[href]").forEach((a) => nodes.push(a));
    nodes.forEach((a) => {
      if (!isExternalHref(a.getAttribute("href"))) return;
      a.setAttribute("target", "_blank");
      const rel = new Set((a.getAttribute("rel") || "").split(/\s+/).filter(Boolean));
      rel.add("noopener");
      rel.add("noreferrer");
      a.setAttribute("rel", Array.from(rel).join(" "));
    });
  }

  markExternalLinks(document);
  if (typeof MutationObserver === "function") {
    const mo = new MutationObserver((mutations) => {
      mutations.forEach((m) => {
        m.addedNodes.forEach((n) => {
          if (n.nodeType !== 1) return;
          markExternalLinks(n);
        });
      });
    });
    mo.observe(document.documentElement, { childList: true, subtree: true });
  }

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const cfg = window.FV_CONFIG || {};

  /* ---------- Header / nav ---------- */
  const header = $(".site-header");
  const nav = $(".nav");
  const toggle = $(".nav-toggle");

  const onScroll = () => {
    if (!header) return;
    header.classList.toggle("is-scrolled", window.scrollY > 24);
  };
  onScroll();
  window.addEventListener("scroll", onScroll, { passive: true });

  const closeNav = () => {
    if (!nav || !toggle) return;
    nav.classList.remove("is-open");
    toggle.setAttribute("aria-expanded", "false");
  };

  if (toggle && nav) {
    toggle.addEventListener("click", () => {
      const open = toggle.getAttribute("aria-expanded") === "true";
      toggle.setAttribute("aria-expanded", String(!open));
      nav.classList.toggle("is-open", !open);
    });
    nav.querySelectorAll("a").forEach((a) => a.addEventListener("click", closeNav));
    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape") closeNav();
    });
  }

  /* ---------- Scroll reveal ---------- */
  const revealEls = $$(".reveal");
  if (revealEls.length && !window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
    const io = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (entry.isIntersecting) {
            entry.target.classList.add("is-visible");
            io.unobserve(entry.target);
          }
        });
      },
      { threshold: 0.12, rootMargin: "0px 0px -40px 0px" }
    );
    revealEls.forEach((el) => io.observe(el));
  } else {
    revealEls.forEach((el) => el.classList.add("is-visible"));
  }

  /* ---------- Manifest: latest edition + archive ---------- */
  const setText = (id, value) => {
    const el = document.getElementById(id);
    if (el && value != null) el.textContent = value;
  };

  function renderArchive(manifest) {
    const list = document.getElementById("archive-list");
    if (!list || !manifest || !Array.isArray(manifest.editions)) return;
    const items = manifest.editions.slice();
    if (!items.length) {
      list.innerHTML = "<li class=\"edition-empty\">No editions have been published yet.</li>";
      return;
    }
    list.innerHTML = items
      .map((ed) => {
        const current = ed.isLatest;
        const href = ed.url || (current && manifest.latest?.downloadUrl) || "latest.pdf";
        const badge = current ? `<span class="edition__badge">Today</span>` : "";
        const note = !current && ed.edition && ed.edition !== "v1"
          ? `<p class="edition__note">${escapeHtml(ed.edition)} · earlier edition</p>`
          : !current && items[0] && ed.date === items[0].date
            ? `<p class="edition__note">Earlier edition</p>`
            : "";
        return `
          <li>
            <a class="edition${current ? " is-current" : ""}" href="${escapeAttr(href)}" download>
              <div>
                <h3 class="edition__title">${escapeHtml(ed.dateLabel || ed.date)}${badge}</h3>
                ${note}
              </div>
              <p class="edition__meta">${ed.pages} pages · ${escapeHtml(ed.sizeLabel)}</p>
              <p class="edition__cta">Download PDF <span aria-hidden="true">↓</span></p>
            </a>
          </li>`;
      })
      .join("");
  }

  function applyLatest(manifest) {
    const latest = manifest.latest;
    if (!latest) return;
    /* Hero fields are optional: the homepage may not render #edition-date,
       #edition-meta, or #edition-cover. */
    const dateEl = document.getElementById("edition-date");
    if (dateEl) {
      dateEl.textContent = latest.dateLabel || latest.date;
      if (latest.date) dateEl.setAttribute("datetime", latest.date);
    }
    const metaEl = document.getElementById("edition-meta");
    if (metaEl) {
      const meta = [latest.pages != null ? `${latest.pages} pages` : null, latest.sizeLabel]
        .filter(Boolean)
        .join(" · ");
      if (meta) metaEl.textContent = meta;
    }
    const latestUrl = latest.url || latest.downloadUrl || "latest.pdf";
    $$('a[data-download="latest"]').forEach((a) => {
      a.setAttribute("href", latestUrl);
    });
    /* Section cards link to static pages in sections/ (built by build_web.py);
       they are plain hrefs in index.html and are not rewritten here. */
    const cover = document.getElementById("edition-cover");
    if (cover && latest.dateLabel) {
      cover.setAttribute("alt", `Cover of the Fox Valley Daily Digest for ${latest.dateLabel}`);
    }
  }

  fetch("/manifest.json", { cache: "no-store" })
    .then((res) => {
      if (!res.ok) throw new Error("manifest missing");
      return res.json();
    })
    .then((manifest) => {
      applyLatest(manifest);
      renderArchive(manifest);
    })
    .catch(() => {
      /* Hard-coded fallback in the HTML already describes the current edition. */
    });

  /* ---------- Comment form ---------- */
  const form = document.getElementById("comment-form");
  if (form) {
    const status = document.getElementById("form-status");
    const submitBtn = form.querySelector("[type='submit']");
    const fields = {
      name: form.querySelector("#name"),
      email: form.querySelector("#email"),
      message: form.querySelector("#message"),
      honey: form.querySelector("[name='_honey']"),
    };

    const emailOk = (value) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);

    const isPlaceholderEmail = (value) =>
      !value || /YOUR_EMAIL|example\.com|placeholder/i.test(value);

    function showFieldError(input, message) {
      const field = input.closest(".field");
      const err = field && field.querySelector(".field-error");
      if (field) field.classList.toggle("is-invalid", Boolean(message));
      if (err) {
        err.hidden = !message;
        err.textContent = message || "";
      }
      input.setAttribute("aria-invalid", message ? "true" : "false");
    }

    function validate() {
      let ok = true;
      const name = fields.name.value.trim();
      const email = fields.email.value.trim();
      const message = fields.message.value.trim();

      if (name.length < 2) {
        showFieldError(fields.name, "Please enter your name.");
        ok = false;
      } else {
        showFieldError(fields.name, "");
      }

      if (!emailOk(email)) {
        showFieldError(fields.email, "Please enter a valid email address.");
        ok = false;
      } else {
        showFieldError(fields.email, "");
      }

      if (message.length < 10) {
        showFieldError(fields.message, "Please write a comment of at least 10 characters.");
        ok = false;
      } else if (message.length > 4000) {
        showFieldError(fields.message, "Please keep your comment under 4,000 characters.");
        ok = false;
      } else {
        showFieldError(fields.message, "");
      }

      const agree = form.querySelector('.legal-agree__input[name="legal_agree"]');
      const agreeWrap = form.querySelector(".legal-agree");
      const agreeErr = agreeWrap && agreeWrap.querySelector(".legal-agree__error");
      if (agree && !agree.checked) {
        if (agreeWrap) agreeWrap.classList.add("is-error");
        if (agreeErr) agreeErr.hidden = false;
        agree.setAttribute("aria-invalid", "true");
        ok = false;
      } else if (agree) {
        if (agreeWrap) agreeWrap.classList.remove("is-error");
        if (agreeErr) agreeErr.hidden = true;
        agree.removeAttribute("aria-invalid");
      }
      return ok;
    }

    // Branded card (Dec. 1, 2026): live character count + a thank-you panel.
    const card = form.closest(".fvc-card");
    const counter = form.querySelector("[data-fvc-count]");
    const thanks = card && card.querySelector(".fvc-thanks");
    if (counter) {
      const upd = () => { counter.textContent = fields.message.value.length.toLocaleString(); };
      fields.message.addEventListener("input", upd);
      upd();
    }
    function showThanks() {
      if (!card || !thanks) return;
      form.hidden = true;
      thanks.hidden = false;
      thanks.focus();
    }
    const again = thanks && thanks.querySelector(".fvc-again");
    if (again) {
      again.addEventListener("click", () => {
        thanks.hidden = true;
        form.hidden = false;
        setStatus("", "");
        if (counter) counter.textContent = "0";
        fields.name.focus();
      });
    }

    ["name", "email", "message"].forEach((key) => {
      fields[key].addEventListener("input", () => {
        if (fields[key].closest(".field")?.classList.contains("is-invalid")) validate();
      });
    });

    function setStatus(type, text) {
      if (!status) return;
      status.className = "form-status" + (type ? ` is-${type}` : "");
      status.textContent = text;
    }

    // Mailto fallback the reader clicks (never opened automatically; Dec. 1, 2026).
    const FALLBACK_TO = "feedback@foxvalleydailydigest.com";
    function mailtoHref(payload) {
      const subject = encodeURIComponent(cfg.FORM_SUBJECT || "Fox Valley Daily Digest — reader comment");
      const body = encodeURIComponent(`Name: ${payload.name}\nEmail: ${payload.email}\n\n${payload.message}`);
      return `mailto:${FALLBACK_TO}?subject=${subject}&body=${body}`;
    }
    function showFallback(payload, lead) {
      if (!status) return;
      status.className = "form-status is-error fvc-fallback";
      status.textContent = "";
      const p = document.createElement("span");
      p.textContent = lead + " ";
      const a = document.createElement("a");
      a.href = mailtoHref(payload);
      a.className = "fvc-mailto";
      a.textContent = `Email your note to ${FALLBACK_TO}`;
      status.append(p, a, document.createTextNode(" (it opens your email app with your note filled in)."));
    }

    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      setStatus("", "");

      // Honeypot: fail quietly so bots think it worked.
      if (fields.honey && fields.honey.value.trim()) {
        setStatus("success", "Thank you. Your comment is on its way to Paul.");
        form.reset();
        return;
      }
      if (!validate()) {
        setStatus("error", "Please fix the highlighted fields and try again.");
        const firstInvalid = form.querySelector(".is-invalid input, .is-invalid textarea");
        if (firstInvalid) firstInvalid.focus();
        return;
      }

      const now = new Date();
      const payload = {
        name: fields.name.value.trim(),
        email: fields.email.value.trim(),
        message: fields.message.value.trim(),
        legal_agree: "1",
        legal_agreed_at: now.toISOString(),
        legal_effective: "2026-12-01",
        _subject: cfg.FORM_SUBJECT || "Fox Valley Daily Digest — reader comment",
        _template: "table",
        _captcha: "false",
        _honey: "",
      };

      const endpoint = (cfg.FORM_ENDPOINT || "").trim();
      if (!endpoint) {
        showFallback(payload, "Our comment form isn’t connected right now.");
        return;
      }

      submitBtn.disabled = true;
      const prevLabel = submitBtn.textContent;
      submitBtn.textContent = "Sending…";

      // 15-second limit: if FormSubmit doesn't answer, offer the email fallback.
      const ctrl = typeof AbortController === "function" ? new AbortController() : null;
      const timer = ctrl ? setTimeout(() => ctrl.abort(), 15000) : null;
      try {
        const res = await fetch(endpoint, {
          signal: ctrl ? ctrl.signal : undefined,
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
          },
          body: JSON.stringify(payload),
        });
        let data = {};
        try {
          data = await res.json();
        } catch (_) {
          data = {};
        }
        if (/activat/i.test(data.message || "")) {
          setStatus("error", "The comment form is being set up and will be ready shortly. Please try again later.");
          return;
        }
        if (!res.ok || data.success === "false" || data.success === false) {
          throw new Error(data.message || "Request failed");
        }
        setStatus("success", "Thank you. Your comment is on its way to Paul.");
        form.reset();
        showThanks();
      } catch (err) {
        const timedOut = err && err.name === "AbortError";
        showFallback(
          payload,
          timedOut
            ? "Sorry, our comment form is taking too long to answer. Your note is still here."
            : "Sorry, our comment form couldn’t send your note just now. It’s still here."
        );
      } finally {
        if (timer) clearTimeout(timer);
        submitBtn.disabled = false;
        submitBtn.textContent = prevLabel;
      }
    });
  }

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }
  function escapeAttr(value) {
    return escapeHtml(value).replace(/'/g, "&#39;");
  }

  /* Equalize all nine "Your morning, section by section" cards to the
     tallest card (same width already comes from the grid columns).
     grid-auto-rows: 1fr alone cannot equalize implicit rows when the
     grid's height is auto, so measure and set a pixel row height.
     Without JS, cards still stretch evenly within each row. */
  function equalizeInsideCards() {
    var grid = document.querySelector(".inside-grid");
    if (!grid) return;
    var cards = grid.querySelectorAll(":scope > .inside-card");
    if (!cards.length) return;
    grid.style.gridAutoRows = "auto";
    var i;
    for (i = 0; i < cards.length; i++) {
      cards[i].style.minHeight = "";
      cards[i].style.height = "";
    }
    void grid.offsetHeight;
    var max = 0;
    for (i = 0; i < cards.length; i++) {
      max = Math.max(max, cards[i].offsetHeight);
    }
    if (max > 0) {
      var value = Math.round(max) + "px";
      if (grid.style.gridAutoRows !== value) {
        grid.style.gridAutoRows = value;
      }
    }
  }

  var insideEqTimer = 0;
  function scheduleEqualizeInsideCards() {
    if (insideEqTimer) window.clearTimeout(insideEqTimer);
    insideEqTimer = window.setTimeout(function () {
      insideEqTimer = 0;
      equalizeInsideCards();
    }, 80);
  }

  if (document.querySelector(".inside-grid")) {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", equalizeInsideCards);
    } else {
      equalizeInsideCards();
    }
    window.addEventListener("load", equalizeInsideCards);
    window.addEventListener("resize", scheduleEqualizeInsideCards);
    if (document.fonts && document.fonts.ready) {
      document.fonts.ready.then(scheduleEqualizeInsideCards).catch(function () {});
    }
    if (typeof ResizeObserver === "function") {
      var roGrid = document.querySelector(".inside-grid");
      if (roGrid) {
        var ro = new ResizeObserver(function () { scheduleEqualizeInsideCards(); });
        ro.observe(roGrid);
        var roCards = roGrid.querySelectorAll(":scope > .inside-card");
        for (var c = 0; c < roCards.length; c++) ro.observe(roCards[c]);
      }
    }
  }

  /* Re-align #hash targets after load and late layout shifts (Paul, Dec. 4, 2026).
     scroll-margin-top keeps the target just below the sticky header and city tabs.
     Pulse and road fetches can expand content above the target after the first
     scroll, so keep re-pinning for a short window. Stop if the reader scrolls. */
  var pinUntil = 0;
  var userMoved = false;
  function pinHashTarget() {
    var id = (location.hash || "").replace(/^#/, "");
    if (!id) return;
    var el = document.getElementById(id);
    if (!el || typeof el.scrollIntoView !== "function") return;
    el.scrollIntoView({ block: "start", behavior: "auto" });
  }
  function pinIfFresh() {
    if (!location.hash || userMoved || Date.now() > pinUntil) return;
    pinHashTarget();
  }
  function pinHashSoon() {
    userMoved = false;
    pinUntil = Date.now() + 2800;
    pinHashTarget();
    setTimeout(pinIfFresh, 200);
    setTimeout(pinIfFresh, 800);
    setTimeout(pinIfFresh, 1600);
    setTimeout(pinIfFresh, 2400);
  }
  function markUserMoved() { userMoved = true; }
  window.addEventListener("wheel", markUserMoved, { passive: true });
  window.addEventListener("touchmove", markUserMoved, { passive: true });
  window.addEventListener("keydown", function (e) {
    var k = e.key;
    if (k === "ArrowDown" || k === "ArrowUp" || k === "PageDown" || k === "PageUp" || k === "Home" || k === "End" || k === " ") markUserMoved();
  });
  if (typeof ResizeObserver === "function") {
    var resizeTimer = null;
    var ro = new ResizeObserver(function () {
      if (!location.hash || userMoved || Date.now() > pinUntil) return;
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(pinIfFresh, 50);
    });
    if (document.documentElement) ro.observe(document.documentElement);
  }
  if (document.readyState === "complete") pinHashSoon();
  else window.addEventListener("load", pinHashSoon);
  window.addEventListener("hashchange", function () {
    requestAnimationFrame(pinHashSoon);
  });
})();
