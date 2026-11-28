/* =========================================================
   Leafs & Thread — Store Logic (Guest Checkout)
   ========================================================= */
(function () {
  "use strict";

  /* ---------- Config ---------- */
  const SHIPPING_FEE = 120;
  const FREE_SHIPPING_MIN = 2500;
  const SIZES = ["S", "M", "L", "XL"];
  const STORAGE_KEY = "lt_cart_v1";

  /* ---------- Product Illustrations (inline SVG) ---------- */
  const ART = {
    jacket:
      '<svg viewBox="0 0 200 200" aria-hidden="true" focusable="false">' +
      '<path d="M70 30L100 42L130 30L165 50L176 122L156 126L150 84V176H50V84L44 126L24 122L35 50Z" fill="#E4D6BA" stroke="#4B5320" stroke-width="2.5" stroke-linejoin="round"/>' +
      '<path d="M70 30L100 66L130 30" fill="none" stroke="#4B5320" stroke-width="2.5"/>' +
      '<line x1="100" y1="66" x2="100" y2="176" stroke="#4B5320" stroke-width="2" stroke-dasharray="5 4"/>' +
      '<rect x="60" y="110" width="30" height="28" rx="2" fill="#D4A373" stroke="#4B5320" stroke-width="1.5"/>' +
      '<rect x="110" y="110" width="30" height="28" rx="2" fill="#4B5320"/>' +
      '<rect x="112" y="74" width="22" height="18" rx="2" fill="none" stroke="#D4A373" stroke-width="1.6" stroke-dasharray="3 2"/>' +
      '<circle cx="100" cy="86" r="3" fill="#1E1E1E"/><circle cx="100" cy="124" r="3" fill="#1E1E1E"/><circle cx="100" cy="158" r="3" fill="#1E1E1E"/>' +
      "</svg>",
    shirt:
      '<svg viewBox="0 0 200 200" aria-hidden="true" focusable="false">' +
      '<path d="M74 28L100 38L126 28L166 48L154 82L138 76V176H62V76L46 82L34 48Z" fill="#F3EEE3" stroke="#4B5320" stroke-width="2.5" stroke-linejoin="round"/>' +
      '<path d="M74 28L88 52L100 38L112 52L126 28" fill="none" stroke="#4B5320" stroke-width="2.2" stroke-linejoin="round"/>' +
      '<line x1="100" y1="44" x2="100" y2="176" stroke="#4B5320" stroke-width="1.6"/>' +
      '<circle cx="104" cy="64" r="2.4" fill="#D4A373"/><circle cx="104" cy="90" r="2.4" fill="#D4A373"/><circle cx="104" cy="116" r="2.4" fill="#D4A373"/><circle cx="104" cy="142" r="2.4" fill="#D4A373"/>' +
      '<path d="M70 70h20v16H70z" fill="none" stroke="#4B5320" stroke-width="1.5"/>' +
      '<path d="M62 120c20 4 56 4 76 0" stroke="#D8CBB0" stroke-width="1.2" fill="none"/>' +
      "</svg>",
    trousers:
      '<svg viewBox="0 0 200 200" aria-hidden="true" focusable="false">' +
      '<path d="M58 24H142L154 178H112L100 82L88 178H46Z" fill="#B98A5E" stroke="#4B5320" stroke-width="2.5" stroke-linejoin="round"/>' +
      '<rect x="58" y="24" width="84" height="14" fill="#4B5320"/>' +
      '<path d="M76 38c0 14 6 22 16 24M124 38c0 14-6 22-16 24" stroke="#4B5320" stroke-width="1.6" fill="none"/>' +
      '<path d="M66 60L58 172M134 60L142 172" stroke="#D4A373" stroke-width="1.4" stroke-dasharray="4 4" fill="none"/>' +
      '<path d="M92 28c4 6 12 6 16 0" stroke="#D4A373" stroke-width="2" fill="none"/>' +
      '<path d="M150 20c-10 6-12 16-6 24 8-4 12-14 6-24Z" fill="#4B5320"/>' +
      "</svg>",
    tote:
      '<svg viewBox="0 0 200 200" aria-hidden="true" focusable="false">' +
      '<path d="M72 70V52a28 28 0 0 1 56 0v18" fill="none" stroke="#4B5320" stroke-width="6" stroke-linecap="round"/>' +
      '<path d="M44 68H156L148 178H52Z" fill="#E4D6BA" stroke="#4B5320" stroke-width="2.5" stroke-linejoin="round"/>' +
      '<path d="M50 120H150" stroke="#4B5320" stroke-width="1.5" stroke-dasharray="5 4"/>' +
      '<rect x="76" y="132" width="48" height="32" rx="2" fill="#D4A373" stroke="#4B5320" stroke-width="1.5"/>' +
      '<path d="M100 82c-14 10-16 24-6 34 12-6 16-20 6-34Z" fill="#4B5320"/>' +
      '<path d="M100 86c-2 10-4 20-6 30" stroke="#D4A373" stroke-width="1.4" fill="none"/>' +
      "</svg>",
    skirt:
      '<svg viewBox="0 0 200 200" aria-hidden="true" focusable="false">' +
      '<rect x="66" y="26" width="68" height="14" rx="2" fill="#4B5320"/>' +
      '<path d="M66 40H134L170 176H30Z" fill="#7C8450" stroke="#4B5320" stroke-width="2.5" stroke-linejoin="round"/>' +
      '<path d="M134 40L96 176" stroke="#4B5320" stroke-width="2" fill="none"/>' +
      '<path d="M84 40L62 176M116 40L128 120" stroke="#E4D6BA" stroke-width="1.2" opacity=".6" fill="none"/>' +
      '<path d="M134 34c14 2 24 10 24 22" stroke="#D4A373" stroke-width="3" fill="none" stroke-linecap="round"/>' +
      '<circle cx="158" cy="60" r="4" fill="#D4A373"/>' +
      "</svg>",
    hat:
      '<svg viewBox="0 0 200 200" aria-hidden="true" focusable="false">' +
      '<ellipse cx="100" cy="132" rx="78" ry="22" fill="#D4A373" stroke="#4B5320" stroke-width="2.5"/>' +
      '<path d="M54 128C54 76 72 56 100 56S146 76 146 128Z" fill="#E4D6BA" stroke="#4B5320" stroke-width="2.5" stroke-linejoin="round"/>' +
      '<path d="M100 56V128M64 92H136" stroke="#4B5320" stroke-width="1.5" stroke-dasharray="4 3"/>' +
      '<path d="M100 56C120 70 130 96 132 128" fill="#4B5320" opacity=".85"/>' +
      '<path d="M56 112C80 118 120 118 144 112" stroke="#4B5320" stroke-width="5" fill="none"/>' +
      "</svg>",
  };

  /* ---------- Product Catalogue (default fallback + live DB sync) ---------- */
  let PRODUCTS = [
    {
      id: "lt-001",
      name: "Katsa Upcycled Button-Down Shirt",
      price: 890,
      variants: {
        S: { price: 890, stock: 10 },
        M: { price: 890, stock: 12 },
        L: { price: 940, stock: 8 },
        XL: { price: 990, stock: 6 },
      },
      tag: "Upcycled Katsa",
      badge: "Signature",
      art: "shirt",
      image_url: "assets/products/katsa-shirt-front.jpg",
      back_image_url: "assets/products/katsa-shirt-back.jpg",
      desc: "Crisp white short-sleeve collared button-down crafted from reclaimed katsa cotton, featuring aqua flour-sack sleeve accents, dark buttons, and our embroidered Leafs & Thread leaf patch.",
    },
    {
      id: "lt-002",
      name: "Katsa Wide-Leg Statement Pants",
      price: 1150,
      variants: {
        S: { price: 1150, stock: 10 },
        M: { price: 1150, stock: 12 },
        L: { price: 1200, stock: 8 },
        XL: { price: 1250, stock: 6 },
      },
      tag: "Reclaimed Flour Sack",
      badge: "Bestseller",
      art: "trousers",
      image_url: "assets/products/katsa-pants-front.jpg",
      back_image_url: "assets/products/katsa-pants-back.jpg",
      desc: "Relaxed wide-leg trousers with an easy elastic waistband and aqua pocket trim up front — turning around to reveal bold vintage Wellington Flour Mills katsa graphics across the back.",
    },
  ];

  /* ---------- Helpers ---------- */
  const $ = (sel, ctx) => (ctx || document).querySelector(sel);
  const $$ = (sel, ctx) => Array.from((ctx || document).querySelectorAll(sel));

  const peso = (n) =>
    "₱" +
    Number(n).toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  const pesoShort = (n) => "₱" + Number(n).toLocaleString("en-PH");

  const escapeHTML = (str) =>
    String(str).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));

  const findProduct = (id) => PRODUCTS.find((p) => p.id === id);

  const getVariant = (product, size) => {
    if (!product) return { price: 0, stock: 0 };
    const v = product.variants && product.variants[size];
    if (v) {
      return {
        price: Number(v.price) || Number(product.price) || 0,
        stock: Math.max(0, Number(v.stock) || 0),
      };
    }
    return { price: Number(product.price) || 0, stock: 10 };
  };

  const stockLabel = (stock) => {
    if (stock <= 0) return { text: "Out of stock", cls: "is-out" };
    if (stock <= 3) return { text: "Only " + stock + " left", cls: "is-low" };
    return { text: stock + " in stock", cls: "" };
  };

  const resolveAssetUrl = (url) => {
    if (!url) return "";
    if (/^(https?:\/\/|\/|\.\.\/|data:)/i.test(url)) return url;
    return "../" + url;
  };

  /* ---------- State ---------- */
  let cart = loadCart();
  let lastFocused = null;

  function loadCart() {
    try {
      const raw = localStorage.getItem(STORAGE_KEY);
      const parsed = raw ? JSON.parse(raw) : [];
      if (!Array.isArray(parsed)) return [];
      return parsed.reduce((acc, i) => {
        const p = findProduct(i.id);
        if (!p || !SIZES.includes(i.size) || i.qty <= 0) return acc;
        const { stock } = getVariant(p, i.size);
        if (stock <= 0) return acc;
        acc.push({ id: i.id, size: i.size, qty: Math.min(i.qty, stock) });
        return acc;
      }, []);
    } catch (e) {
      return [];
    }
  }

  function saveCart() {
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(cart));
    } catch (e) {
      /* storage unavailable — cart persists for this session only */
    }
  }

  function getTotals() {
    const subtotal = cart.reduce((sum, item) => sum + getVariant(findProduct(item.id), item.size).price * item.qty, 0);
    const shipping = subtotal === 0 || subtotal >= FREE_SHIPPING_MIN ? 0 : SHIPPING_FEE;
    return { subtotal, shipping, total: subtotal + shipping };
  }

  /* ---------- DOM References ---------- */
  const el = {
    navbar: $("#navbar"),
    navToggle: $("#navToggle"),
    navLinks: $("#navLinks"),
    productGrid: $("#productGrid"),
    cartButton: $("#cartButton"),
    cartCount: $("#cartCount"),
    cartDrawer: $("#cartDrawer"),
    closeCart: $("#closeCart"),
    overlay: $("#overlay"),
    cartItems: $("#cartItems"),
    cartEmpty: $("#cartEmpty"),
    emptyShopLink: $("#emptyShopLink"),
    drawerFooter: $("#drawerFooter"),
    cartSubtotal: $("#cartSubtotal"),
    checkoutButton: $("#checkoutButton"),
    modal: $("#checkoutModal"),
    closeCheckout: $("#closeCheckout"),
    checkoutView: $("#checkoutView"),
    confirmationView: $("#confirmationView"),
    form: $("#checkoutForm"),
    codNote: $("#codNote"),
    gcashBox: $("#gcashBox"),
    gcashAmount: $("#gcashAmount"),
    gcashRef: $("#gcashRef"),
    qrCode: $("#qrCode"),
    summaryItems: $("#summaryItems"),
    summarySubtotal: $("#summarySubtotal"),
    summaryShipping: $("#summaryShipping"),
    summaryTotal: $("#summaryTotal"),
    placeOrderButton: $("#placeOrderButton"),
    continueShopping: $("#continueShopping"),
    toast: $("#toast"),
    year: $("#year"),
  };

  /* ---------- Render: Products ---------- */
  function renderProducts() {
    el.productGrid.innerHTML = PRODUCTS.map((p) => {
      // Default to M if in stock, otherwise first in-stock size, otherwise M
      const defaultSize =
        getVariant(p, "M").stock > 0
          ? "M"
          : SIZES.find((s) => getVariant(p, s).stock > 0) || "M";
      const activeVar = getVariant(p, defaultSize);
      const stockInfo = stockLabel(activeVar.stock);

      const sizes = SIZES.map((s) => {
        const v = getVariant(p, s);
        const isOut = v.stock <= 0;
        const checked = s === defaultSize ? " checked" : "";
        const disabled = isOut ? " disabled" : "";
        return (
          '<label class="size-option' + (isOut ? " is-out" : "") + '" title="' + (isOut ? "Out of stock" : pesoShort(v.price) + " · " + v.stock + " in stock") + '">' +
          '<input type="radio" name="size-' + p.id + '" value="' + s + '"' + checked + disabled + ">" +
          "<span>" + s + "</span></label>"
        );
      }).join("");

      const frontUrl = resolveAssetUrl(p.image_url);
      const backUrl = resolveAssetUrl(p.back_image_url);
      const mediaHTML = frontUrl
        ? '<img class="product-photo" src="' + escapeHTML(frontUrl) + '" alt="' + escapeHTML(p.name) + '" data-front="' + escapeHTML(frontUrl) + '"' +
          (backUrl ? ' data-back="' + escapeHTML(backUrl) + '"' : "") + ">" +
          (backUrl ? '<button type="button" class="view-toggle-btn" data-toggle-view="' + p.id + '">See Back View</button>' : "")
        : (ART[p.art] || ART.shirt);

      const allOut = SIZES.every((s) => getVariant(p, s).stock <= 0);

      return (
        '<article class="product-card" data-id="' + p.id + '">' +
        '<div class="product-media' + (p.image_url ? " has-photo" : "") + '">' +
        (p.badge ? '<span class="product-badge">' + escapeHTML(p.badge) + "</span>" : "") +
        mediaHTML +
        "</div>" +
        '<div class="product-body">' +
        '<span class="eco-tag">' + escapeHTML(p.tag) + "</span>" +
        '<h3 class="product-name">' + escapeHTML(p.name) + "</h3>" +
        '<p class="product-desc">' + escapeHTML(p.desc) + "</p>" +
        '<div class="size-header">' +
        '<p class="size-label" id="size-label-' + p.id + '">Select Size</p>' +
        '<span class="stock-status ' + stockInfo.cls + '" data-stock-status>' + stockInfo.text + "</span>" +
        "</div>" +
        '<div class="size-selector" role="radiogroup" aria-labelledby="size-label-' + p.id + '">' + sizes + "</div>" +
        '<div class="product-footer">' +
        '<span class="product-price" data-product-price>' + pesoShort(activeVar.price) + "</span>" +
        '<button type="button" class="btn-add" data-add="' + p.id + '"' + (allOut || activeVar.stock <= 0 ? " disabled" : "") + ">" +
        (allOut ? "Out of Stock" : "Add to Cart") +
        "</button>" +
        "</div></div></article>"
      );
    }).join("");
  }

  /* ---------- Render: Cart ---------- */
  function renderCart() {
    const count = cart.reduce((n, i) => n + i.qty, 0);
    const { subtotal } = getTotals();

    el.cartCount.textContent = count;
    el.cartButton.setAttribute("aria-label", "Open cart, " + count + " item" + (count === 1 ? "" : "s"));
    el.cartSubtotal.textContent = peso(subtotal);

    const isEmpty = cart.length === 0;
    el.cartEmpty.hidden = !isEmpty;
    el.drawerFooter.hidden = isEmpty;
    el.checkoutButton.disabled = isEmpty;

    el.cartItems.innerHTML = cart
      .map((item, index) => {
        const p = findProduct(item.id);
        const unitPrice = getVariant(p, item.size).price;
        const thumbHTML = p.image_url
          ? '<img src="' + escapeHTML(resolveAssetUrl(p.image_url)) + '" alt="' + escapeHTML(p.name) + '">'
          : (ART[p.art] || ART.shirt);
        return (
          '<li class="cart-item">' +
          '<div class="cart-thumb">' + thumbHTML + "</div>" +
          '<div class="cart-info">' +
          '<div class="cart-top">' +
          "<div>" +
          '<p class="cart-name">' + escapeHTML(p.name) + "</p>" +
          '<p class="cart-meta">Size: <strong>' + item.size + "</strong> · " + pesoShort(unitPrice) + " each</p>" +
          "</div>" +
          '<button type="button" class="cart-remove" data-remove="' + index + '" aria-label="Remove ' + escapeHTML(p.name) + ' size ' + item.size + '">Remove</button>' +
          "</div>" +
          '<div class="cart-bottom">' +
          '<div class="qty-control">' +
          '<button type="button" class="qty-btn" data-dec="' + index + '" aria-label="Decrease quantity">−</button>' +
          '<span class="qty-value" aria-live="polite">' + item.qty + "</span>" +
          '<button type="button" class="qty-btn" data-inc="' + index + '" aria-label="Increase quantity">+</button>' +
          "</div>" +
          '<span class="cart-line-total">' + peso(unitPrice * item.qty) + "</span>" +
          "</div></div></li>"
        );
      })
      .join("");
  }

  /* ---------- Cart Actions ---------- */
  function addToCart(id, size) {
    const p = findProduct(id);
    if (!p) return false;
    const { stock } = getVariant(p, size);
    if (stock <= 0) {
      showToast(p.name + " (" + size + ") is out of stock");
      return false;
    }

    const existing = cart.find((i) => i.id === id && i.size === size);
    const nextQty = existing ? existing.qty + 1 : 1;
    if (nextQty > stock) {
      showToast("Only " + stock + " left in stock for size " + size);
      return false;
    }

    if (existing) {
      existing.qty = nextQty;
    } else {
      cart.push({ id: id, size: size, qty: 1 });
    }
    saveCart();
    renderCart();

    el.cartButton.classList.remove("bump");
    void el.cartButton.offsetWidth; // restart animation
    el.cartButton.classList.add("bump");

    showToast(p.name + " (" + size + ") added to cart");
    return true;
  }

  function changeQty(index, delta) {
    const item = cart[index];
    if (!item) return;
    if (delta > 0) {
      const { stock } = getVariant(findProduct(item.id), item.size);
      if (item.qty + delta > stock) {
        showToast("Only " + stock + " left in stock for size " + item.size);
        return;
      }
    }
    item.qty += delta;
    if (item.qty <= 0) cart.splice(index, 1);
    saveCart();
    renderCart();
  }

  function removeItem(index) {
    const item = cart[index];
    if (!item) return;
    const name = findProduct(item.id).name;
    cart.splice(index, 1);
    saveCart();
    renderCart();
    showToast(name + " removed from cart");
  }

  /* ---------- Drawer ---------- */
  function openDrawer() {
    lastFocused = document.activeElement;
    el.overlay.hidden = false;
    requestAnimationFrame(() => el.overlay.classList.add("visible"));
    el.cartDrawer.classList.add("open");
    el.cartDrawer.setAttribute("aria-hidden", "false");
    document.body.classList.add("no-scroll");
    el.closeCart.focus();
  }

  function closeDrawer(restoreFocus) {
    el.overlay.classList.remove("visible");
    el.cartDrawer.classList.remove("open");
    el.cartDrawer.setAttribute("aria-hidden", "true");
    document.body.classList.remove("no-scroll");
    setTimeout(() => {
      if (!el.cartDrawer.classList.contains("open")) el.overlay.hidden = true;
    }, 300);
    if (restoreFocus !== false && lastFocused) lastFocused.focus();
  }

  /* ---------- Checkout Modal ---------- */
  function openCheckout() {
    if (cart.length === 0) return;
    closeDrawer(false);
    el.checkoutView.hidden = false;
    el.confirmationView.hidden = true;
    renderSummary();
    updatePaymentUI();
    el.modal.hidden = false;
    document.body.classList.add("no-scroll");
    setTimeout(() => $("#fullName").focus(), 50);
  }

  function closeCheckout() {
    el.modal.hidden = true;
    document.body.classList.remove("no-scroll");
    if (lastFocused) lastFocused.focus();
  }

  function summaryListHTML(items) {
    return items
      .map((item) => {
        const p = findProduct(item.id);
        const unitPrice = getVariant(p, item.size).price;
        return (
          '<li class="summary-item"><span>' + escapeHTML(p.name) +
          "<small>Size " + item.size + " × " + item.qty + "</small></span>" +
          '<span class="summary-item-price">' + peso(unitPrice * item.qty) + "</span></li>"
        );
      })
      .join("");
  }

  function renderSummary() {
    const t = getTotals();
    el.summaryItems.innerHTML = summaryListHTML(cart);
    el.summarySubtotal.textContent = peso(t.subtotal);
    el.summaryShipping.textContent = t.shipping === 0 ? "FREE" : peso(t.shipping);
    el.summaryTotal.textContent = peso(t.total);
    el.gcashAmount.textContent = peso(t.total);
  }

  function selectedPayment() {
    const checked = $('input[name="payment"]:checked', el.form);
    return checked ? checked.value : "cod";
  }

  function updatePaymentUI() {
    const isGcash = selectedPayment() === "gcash";
    el.gcashBox.hidden = !isGcash;
    el.codNote.hidden = isGcash;
    el.gcashRef.required = isGcash;
    if (!isGcash) clearError("gcashRef");
  }

  /* ---------- QR Code (decorative, scannable-style) ---------- */
  function buildQR() {
    const N = 29;
    const grid = Array.from({ length: N }, () => new Array(N).fill(null));

    // Seeded PRNG so the pattern is stable
    let seed = 0;
    "LEAFS&THREAD-GCASH".split("").forEach((c) => (seed = (seed * 31 + c.charCodeAt(0)) >>> 0));
    const rand = () => {
      seed ^= seed << 13; seed >>>= 0;
      seed ^= seed >>> 17;
      seed ^= seed << 5; seed >>>= 0;
      return seed / 4294967296;
    };

    function finder(r0, c0) {
      for (let r = -1; r <= 7; r++) {
        for (let c = -1; c <= 7; c++) {
          const rr = r0 + r, cc = c0 + c;
          if (rr < 0 || cc < 0 || rr >= N || cc >= N) continue;
          const inOuter = r >= 0 && r <= 6 && c >= 0 && c <= 6;
          const ring = r === 0 || r === 6 || c === 0 || c === 6;
          const core = r >= 2 && r <= 4 && c >= 2 && c <= 4;
          grid[rr][cc] = inOuter && (ring || core);
        }
      }
    }
    finder(0, 0);
    finder(0, N - 7);
    finder(N - 7, 0);

    // Alignment pattern
    const a = N - 9;
    for (let r = -2; r <= 2; r++) {
      for (let c = -2; c <= 2; c++) {
        grid[a + r][a + c] = Math.max(Math.abs(r), Math.abs(c)) !== 1;
      }
    }

    // Timing patterns
    for (let i = 8; i < N - 8; i++) {
      grid[6][i] = i % 2 === 0;
      grid[i][6] = i % 2 === 0;
    }

    // Quiet zone in the middle for logo
    const mid = Math.floor(N / 2);
    for (let r = mid - 3; r <= mid + 3; r++) {
      for (let c = mid - 3; c <= mid + 3; c++) grid[r][c] = false;
    }

    // Data modules
    let rects = "";
    for (let r = 0; r < N; r++) {
      for (let c = 0; c < N; c++) {
        if (grid[r][c] === null) grid[r][c] = rand() > 0.52;
        if (grid[r][c]) rects += '<rect x="' + c + '" y="' + r + '" width="1.02" height="1.02"/>';
      }
    }

    el.qrCode.innerHTML =
      '<svg viewBox="0 0 ' + N + " " + N + '" shape-rendering="crispEdges" aria-hidden="true" focusable="false">' +
      '<rect width="' + N + '" height="' + N + '" fill="#FFFFFF"/>' +
      '<g fill="#0B1F3A">' + rects + "</g>" +
      '<rect x="' + (mid - 2.5) + '" y="' + (mid - 2.5) + '" width="5" height="5" rx="1.2" fill="#0A5CD6"/>' +
      '<text x="' + (mid + 0.02) + '" y="' + (mid + 1.35) + '" text-anchor="middle" font-family="Roboto, Arial, sans-serif" font-weight="700" font-size="3.8" fill="#FFFFFF">G</text>' +
      "</svg>";
  }

  /* ---------- Validation ---------- */
  function setError(field, msg) {
    const input = $("#" + field);
    const group = input.closest(".form-group");
    group.classList.add("invalid");
    input.setAttribute("aria-invalid", "true");
    input.setAttribute("aria-describedby", field + "Error");
    $("#" + field + "Error").textContent = msg;
  }

  function clearError(field) {
    const input = $("#" + field);
    const group = input.closest(".form-group");
    group.classList.remove("invalid");
    input.removeAttribute("aria-invalid");
    $("#" + field + "Error").textContent = "";
  }

  function validateField(field) {
    const value = $("#" + field).value.trim();
    switch (field) {
      case "fullName":
        if (value.length < 2) return setError(field, "Please enter your full name."), false;
        break;
      case "mobile": {
        const digits = value.replace(/[\s-]/g, "");
        if (!/^(09\d{9}|\+639\d{9})$/.test(digits))
          return setError(field, "Enter a valid PH mobile number (e.g. 09171234567)."), false;
        break;
      }
      case "address":
        if (value.length < 10) return setError(field, "Please enter your complete delivery address."), false;
        break;
      case "gcashRef":
        if (selectedPayment() !== "gcash") break;
        if (!/^\d{13}$/.test(value.replace(/\s/g, "")))
          return setError(field, "Enter your 13-digit GCash reference number."), false;
        break;
    }
    clearError(field);
    return true;
  }

  function validateForm() {
    const fields = ["fullName", "mobile", "address", "gcashRef"];
    let firstInvalid = null;
    fields.forEach((f) => {
      if (!validateField(f) && !firstInvalid) firstInvalid = f;
    });
    if (firstInvalid) $("#" + firstInvalid).focus();
    return !firstInvalid;
  }

  /* ---------- Place Order (PHP + MySQL backend) ---------- */
  const ORDER_ENDPOINT = "../api/place_order.php";

  // Maps server-side field names to the form input IDs
  const SERVER_FIELD_MAP = {
    customer_name: "fullName",
    mobile_number: "mobile",
    delivery_address: "address",
    gcash_reference: "gcashRef",
  };

  function setPlacingState(isPlacing) {
    el.placeOrderButton.disabled = isPlacing;
    el.placeOrderButton.textContent = isPlacing ? "Placing Order…" : "Place Order";
  }

  async function placeOrder(e) {
    e.preventDefault();
    if (el.placeOrderButton.disabled) return;

    if (cart.length === 0) {
      showToast("Your cart is empty.");
      return;
    }
    if (!validateForm()) {
      showToast("Please complete the required fields.");
      return;
    }

    if (window.location.protocol === "file:") {
      showToast("Please open the site through XAMPP (http://localhost/...) to place orders.");
      return;
    }

    const data = new FormData(el.form);
    const totals = getTotals();
    const payment = selectedPayment();
    const gcashRef = String(data.get("gcashRef") || "").replace(/\s/g, "");
    const items = cart.map((i) => ({ id: i.id, size: i.size, qty: i.qty }));

    const payload = {
      customer_name: String(data.get("fullName") || "").trim(),
      mobile_number: String(data.get("mobile") || "").trim(),
      delivery_address: String(data.get("address") || "").trim(),
      order_notes: String(data.get("notes") || "").trim(),
      items_json: items,
      total_amount: totals.total,
      payment_method: payment === "gcash" ? "GCash" : "COD",
      gcash_reference: payment === "gcash" ? gcashRef : "",
    };

    setPlacingState(true);

    try {
      const response = await fetch(ORDER_ENDPOINT, {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
        },
        body: JSON.stringify(payload),
      });

      let result;
      try {
        result = await response.json();
      } catch (parseError) {
        throw new Error("The server returned an invalid response. Is PHP running in XAMPP?");
      }

      if (!response.ok || !result || result.success !== true) {
        if (result && result.errors) {
          Object.keys(result.errors).forEach((key) => {
            if (SERVER_FIELD_MAP[key]) setError(SERVER_FIELD_MAP[key], result.errors[key]);
          });
          const firstKey = Object.keys(result.errors).find((k) => SERVER_FIELD_MAP[k]);
          if (firstKey) $("#" + SERVER_FIELD_MAP[firstKey]).focus();
        }
        throw new Error((result && result.message) || "Unable to place your order. Please try again.");
      }

      const order = {
        id: "#" + result.tracking_id,
        name: payload.customer_name,
        mobile: payload.mobile_number,
        address: payload.delivery_address,
        notes: payload.order_notes,
        payment:
          payload.payment_method === "GCash"
            ? "GCash (Ref. " + payload.gcash_reference + ")"
            : "Cash on Delivery (COD)",
        items: items,
        totals: {
          subtotal: Number(result.subtotal),
          shipping: Number(result.shipping),
          total: Number(result.total_amount),
        },
        date: new Date(result.created_at || Date.now()).toLocaleString("en-PH", {
          dateStyle: "medium",
          timeStyle: "short",
        }),
      };

      showConfirmation(order);

      // Clear cart, reset form & refresh live stock after the order is saved
      cart = [];
      saveCart();
      renderCart();
      el.form.reset();
      updatePaymentUI();
      await loadProductsFromServer();
      renderProducts();
    } catch (err) {
      const message =
        err instanceof TypeError
          ? "Cannot reach the server. Make sure Apache and MySQL are running in XAMPP."
          : err.message;
      showToast(message);
    } finally {
      setPlacingState(false);
    }
  }

  function showConfirmation(order) {
    $("#confirmName").textContent = order.name.split(" ")[0] || "friend";
    $("#confirmId").textContent = order.id;
    $("#confirmFullName").textContent = order.name;
    $("#confirmMobile").textContent = order.mobile;
    $("#confirmAddress").textContent = order.address;
    $("#confirmNotes").textContent = order.notes || "—";
    $("#confirmPayment").textContent = order.payment;
    $("#confirmDate").textContent = order.date;
    $("#confirmItems").innerHTML = summaryListHTML(order.items);
    $("#confirmSubtotal").textContent = peso(order.totals.subtotal);
    $("#confirmShipping").textContent = order.totals.shipping === 0 ? "FREE" : peso(order.totals.shipping);
    $("#confirmTotal").textContent = peso(order.totals.total);

    el.checkoutView.hidden = true;
    el.confirmationView.hidden = false;
    $(".modal-dialog", el.modal).scrollTop = 0;
    el.continueShopping.focus();
  }

  /* ---------- Toast ---------- */
  let toastTimer = null;
  function showToast(message) {
    el.toast.textContent = message;
    el.toast.classList.add("show");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.toast.classList.remove("show"), 2400);
  }

  /* ---------- Navigation ---------- */
  function closeMobileNav() {
    el.navLinks.classList.remove("open");
    el.navToggle.setAttribute("aria-expanded", "false");
  }

  function setupScrollSpy() {
    const links = $$(".nav-link");
    const sections = links
      .map((l) => document.querySelector(l.getAttribute("href")))
      .filter(Boolean);

    if (!("IntersectionObserver" in window)) return;

    const observer = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (entry.isIntersecting) {
            links.forEach((l) =>
              l.classList.toggle("active", l.getAttribute("href") === "#" + entry.target.id)
            );
          }
        });
      },
      { rootMargin: "-45% 0px -50% 0px" }
    );
    sections.forEach((s) => observer.observe(s));
  }

  /* ---------- Event Wiring ---------- */
  function bindEvents() {
    // Update displayed price & stock when shopper switches size
    el.productGrid.addEventListener("change", (e) => {
      const radio = e.target.closest('input[type="radio"][name^="size-"]');
      if (!radio) return;
      const card = radio.closest(".product-card");
      if (!card) return;
      const p = findProduct(card.dataset.id);
      if (!p) return;

      const v = getVariant(p, radio.value);
      const info = stockLabel(v.stock);
      const priceEl = $("[data-product-price]", card);
      const stockEl = $("[data-stock-status]", card);
      const addBtn = $("[data-add]", card);

      if (priceEl) priceEl.textContent = pesoShort(v.price);
      if (stockEl) {
        stockEl.textContent = info.text;
        stockEl.className = "stock-status " + info.cls;
      }
      if (addBtn) {
        addBtn.disabled = v.stock <= 0;
        addBtn.textContent = v.stock <= 0 ? "Out of Stock" : "Add to Cart";
      }
    });

    // Product card interactions (Front/Back view toggle + Add to cart)
    el.productGrid.addEventListener("click", (e) => {
      const toggleBtn = e.target.closest("[data-toggle-view]");
      if (toggleBtn) {
        const card = toggleBtn.closest(".product-card");
        const img = $(".product-photo", card);
        if (img && img.dataset.back) {
          const showingBack = img.dataset.showing === "back";
          img.src = showingBack ? img.dataset.front : img.dataset.back;
          img.dataset.showing = showingBack ? "front" : "back";
          toggleBtn.textContent = showingBack ? "See Back View" : "See Front View";
        }
        return;
      }

      const btn = e.target.closest("[data-add]");
      if (!btn || btn.disabled) return;
      const id = btn.getAttribute("data-add");
      const card = btn.closest(".product-card");
      const sizeInput = $('input[name="size-' + id + '"]:checked', card);
      const size = sizeInput ? sizeInput.value : "M";
      if (!addToCart(id, size)) return;

      btn.classList.add("added");
      btn.textContent = "Added ✓";
      setTimeout(() => {
        btn.classList.remove("added");
        btn.textContent = "Add to Cart";
      }, 1200);
    });

    // Cart drawer controls
    el.cartButton.addEventListener("click", openDrawer);
    el.closeCart.addEventListener("click", () => closeDrawer());
    el.overlay.addEventListener("click", () => closeDrawer());
    el.emptyShopLink.addEventListener("click", () => closeDrawer(false));

    el.cartItems.addEventListener("click", (e) => {
      const t = e.target.closest("button");
      if (!t) return;
      if (t.hasAttribute("data-inc")) changeQty(Number(t.dataset.inc), 1);
      else if (t.hasAttribute("data-dec")) changeQty(Number(t.dataset.dec), -1);
      else if (t.hasAttribute("data-remove")) removeItem(Number(t.dataset.remove));
    });

    // Checkout
    el.checkoutButton.addEventListener("click", openCheckout);
    el.closeCheckout.addEventListener("click", closeCheckout);
    el.modal.addEventListener("click", (e) => {
      if (e.target === el.modal) closeCheckout();
    });
    el.continueShopping.addEventListener("click", () => {
      closeCheckout();
      document.getElementById("shop").scrollIntoView({ behavior: "smooth" });
    });

    $$('input[name="payment"]', el.form).forEach((r) => r.addEventListener("change", updatePaymentUI));

    ["fullName", "mobile", "address", "gcashRef"].forEach((f) => {
      const input = $("#" + f);
      input.addEventListener("blur", () => {
        if (input.value.trim() !== "") validateField(f);
      });
      input.addEventListener("input", () => {
        if (input.closest(".form-group").classList.contains("invalid")) validateField(f);
      });
    });

    el.gcashRef.addEventListener("input", () => {
      el.gcashRef.value = el.gcashRef.value.replace(/\D/g, "").slice(0, 13);
    });

    el.form.addEventListener("submit", placeOrder);

    // Mobile nav
    el.navToggle.addEventListener("click", () => {
      const open = el.navLinks.classList.toggle("open");
      el.navToggle.setAttribute("aria-expanded", String(open));
    });
    $$(".nav-link").forEach((l) => l.addEventListener("click", closeMobileNav));

    // Navbar shadow on scroll
    const onScroll = () => el.navbar.classList.toggle("scrolled", window.scrollY > 8);
    window.addEventListener("scroll", onScroll, { passive: true });
    onScroll();

    // Escape key
    document.addEventListener("keydown", (e) => {
      if (e.key !== "Escape") return;
      if (!el.modal.hidden) closeCheckout();
      else if (el.cartDrawer.classList.contains("open")) closeDrawer();
      else closeMobileNav();
    });
  }

  /* ---------- Load live products from MySQL ---------- */
  async function loadProductsFromServer() {
    if (window.location.protocol === "file:") return;
    try {
      const res = await fetch("../api/api_products.php", { headers: { Accept: "application/json" } });
      if (!res.ok) return;
      const data = await res.json();
      if (data && data.success === true && Array.isArray(data.products) && data.products.length > 0) {
        PRODUCTS = data.products;
        cart = loadCart();
      }
    } catch (e) {
      /* keep default fallback catalogue if offline */
    }
  }

  /* ---------- Hero 2-Video Featured Reel ---------- */
  function setupHeroReel() {
    const video = $("#heroVideo");
    const switcher = $("#heroReelSwitcher");
    if (!video || !switcher) return;

    const reels = [
      { src: "../assets/media/commercial-1.mp4", poster: "../assets/products/katsa-shirt-front.jpg" },
      { src: "../assets/media/commercial-2.mp4", poster: "../assets/products/katsa-pants-back.jpg" },
    ];
    const buttons = $$("[data-reel]", switcher);
    let current = 0;

    function playReel(index) {
      current = (index + reels.length) % reels.length;
      const reel = reels[current];
      video.poster = reel.poster;
      video.src = reel.src;
      video.load();
      video.play().catch(() => {});

      buttons.forEach((btn, i) => {
        const isActive = i === current;
        btn.classList.toggle("active", isActive);
        btn.setAttribute("aria-selected", String(isActive));
      });
    }

    video.addEventListener("ended", () => playReel(current + 1));

    switcher.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-reel]");
      if (!btn) return;
      playReel(Number(btn.dataset.reel));
    });
  }

  /* ---------- Init ---------- */
  async function init() {
    el.year.textContent = new Date().getFullYear();
    await loadProductsFromServer();
    renderProducts();
    renderCart();
    buildQR();
    bindEvents();
    setupScrollSpy();
    setupHeroReel();
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();

