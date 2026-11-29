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
  const root = document.documentElement;

  const state = {
    screenReader: false,
    imageTooltips: false,
    hideImages: false,
    superFocus: false,
    lang: "en",
  };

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

  /* ---------- Init ---------- */
  function init() {
    syncFromSienna();

    // Sync whenever the user clicks any button/profile/reset inside Sienna's menu
    document.addEventListener(
      "click",
      (e) => {
        if (e.target && e.target.closest && e.target.closest(".asw-menu, .asw-widget")) {
          scheduleSync();
        }
      },
      true
    );

    // Cross-tab synchronization
    window.addEventListener("storage", (e) => {
      if (e.key === STORAGE_KEY) syncFromSienna();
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

