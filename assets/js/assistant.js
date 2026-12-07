/**
 * Leafs & Thread — AI Shopping & Brand Assistant Widget
 * Floating assistant powered by Gemini 2.5 Flash via api/assistant.php.
 * Persists conversation across index.html and pages/shop.html in sessionStorage.
 */
(() => {
  "use strict";

  const STORAGE_KEY = "lt_chat_history_v1";
  const MAX_HISTORY = 12;

  const currentScript = document.currentScript;
  const API_URL =
    (currentScript && currentScript.dataset && currentScript.dataset.apiUrl) ||
    (window.location.pathname.indexOf("/pages/") !== -1 ||
    window.location.pathname.indexOf("/admin/") !== -1
      ? "../api/assistant.php"
      : "api/assistant.php");

  const WELCOME_MESSAGE =
    "Hi! I'm the **Leafs & Thread** Assistant. Ask me anything about our sustainable katsa apparel, bamboo-charcoal patches, sizes, garment care, shipping, payments, or our brand story!";

  const QUICK_PROMPTS = [
    { label: "Products & prices", text: "What products do you currently offer and how much are they?" },
    { label: "Katsa & bamboo patch", text: "Tell me about your katsa fabric and bamboo-charcoal armpit patch." },
    { label: "Size chart & fit", text: "What sizes are available and how do I pick the right fit?" },
    { label: "Shipping & payment", text: "What payment methods and shipping fees do you have?" },
  ];

  let history = loadHistory();
  let isOpen = false;
  let isSending = false;

  function loadHistory() {
    try {
      const raw = sessionStorage.getItem(STORAGE_KEY);
      if (!raw) return [];
      const parsed = JSON.parse(raw);
      if (!Array.isArray(parsed)) return [];
      return parsed
        .filter(
          (item) =>
            item &&
            (item.role === "user" || item.role === "model") &&
            typeof item.text === "string" &&
            item.text.trim() !== ""
        )
        .slice(-MAX_HISTORY);
    } catch (_) {
      return [];
    }
  }

  function saveHistory() {
    try {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(history.slice(-MAX_HISTORY)));
    } catch (_) {
      /* ignore storage restrictions */
    }
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function formatMessageText(rawText) {
    const escaped = escapeHtml(rawText);
    const lines = escaped.split(/\r?\n/);
    let html = "";
    let inList = false;

    for (let i = 0; i < lines.length; i++) {
      const line = lines[i].trim();
      const bulletMatch = line.match(/^[-*•]\s+(.*)$/);
      const formatted = (bulletMatch ? bulletMatch[1] : line)
        .replace(/\*\*(.+?)\*\*/g, "<strong>$1</strong>")
        .replace(/\*(.+?)\*/g, "<em>$1</em>");

      if (bulletMatch) {
        if (!inList) {
          html += "<ul>";
          inList = true;
        }
        html += "<li>" + formatted + "</li>";
      } else {
        if (inList) {
          html += "</ul>";
          inList = false;
        }
        if (line === "") {
          if (html !== "" && !html.endsWith("<br>")) {
            html += "<br>";
          }
        } else {
          html += "<p>" + formatted + "</p>";
        }
      }
    }

    if (inList) {
      html += "</ul>";
    }
    return html || "<p>" + escaped + "</p>";
  }

  function initWidget() {
    if (document.getElementById("ltChatRoot")) return;

    const root = document.createElement("div");
    root.id = "ltChatRoot";
    root.className = "lt-chat-root";
    root.innerHTML = `
      <button
        type="button"
        class="lt-chat-fab"
        id="ltChatFab"
        aria-label="Open Leafs & Thread Assistant"
        aria-expanded="false"
        aria-controls="ltChatPanel"
      >
        <span class="lt-chat-fab-icon lt-chat-fab-icon-chat" aria-hidden="true">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
            <path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/>
            <path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/>
          </svg>
        </span>
        <span class="lt-chat-fab-icon lt-chat-fab-icon-close" aria-hidden="true">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
            <line x1="18" y1="6" x2="6" y2="18"/>
            <line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </span>
        <span class="lt-chat-fab-label">Ask L&amp;T</span>
      </button>

      <section
        class="lt-chat-panel"
        id="ltChatPanel"
        role="dialog"
        aria-label="Leafs & Thread AI Assistant"
        hidden
      >
        <header class="lt-chat-header">
          <div class="lt-chat-header-info">
            <span class="lt-chat-avatar" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                <path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/>
                <path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/>
              </svg>
            </span>
            <div>
              <h2 class="lt-chat-title">Leafs <em>&amp;</em> Thread</h2>
              <p class="lt-chat-subtitle">Apparel &amp; Store Assistant</p>
            </div>
          </div>
          <div class="lt-chat-header-actions">
            <button type="button" class="lt-chat-icon-btn" id="ltChatReset" title="Clear conversation" aria-label="Clear conversation">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M3 12a9 9 0 1 0 3-6.7L3 8"/>
                <path d="M3 3v5h5"/>
              </svg>
            </button>
            <button type="button" class="lt-chat-icon-btn" id="ltChatClose" title="Close assistant" aria-label="Close assistant">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="18" y1="6" x2="6" y2="18"/>
                <line x1="6" y1="6" x2="18" y2="18"/>
              </svg>
            </button>
          </div>
        </header>

        <div class="lt-chat-messages" id="ltChatMessages" aria-live="polite"></div>

        <div class="lt-chat-suggestions" id="ltChatSuggestions" aria-label="Suggested questions"></div>

        <form class="lt-chat-form" id="ltChatForm" novalidate>
          <textarea
            id="ltChatInput"
            class="lt-chat-input"
            rows="1"
            maxlength="600"
            placeholder="Ask about katsa apparel, sizing, orders…"
            aria-label="Type your question about Leafs & Thread"
          ></textarea>
          <button type="submit" class="lt-chat-send" id="ltChatSend" aria-label="Send message">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <line x1="22" y1="2" x2="11" y2="13"/>
              <polygon points="22 2 15 22 11 13 2 9 22 2"/>
            </svg>
          </button>
        </form>
      </section>
    `;

    document.body.appendChild(root);

    const fab = document.getElementById("ltChatFab");
    const panel = document.getElementById("ltChatPanel");
    const closeBtn = document.getElementById("ltChatClose");
    const resetBtn = document.getElementById("ltChatReset");
    const messagesEl = document.getElementById("ltChatMessages");
    const suggestionsEl = document.getElementById("ltChatSuggestions");
    const form = document.getElementById("ltChatForm");
    const input = document.getElementById("ltChatInput");
    const sendBtn = document.getElementById("ltChatSend");

    function scrollToBottom() {
      messagesEl.scrollTop = messagesEl.scrollHeight;
    }

    function appendBubble(role, text, isError) {
      const wrap = document.createElement("div");
      wrap.className =
        "lt-chat-msg " +
        (role === "user" ? "lt-chat-msg-user" : "lt-chat-msg-bot") +
        (isError ? " lt-chat-msg-error" : "");

      const bubble = document.createElement("div");
      bubble.className = "lt-chat-bubble";
      bubble.innerHTML = role === "user" ? "<p>" + escapeHtml(text).replace(/\r?\n/g, "<br>") + "</p>" : formatMessageText(text);

      wrap.appendChild(bubble);
      messagesEl.appendChild(wrap);
      scrollToBottom();
      return wrap;
    }

    function appendTyping() {
      const wrap = document.createElement("div");
      wrap.className = "lt-chat-msg lt-chat-msg-bot lt-chat-typing-wrap";
      wrap.innerHTML = `
        <div class="lt-chat-bubble lt-chat-typing" aria-label="Assistant is typing">
          <span></span><span></span><span></span>
        </div>
      `;
      messagesEl.appendChild(wrap);
      scrollToBottom();
      return wrap;
    }

    function renderSuggestions() {
      suggestionsEl.innerHTML = "";
      if (history.length > 0) {
        suggestionsEl.hidden = true;
        return;
      }
      suggestionsEl.hidden = false;
      QUICK_PROMPTS.forEach((item) => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "lt-chat-chip";
        btn.textContent = item.label;
        btn.addEventListener("click", () => {
          sendMessage(item.text);
        });
        suggestionsEl.appendChild(btn);
      });
    }

    function renderAllMessages() {
      messagesEl.innerHTML = "";
      appendBubble("model", WELCOME_MESSAGE, false);
      history.forEach((turn) => {
        appendBubble(turn.role, turn.text, false);
      });
      renderSuggestions();
    }

    function autoResizeInput() {
      input.style.height = "auto";
      input.style.height = Math.min(input.scrollHeight, 110) + "px";
    }

    function setOpen(nextOpen) {
      isOpen = Boolean(nextOpen);
      panel.hidden = !isOpen;
      fab.classList.toggle("is-open", isOpen);
      fab.setAttribute("aria-expanded", isOpen ? "true" : "false");
      if (isOpen) {
        scrollToBottom();
        setTimeout(() => input.focus(), 60);
      }
    }

    async function sendMessage(rawText) {
      const text = String(rawText || "").trim();
      if (!text || isSending) return;

      isSending = true;
      sendBtn.disabled = true;
      input.value = "";
      autoResizeInput();

      const priorHistory = history.slice(-10);
      appendBubble("user", text, false);
      suggestionsEl.hidden = true;

      const typingEl = appendTyping();

      try {
        const res = await fetch(API_URL, {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            message: text,
            history: priorHistory,
          }),
        });

        let data = null;
        try {
          data = await res.json();
        } catch (_) {
          data = null;
        }

        typingEl.remove();

        if (!res.ok || !data || !data.success) {
          const errMsg =
            (data && data.message) ||
            "Sorry, I couldn't reach the assistant right now. Please try again shortly.";
          appendBubble("model", errMsg, true);
        } else {
          const reply = String(data.reply || "").trim();
          appendBubble("model", reply, false);
          history.push({ role: "user", text });
          history.push({ role: "model", text: reply });
          history = history.slice(-MAX_HISTORY);
          saveHistory();
        }
      } catch (_) {
        typingEl.remove();
        appendBubble(
          "model",
          "Network error — please check your connection or make sure the local PHP server is running.",
          true
        );
      } finally {
        isSending = false;
        sendBtn.disabled = false;
        if (isOpen) input.focus();
      }
    }

    fab.addEventListener("click", () => setOpen(!isOpen));
    closeBtn.addEventListener("click", () => {
      setOpen(false);
      fab.focus();
    });

    resetBtn.addEventListener("click", () => {
      if (isSending) return;
      history = [];
      saveHistory();
      renderAllMessages();
      input.focus();
    });

    form.addEventListener("submit", (e) => {
      e.preventDefault();
      sendMessage(input.value);
    });

    input.addEventListener("input", autoResizeInput);
    input.addEventListener("keydown", (e) => {
      if (e.key === "Enter" && !e.shiftKey) {
        e.preventDefault();
        sendMessage(input.value);
      }
    });

    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && isOpen) {
        setOpen(false);
        fab.focus();
      }
    });

    renderAllMessages();
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initWidget);
  } else {
    initWidget();
  }
})();

