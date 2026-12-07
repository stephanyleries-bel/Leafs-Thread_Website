/* =========================================================
   Leafs & Thread — Branded Confirmation & Prompt Dialog
   Replaces native browser confirm() / prompt() popups.
   ========================================================= */
(function () {
  "use strict";

  let overlay = null;
  let activeResolve = null;
  let activeMode = "confirm";
  let lastTriggerEl = null;

  function ensureModal() {
    if (overlay) return overlay;

    overlay = document.createElement("div");
    overlay.className = "lt-confirm-overlay";
    overlay.id = "ltConfirmModal";
    overlay.setAttribute("role", "dialog");
    overlay.setAttribute("aria-modal", "true");
    overlay.setAttribute("aria-labelledby", "ltConfirmTitle");
    overlay.setAttribute("aria-describedby", "ltConfirmMsg");
    overlay.hidden = true;

    overlay.innerHTML =
      '<div class="lt-confirm-card">' +
        '<div class="lt-confirm-icon" id="ltConfirmIcon" aria-hidden="true"></div>' +
        '<h3 class="lt-confirm-title" id="ltConfirmTitle">Confirm Action</h3>' +
        '<p class="lt-confirm-msg" id="ltConfirmMsg"></p>' +
        '<div class="lt-confirm-prompt" id="ltConfirmPromptWrap" hidden>' +
          '<label for="ltConfirmInput" id="ltConfirmPromptLabel">Reason</label>' +
          '<input type="text" id="ltConfirmInput" autocomplete="off">' +
        '</div>' +
        '<div class="lt-confirm-actions">' +
          '<button type="button" class="btn btn-outline lt-confirm-cancel" id="ltConfirmCancel">Cancel</button>' +
          '<button type="button" class="btn btn-primary lt-confirm-ok" id="ltConfirmOk">Confirm</button>' +
        '</div>' +
      '</div>';

    document.body.appendChild(overlay);

    const cancelBtn = overlay.querySelector("#ltConfirmCancel");
    const okBtn = overlay.querySelector("#ltConfirmOk");
    const inputEl = overlay.querySelector("#ltConfirmInput");

    const closeWith = (val) => {
      if (!activeResolve) return;
      const fn = activeResolve;
      activeResolve = null;
      overlay.hidden = true;
      if (lastTriggerEl && typeof lastTriggerEl.focus === "function") {
        lastTriggerEl.focus();
        lastTriggerEl = null;
      }
      fn(val);
    };

    cancelBtn.addEventListener("click", () => closeWith(overlay.dataset.mode === "prompt" ? null : false));
    okBtn.addEventListener("click", () => {
      if (overlay.dataset.mode === "prompt") {
        closeWith(inputEl.value.trim());
      } else {
        closeWith(true);
      }
    });

    overlay.addEventListener("click", (e) => {
      if (e.target === overlay) closeWith(overlay.dataset.mode === "prompt" ? null : false);
    });

    inputEl.addEventListener("keydown", (e) => {
      if (e.key === "Enter") {
        e.preventDefault();
        okBtn.click();
      }
    });

    document.addEventListener("keydown", (e) => {
      if (!overlay || overlay.hidden) return;
      if (e.key === "Escape") {
        e.stopPropagation();
        closeWith(overlay.dataset.mode === "prompt" ? null : false);
      } else if (e.key === "Tab") {
        const focusables = Array.from(
          overlay.querySelectorAll('button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])')
        ).filter((el) => el.offsetParent !== null);
        if (focusables.length === 0) return;
        const first = focusables[0];
        const last = focusables[focusables.length - 1];
        if (e.shiftKey && document.activeElement === first) {
          e.preventDefault();
          last.focus();
        } else if (!e.shiftKey && document.activeElement === last) {
          e.preventDefault();
          first.focus();
        }
      }
    }, true);

    return overlay;
  }

  function ltConfirm(opts) {
    // Resolve any previously open dialog cleanly so promises never hang
    if (activeResolve) {
      const prev = activeResolve;
      activeResolve = null;
      prev(activeMode === "prompt" ? null : false);
    }

    const o = typeof opts === "string" ? { message: opts } : (opts || {});
    const modal = ensureModal();
    const isDanger = o.variant === "danger";
    const isPrompt = Boolean(o.prompt);

    lastTriggerEl = document.activeElement;
    activeMode = isPrompt ? "prompt" : "confirm";
    modal.dataset.mode = activeMode;

    const iconEl = modal.querySelector("#ltConfirmIcon");
    iconEl.className = "lt-confirm-icon" + (isDanger ? " is-danger" : "");
    iconEl.innerHTML = isDanger
      ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
      : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>';

    modal.querySelector("#ltConfirmTitle").textContent = o.title || "Are you sure?";
    modal.querySelector("#ltConfirmMsg").textContent = o.message || "Please confirm you want to proceed.";

    const promptWrap = modal.querySelector("#ltConfirmPromptWrap");
    const promptLabel = modal.querySelector("#ltConfirmPromptLabel");
    const inputEl = modal.querySelector("#ltConfirmInput");
    promptWrap.hidden = !isPrompt;
    if (isPrompt) {
      promptLabel.textContent = o.promptLabel || "Reason (shown to customer)";
      inputEl.value = o.promptDefault || "";
      inputEl.placeholder = o.promptPlaceholder || "Enter reason…";
    }

    const okBtn = modal.querySelector("#ltConfirmOk");
    const cancelBtn = modal.querySelector("#ltConfirmCancel");
    okBtn.textContent = o.confirmText || "Yes, Proceed";
    cancelBtn.textContent = o.cancelText || "Cancel";
    okBtn.className = "btn lt-confirm-ok " + (isDanger ? "btn-danger-solid" : "btn-primary");

    modal.hidden = false;
    setTimeout(() => {
      if (isPrompt) {
        inputEl.focus();
        inputEl.select();
      } else {
        okBtn.focus();
      }
    }, 30);

    return new Promise((resolve) => {
      activeResolve = resolve;
    });
  }

  // Declarative interception for <form data-confirm="..."> and <a data-confirm="...">
  document.addEventListener("submit", async (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (!form.dataset.confirm || form.dataset.confirmed === "true") return;

    e.preventDefault();
    const isPrompt = form.dataset.confirmPrompt === "true";
    const result = await ltConfirm({
      title: form.dataset.confirmTitle || "Are you sure?",
      message: form.dataset.confirm,
      confirmText: form.dataset.confirmOk || "Yes, Proceed",
      variant: form.dataset.confirmVariant || "default",
      prompt: isPrompt,
      promptLabel: form.dataset.confirmPromptLabel || "Reason (shown to customer)",
      promptDefault: form.dataset.confirmPromptDefault || "",
    });

    if (isPrompt) {
      if (result === null) return;
      const noteInput = form.querySelector('input[name="status_note"]');
      if (noteInput) noteInput.value = result;
    } else if (!result) {
      return;
    }

    form.dataset.confirmed = "true";
    form.submit();
  });

  document.addEventListener("click", async (e) => {
    const link = e.target.closest("a[data-confirm]");
    if (!link) return;
    e.preventDefault();
    const ok = await ltConfirm({
      title: link.dataset.confirmTitle || "Are you sure?",
      message: link.dataset.confirm,
      confirmText: link.dataset.confirmOk || "Yes, Proceed",
      variant: link.dataset.confirmVariant || "default",
    });
    if (ok) window.location.href = link.href;
  });

  window.ltConfirm = ltConfirm;
})();

