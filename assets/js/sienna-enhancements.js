/**
 * Leafs & Thread — Sienna Accessibility Enhancements
 * Implements the 4 features whose UI toggles exist in sienna-accessibility.umd.js
 * but have no runtime handler in Sienna's bundle:
 *   1. Screen Reader (also enabled by Blind Profile)
 *   2. Image Tooltips (also enabled by Blind Profile)
 *   3. Hide Images (also enabled by ADHD Friendly Profile)
 *   4. Super Focus (also enabled by Motor Impaired Profile)
 */
(() => {
  "use strict";

  const STORAGE_KEY = "asw-user-settings";
  const DARK_MODE_KEY = "lt-dark-mode";
  const root = document.documentElement;

  const state = {
    screenReader: false,
    imageTooltips: false,
    hideImages: false,
    superFocus: false,
    darkMode: false,
    lang: "en",
  };

  /* ---------- Warm Botanical Dark Mode ---------- */
  function readDarkMode() {
    try {
      return localStorage.getItem(DARK_MODE_KEY) === "1";
    } catch (_) {
      return false;
    }
  }

  function saveDarkMode(enabled) {
    try {
      localStorage.setItem(DARK_MODE_KEY, enabled ? "1" : "0");
    } catch (_) {
      /* ignore storage restrictions */
    }
  }

  function syncDarkModeUI() {
    const btn = document.getElementById("ltAswDarkModeBtn");
    if (!btn) return;
    btn.classList.toggle("is-active", state.darkMode);
    btn.setAttribute("aria-pressed", state.darkMode ? "true" : "false");
    const statusText = btn.querySelector(".lt-asw-dark-desc");
    if (statusText) {
      statusText.textContent = state.darkMode
        ? "Warm night-moss theme active. Click to switch to light."
        : "Warm botanical dark theme for low-light comfort.";
    }
  }

  function applyDarkMode(enabled, persist) {
    state.darkMode = Boolean(enabled);
    root.classList.toggle("lt-dark-mode", state.darkMode);
    root.style.colorScheme = state.darkMode ? "dark" : "light";

    const themeMeta = document.querySelector('meta[name="theme-color"]');
    if (themeMeta) {
      themeMeta.setAttribute("content", state.darkMode ? "#141712" : "#4B5320");
    }

    if (persist) {
      saveDarkMode(state.darkMode);
    }
    syncDarkModeUI();
  }

  // Apply saved dark mode as early as possible to minimize flash
  applyDarkMode(readDarkMode(), false);

  let activeSpokenEl = null;
  let tooltipEl = null;
  let srBarEl = null;
  let isReadingPage = false;

  /* ---------- Read Sienna Saved State ---------- */
  function readSiennaSettings() {
    let raw = null;
    try {
      raw = localStorage.getItem(STORAGE_KEY);
    } catch (_) {
      raw = null;
    }

    if (!raw) {
      const prefix = STORAGE_KEY + "=";
      const parts = document.cookie.split(";");
      for (let i = 0; i < parts.length; i++) {
        const part = parts[i].trim();
        if (part.startsWith(prefix)) {
          raw = decodeURIComponent(part.slice(prefix.length));
          break;
        }
      }
    }

    if (!raw) return { lang: "en", states: {} };
    try {
      const parsed = JSON.parse(raw);
      return {
        lang: parsed.lang || "en",
        states: parsed.states || {},
      };
    } catch (_) {
      return { lang: "en", states: {} };
    }
  }

  function isInsideSienna(el) {
    return !!(
      el &&
      el.closest &&
      el.closest(".asw-widget, .asw-menu, .asw-structure-modal, .asw-structure-overlay, #ltSrBar, #ltImageTooltip")
    );
  }

  /* ---------- Speech Synthesis Helpers ---------- */
  function clearSpeakingHighlight() {
    if (activeSpokenEl) {
      activeSpokenEl.classList.remove("lt-sr-speaking");
      activeSpokenEl = null;
    }
  }

  function stopSpeaking() {
    isReadingPage = false;
    clearSpeakingHighlight();
    if ("speechSynthesis" in window) {
      window.speechSynthesis.cancel();
    }
    updateSrBar();
  }

  function speakText(text, highlightEl) {
    if (!("speechSynthesis" in window)) return;
    const clean = (text || "").replace(/\s+/g, " ").trim();
    if (!clean) return;

    window.speechSynthesis.cancel();
    clearSpeakingHighlight();

    const utterance = new SpeechSynthesisUtterance(clean);
    utterance.lang = state.lang || "en";
    const voices = window.speechSynthesis.getVoices();
    if (voices && voices.length) {
      const match = voices.find((v) => v.lang && v.lang.toLowerCase().startsWith(utterance.lang.toLowerCase()));
      if (match) utterance.voice = match;
    }

    if (highlightEl && highlightEl.classList) {
      activeSpokenEl = highlightEl;
      activeSpokenEl.classList.add("lt-sr-speaking");
    }

    utterance.onend = () => {
      isReadingPage = false;
      clearSpeakingHighlight();
      updateSrBar();
    };
    utterance.onerror = () => {
      isReadingPage = false;
      clearSpeakingHighlight();
      updateSrBar();
    };

    window.speechSynthesis.speak(utterance);
  }

  function getAccessibleLabel(el) {
    if (!el || el.nodeType !== 1) return "";

    if (el.tagName === "IMG") {
      const alt = (el.getAttribute("alt") || "").trim();
      return alt ? `Image: ${alt}` : "Image";
    }

    const ariaLabel = (el.getAttribute("aria-label") || "").trim();
    if (ariaLabel) return ariaLabel;

    if (el.tagName === "INPUT" || el.tagName === "TEXTAREA" || el.tagName === "SELECT") {
      const id = el.getAttribute("id");
      const labelEl = id ? document.querySelector(`label[for="${CSS.escape(id)}"]`) : el.closest("label");
      const labelText = labelEl ? labelEl.innerText.trim() : el.getAttribute("placeholder") || el.name || "Input field";
      const val = el.tagName === "SELECT"
        ? (el.options[el.selectedIndex]?.text || "")
        : (el.type === "password" ? "password hidden" : el.value || "");
      return val ? `${labelText}: ${val}` : labelText;
    }

    const text = (el.innerText || el.textContent || "").replace(/\s+/g, " ").trim();
    if (text) return text.slice(0, 600);

    const img = el.querySelector && el.querySelector("img[alt]");
    if (img && img.alt.trim()) return `Image: ${img.alt.trim()}`;

    return (el.getAttribute("title") || "").trim();
  }

  function findReadableTarget(target) {
    if (!target || target.nodeType !== 1 || isInsideSienna(target)) return null;
    if (target.tagName === "IMG") return target;

    const preferred = target.closest(
      "a, button, input, select, textarea, summary, h1, h2, h3, h4, h5, h6, p, li, dt, dd, td, th, figcaption, label, [role='button'], [role='status']"
    );
    if (preferred && !isInsideSienna(preferred)) return preferred;

    return target;
  }

  /* ---------- Screen Reader Mini Control Bar ---------- */
  function ensureSrBar() {
    if (srBarEl) return srBarEl;
    srBarEl = document.createElement("div");
    srBarEl.id = "ltSrBar";
    srBarEl.className = "lt-sr-bar";
    srBarEl.setAttribute("role", "region");
    srBarEl.setAttribute("aria-label", "Screen reader controls");
    srBarEl.innerHTML = `
      <span class="lt-sr-badge">Screen Reader On</span>
      <button type="button" class="lt-sr-action" data-sr-action="read">Read Page</button>
      <button type="button" class="lt-sr-action lt-sr-stop" data-sr-action="stop">Stop</button>
    `;

    srBarEl.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-sr-action]");
      if (!btn) return;
      const action = btn.dataset.srAction;
      if (action === "stop") {
        stopSpeaking();
      } else if (action === "read") {
        const main = document.querySelector("main") || document.body;
        const text = (main.innerText || "").replace(/\s+/g, " ").trim();
        if (text) {
          isReadingPage = true;
          updateSrBar();
          speakText(text.slice(0, 4000), null);
        }
      }
    });

    document.body.appendChild(srBarEl);
    return srBarEl;
  }

  function updateSrBar() {
    if (!state.screenReader) {
      if (srBarEl) srBarEl.hidden = true;
      return;
    }
    const bar = ensureSrBar();
    bar.hidden = false;
    const readBtn = bar.querySelector('[data-sr-action="read"]');
    if (readBtn) {
      readBtn.textContent = isReadingPage ? "Reading..." : "Read Page";
    }
  }

  /* ---------- Screen Reader Event Listeners ---------- */
  function onSrClick(e) {
    if (!state.screenReader) return;
    if (isInsideSienna(e.target)) return;
    const target = findReadableTarget(e.target);
    if (!target) return;
    const text = getAccessibleLabel(target);
    if (text) speakText(text, target);
  }

  function onSrFocus(e) {
    if (!state.screenReader) return;
    if (isInsideSienna(e.target)) return;
    const target = findReadableTarget(e.target);
    if (!target) return;
    const text = getAccessibleLabel(target);
    if (text) speakText(text, target);
  }

  function onSrKeydown(e) {
    if (!state.screenReader) return;
    if (e.key === "Escape") {
      stopSpeaking();
    }
  }

  /* ---------- Image Tooltips ---------- */
  function ensureTooltip() {
    if (tooltipEl) return tooltipEl;
    tooltipEl = document.createElement("div");
    tooltipEl.id = "ltImageTooltip";
    tooltipEl.className = "lt-img-tooltip";
    tooltipEl.setAttribute("role", "tooltip");
    tooltipEl.hidden = true;
    document.body.appendChild(tooltipEl);
    return tooltipEl;
  }

  function positionTooltip(x, y) {
    if (!tooltipEl || tooltipEl.hidden) return;
    const pad = 14;
    const rect = tooltipEl.getBoundingClientRect();
    let left = x + pad;
    let top = y + pad;

    if (left + rect.width > window.innerWidth - 12) {
      left = Math.max(12, x - rect.width - pad);
    }
    if (top + rect.height > window.innerHeight - 12) {
      top = Math.max(12, y - rect.height - pad);
    }

    tooltipEl.style.left = `${left}px`;
    tooltipEl.style.top = `${top}px`;
  }

  function showImageTooltip(img, x, y) {
    const tip = ensureTooltip();
    const alt = (img.getAttribute("alt") || "").trim();
    tip.textContent = alt || "Decorative image (no description)";
    tip.hidden = false;
    positionTooltip(x, y);
  }

  function hideImageTooltip() {
    if (tooltipEl) tooltipEl.hidden = true;
  }

  function onTooltipPointerOver(e) {
    if (!state.imageTooltips) return;
    const img = e.target && e.target.closest ? e.target.closest("img") : null;
    if (!img || isInsideSienna(img)) return;
    showImageTooltip(img, e.clientX, e.clientY);
  }

  function onTooltipPointerMove(e) {
    if (!state.imageTooltips || !tooltipEl || tooltipEl.hidden) return;
    const img = e.target && e.target.closest ? e.target.closest("img") : null;
    if (!img || isInsideSienna(img)) {
      hideImageTooltip();
      return;
    }
    positionTooltip(e.clientX, e.clientY);
  }

  function onTooltipPointerOut(e) {
    if (!state.imageTooltips) return;
    if (e.target && e.target.tagName === "IMG") {
      hideImageTooltip();
    }
  }

  function onTooltipFocusIn(e) {
    if (!state.imageTooltips) return;
    if (isInsideSienna(e.target)) return;
    const img = e.target.tagName === "IMG" ? e.target : e.target.querySelector && e.target.querySelector("img");
    if (!img) return;
    const rect = img.getBoundingClientRect();
    showImageTooltip(img, rect.left + rect.width / 2, rect.bottom);
  }

  function onTooltipFocusOut() {
    if (state.imageTooltips) hideImageTooltip();
  }

  /* ---------- Apply & Sync All 4 Features ---------- */
  function syncFromSienna() {
    const saved = readSiennaSettings();
    const s = saved.states || {};

    const nextScreenReader = Boolean(s["screen-reader"]);
    const nextImageTooltips = Boolean(s["image-tooltips"]);
    const nextHideImages = Boolean(s["hide-images"]);
    const nextSuperFocus = Boolean(s["super-focus"]);

    state.lang = saved.lang || "en";

    if (state.screenReader && !nextScreenReader) {
      stopSpeaking();
    }
    state.screenReader = nextScreenReader;
    root.classList.toggle("lt-asw-screen-reader", state.screenReader);
    updateSrBar();

    if (state.imageTooltips && !nextImageTooltips) {
      hideImageTooltip();
    }
    state.imageTooltips = nextImageTooltips;
    root.classList.toggle("lt-asw-image-tooltips", state.imageTooltips);

    state.hideImages = nextHideImages;
    root.classList.toggle("lt-asw-hide-images", state.hideImages);

    state.superFocus = nextSuperFocus;
    root.classList.toggle("lt-asw-super-focus", state.superFocus);
  }

  function scheduleSync() {
    window.setTimeout(syncFromSienna, 30);
  }

  /* ---------- Enhance Sienna Menu UI (Language Dropdown + Dark Mode) ---------- */
  function enhanceSiennaMenu() {
    const menu = document.querySelector(".asw-menu");
    if (!menu) return;

    // 1. Upgrade Language Dropdown UI
    const select = menu.querySelector("select.asw-select");
    if (select && !select.dataset.ltEnhanced) {
      select.dataset.ltEnhanced = "1";
      const langCard = select.closest(".asw-card") || select.parentElement;
      if (langCard) {
        langCard.classList.add("lt-asw-lang-card");

        if (!langCard.querySelector(".lt-asw-lang-header")) {
          const header = document.createElement("div");
          header.className = "lt-asw-lang-header";
          header.innerHTML =
            '<span class="lt-asw-lang-icon" aria-hidden="true">' +
              '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' +
                '<circle cx="12" cy="12" r="10"/>' +
                '<line x1="2" y1="12" x2="22" y2="12"/>' +
                '<path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>' +
              '</svg>' +
            '</span>' +
            '<span class="asw-card-title lt-asw-lang-title">Language</span>';
          select.parentElement.insertBefore(header, select);
        }

        if (!select.parentElement.classList.contains("lt-asw-select-wrap")) {
          const wrap = document.createElement("div");
          wrap.className = "lt-asw-select-wrap";
          select.parentElement.insertBefore(wrap, select);
          wrap.appendChild(select);

          const chevron = document.createElement("span");
          chevron.className = "lt-asw-select-chevron";
          chevron.setAttribute("aria-hidden", "true");
          chevron.innerHTML =
            '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
              '<polyline points="5 8 10 13 15 8"/>' +
            '</svg>';
          wrap.appendChild(chevron);
        }
      }
    }

    // 2. Inject Aesthetic Dark Mode Card right below Language Card
    if (!menu.querySelector("#ltAswAppearanceCard")) {
      const langCard = select ? (select.closest(".asw-card") || select.parentElement) : null;
      const host = langCard ? langCard.parentElement : (menu.querySelector(".asw-menu-content") || menu);
      if (host) {
        const card = document.createElement("div");
        card.id = "ltAswAppearanceCard";
        card.className = "asw-card lt-asw-appearance-card";
        card.innerHTML =
          '<div class="asw-card-title lt-asw-appearance-title">Appearance</div>' +
          '<button type="button" id="ltAswDarkModeBtn" class="lt-asw-dark-btn" aria-pressed="false">' +
            '<span class="lt-asw-dark-icon" aria-hidden="true">' +
              '<svg class="lt-icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' +
                '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>' +
              '</svg>' +
              '<svg class="lt-icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' +
                '<circle cx="12" cy="12" r="4"/>' +
                '<path d="M12 2v2"/><path d="M12 20v2"/>' +
                '<path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/>' +
                '<path d="M2 12h2"/><path d="M20 12h2"/>' +
                '<path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/>' +
              '</svg>' +
            '</span>' +
            '<span class="lt-asw-dark-copy">' +
              '<span class="lt-asw-dark-label">Dark Mode</span>' +
              '<span class="lt-asw-dark-desc">Warm botanical dark theme for low-light comfort.</span>' +
            '</span>' +
            '<span class="lt-asw-dark-toggle" aria-hidden="true"></span>' +
          '</button>';

        if (langCard && langCard.parentElement === host) {
          langCard.insertAdjacentElement("afterend", card);
        } else {
          host.insertBefore(card, host.firstChild);
        }

        const darkBtn = card.querySelector("#ltAswDarkModeBtn");
        if (darkBtn) {
          darkBtn.addEventListener("click", (e) => {
            e.stopPropagation();
            applyDarkMode(!state.darkMode, true);
          });
        }
        syncDarkModeUI();
      }
    }
  }

  /* ---------- Init ---------- */
  function init() {
    syncFromSienna();
    applyDarkMode(readDarkMode(), false);
    enhanceSiennaMenu();

    // Watch for Sienna widget mounting / re-rendering its menu
    if ("MutationObserver" in window && document.body) {
      const observer = new MutationObserver(() => {
        if (document.querySelector(".asw-menu") && !document.querySelector("#ltAswAppearanceCard")) {
          enhanceSiennaMenu();
        }
      });
      observer.observe(document.body, { childList: true, subtree: true });
    }

    // Sync whenever the user clicks any button/profile/reset inside Sienna's menu
    document.addEventListener(
      "click",
      (e) => {
        if (!e.target || !e.target.closest) return;
        if (e.target.closest(".asw-menu-reset, .asw-menu-reset-footer-btn")) {
          applyDarkMode(false, true);
        }
        if (e.target.closest(".asw-menu, .asw-widget")) {
          scheduleSync();
          window.setTimeout(enhanceSiennaMenu, 40);
        }
      },
      true
    );

    // Cross-tab synchronization
    window.addEventListener("storage", (e) => {
      if (e.key === STORAGE_KEY) syncFromSienna();
      if (e.key === DARK_MODE_KEY) applyDarkMode(e.newValue === "1", false);
    });

    // Screen reader listeners
    document.addEventListener("click", onSrClick, false);
    document.addEventListener("focusin", onSrFocus, false);
    document.addEventListener("keydown", onSrKeydown, false);

    // Image tooltip listeners
    document.addEventListener("pointerover", onTooltipPointerOver, true);
    document.addEventListener("pointermove", onTooltipPointerMove, true);
    document.addEventListener("pointerout", onTooltipPointerOut, true);
    document.addEventListener("focusin", onTooltipFocusIn, true);
    document.addEventListener("focusout", onTooltipFocusOut, true);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();

