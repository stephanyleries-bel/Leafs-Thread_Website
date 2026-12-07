/* =========================================================
   Leafs & Thread — Store Logic (Guest Checkout)
   ========================================================= */
(function () {
  "use strict";

  /* ---------- Config ---------- */
  const shippingConfig = {
    ph: 40,
    intl: 120,
    freeMin: 2500,
  };
  const SIZES = ["S", "M", "L", "XL"];
  const STORAGE_KEY = "lt_cart_v1";
  const SAVED_CHECKOUT_KEY = "lt_saved_checkout_v1";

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
    set:
      '<svg viewBox="0 0 200 200" aria-hidden="true" focusable="false">' +
      '<path d="M76 16L100 24L124 16L156 32L146 58L134 54V100H66V54L54 58L44 32Z" fill="#F3EEE3" stroke="#4B5320" stroke-width="2.2" stroke-linejoin="round"/>' +
      '<path d="M68 106H132L142 186H108L100 138L92 186H58Z" fill="#E4D6BA" stroke="#4B5320" stroke-width="2.2" stroke-linejoin="round"/>' +
      '<rect x="68" y="106" width="64" height="10" fill="#4B5320"/>' +
      "</svg>",
  };

  /* ---------- Product Catalogue (default fallback + live DB sync) ---------- */
  let PRODUCTS = [
    {
      id: "lt-001",
      name: "Katsa Upcycled Button-Down Shirt",
      price: 750,
      variants: {
        S: { price: 750, stock: 10 },
        M: { price: 750, stock: 12 },
        L: { price: 750, stock: 8 },
        XL: { price: 750, stock: 6 },
      },
      tag: "Upcycled Katsa · Top",
      badge: "Signature",
      art: "shirt",
      image_url: "assets/products/katsa-shirt-front.jpg",
      back_image_url: "assets/products/katsa-shirt-back.jpg",
      desc: "Crisp white short-sleeve collared button-down crafted from reclaimed katsa cotton, featuring aqua flour-sack sleeve accents, dark buttons, and our embroidered Leafs & Thread leaf patch.",
    },
    {
      id: "lt-002",
      name: "Katsa Wide-Leg Statement Pants",
      price: 850,
      variants: {
        S: { price: 850, stock: 10 },
        M: { price: 850, stock: 12 },
        L: { price: 850, stock: 8 },
        XL: { price: 850, stock: 6 },
      },
      tag: "Reclaimed Flour Sack · Bottom",
      badge: "Bestseller",
      art: "trousers",
      image_url: "assets/products/katsa-pants-front.jpg",
      back_image_url: "assets/products/katsa-pants-back.jpg",
      desc: "Relaxed wide-leg trousers with an easy elastic waistband and aqua pocket trim up front — turning around to reveal bold vintage Wellington Flour Mills katsa graphics across the back.",
    },
    {
      id: "lt-003",
      name: "Katsa Signature Complete Set",
      price: 1500,
      variants: {
        S: { price: 1500, stock: 8 },
        M: { price: 1500, stock: 10 },
        L: { price: 1500, stock: 6 },
        XL: { price: 1500, stock: 5 },
      },
      tag: "Top + Bottom Bundle · Save ₱100",
      badge: "Value Set",
      art: "set",
      image_url: "assets/media/collage.jpg",
      back_image_url: "",
      desc: "The complete Leafs & Thread look — includes both the Katsa Upcycled Button-Down Shirt (₱750) and Katsa Wide-Leg Statement Pants (₱850) together for a fixed bundle price of ₱1,500.",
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

  const MAX_QTY_PER_LINE = 10;
  const MAX_QTY_PER_ORDER = 25;
  const SAVED_CHECKOUT_TTL_MS = 30 * 24 * 60 * 60 * 1000; // 30 days

  const resolveAssetUrl = (url) => {
    if (!url || typeof url !== "string") return "";
    const trimmed = url.trim();
    if (/^(https?:\/\/|\/|\.\.\/)/i.test(trimmed)) return trimmed;
    if (/^data:image\/(png|jpeg|jpg|webp);base64,/i.test(trimmed)) return trimmed;
    if (/^data:/i.test(trimmed) || /^javascript:/i.test(trimmed)) return "";
    return "../" + trimmed;
  };

  const isTrustedPayMongoUrl = (url) => {
    try {
      const parsed = new URL(url);
      return (
        parsed.protocol === "https:" &&
        (parsed.hostname === "paymongo.com" || parsed.hostname.endsWith(".paymongo.com"))
      );
    } catch (e) {
      return false;
    }
  };

  /* ---------- State ---------- */
  let cart = loadCart();
  let lastFocused = null;
  let lastConfirmedOrder = null;
  let appliedItemVoucher = null;
  let appliedShippingVoucher = null;
  let publicVouchers = { item: [], shipping: [] };
  let reviewSummaries = {};
  const REVIEWS_ENDPOINT = "../api/api_reviews.php";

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

  function computeVoucherDiscount(voucher, scope, subtotal, shipping) {
    if (!voucher || subtotal <= 0) return 0;
    const minSpend = Number(voucher.min_spend) || 0;
    if (minSpend > 0 && subtotal < minSpend) return 0;

    const type = voucher.discount_type || "percent";
    const val = Math.max(0, Number(voucher.discount_value) || 0);
    const maxDc = voucher.max_discount != null ? Math.max(0, Number(voucher.max_discount) || 0) : null;

    if (scope === "shipping") {
      if (shipping <= 0) return 0;
      if (type === "free_shipping") return Math.round(shipping * 100) / 100;
      if (type === "fixed") return Math.round(Math.min(shipping, val) * 100) / 100;
      const pct = Math.min(100, val);
      let dc = Math.round(shipping * (pct / 100) * 100) / 100;
      if (maxDc && maxDc > 0) dc = Math.min(dc, maxDc);
      return Math.round(Math.min(shipping, dc) * 100) / 100;
    }

    if (type === "fixed") {
      return Math.round(Math.min(subtotal, val) * 100) / 100;
    }
    const pct = Math.min(100, val);
    let dc = Math.round(subtotal * (pct / 100) * 100) / 100;
    if (maxDc && maxDc > 0) dc = Math.min(dc, maxDc);
    return Math.round(Math.min(subtotal, dc) * 100) / 100;
  }

  function getSelectedCountry() {
    const c = $("#addrCountry");
    return c && c.value ? c.value.trim() : "Philippines";
  }

  function getShippingFee(subtotal) {
    if (subtotal <= 0) return 0;
    if (shippingConfig.freeMin > 0 && subtotal >= shippingConfig.freeMin) return 0;
    return getSelectedCountry().toLowerCase() === "philippines" ? shippingConfig.ph : shippingConfig.intl;
  }

  function getTotals() {
    const subtotal = cart.reduce((sum, item) => sum + getVariant(findProduct(item.id), item.size).price * item.qty, 0);
    const shipping = getShippingFee(subtotal);
    const discount = computeVoucherDiscount(appliedItemVoucher, "item", subtotal, shipping);
    const shippingDiscount = computeVoucherDiscount(appliedShippingVoucher, "shipping", subtotal, shipping);
    const total = Math.max(0, Math.round((subtotal + shipping - discount - shippingDiscount) * 100) / 100);
    return { subtotal, shipping, discount, shippingDiscount, total };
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
    savedDetailsCard: $("#savedDetailsCard"),
    savedDetailsName: $("#savedDetailsName"),
    savedDetailsMeta: $("#savedDetailsMeta"),
    savedDetailsPreview: $("#savedDetailsPreview"),
    toggleSavedDetailsBtn: $("#toggleSavedDetailsBtn"),
    useSavedDetailsBtn: $("#useSavedDetailsBtn"),
    forgetSavedDetailsBtn: $("#forgetSavedDetailsBtn"),
    rememberCheckoutDetails: $("#rememberCheckoutDetails"),
    codNote: $("#codNote"),
    paymongoOptionWrap: $("#paymongoOptionWrap"),
    paymongoNote: $("#paymongoNote"),
    gcashBox: $("#gcashBox"),
    gcashAmount: $("#gcashAmount"),
    gcashRef: $("#gcashRef"),
    paymentReceipt: $("#paymentReceipt"),
    receiptDropzone: $("#receiptDropzone"),
    receiptFileLabel: $("#receiptFileLabel"),
    receiptPreviewCard: $("#receiptPreviewCard"),
    receiptPreviewImg: $("#receiptPreviewImg"),
    receiptPreviewName: $("#receiptPreviewName"),
    receiptPreviewSize: $("#receiptPreviewSize"),
    removeReceiptBtn: $("#removeReceiptBtn"),
    qrCode: $("#qrCode"),
    summaryItems: $("#summaryItems"),
    summarySubtotal: $("#summarySubtotal"),
    summaryShipping: $("#summaryShipping"),
    summaryDiscountRow: $("#summaryDiscountRow"),
    summaryDiscountCode: $("#summaryDiscountCode"),
    summaryDiscount: $("#summaryDiscount"),
    summaryShippingDiscountRow: $("#summaryShippingDiscountRow"),
    summaryShippingDiscountCode: $("#summaryShippingDiscountCode"),
    summaryShippingDiscount: $("#summaryShippingDiscount"),
    summaryTotal: $("#summaryTotal"),
    voucherAccordion: $("#voucherAccordion"),
    voucherAccordionBadge: $("#voucherAccordionBadge"),
    itemVoucherSelect: $("#itemVoucherSelect"),
    voucherInput: $("#voucherInput"),
    voucherInputRow: $("#voucherInputRow"),
    applyVoucherBtn: $("#applyVoucherBtn"),
    appliedVoucherBar: $("#appliedVoucherBar"),
    appliedVoucherCode: $("#appliedVoucherCode"),
    appliedVoucherLabel: $("#appliedVoucherLabel"),
    removeVoucherBtn: $("#removeVoucherBtn"),
    voucherFeedback: $("#voucherFeedback"),
    shippingVoucherSelect: $("#shippingVoucherSelect"),
    shippingVoucherInput: $("#shippingVoucherInput"),
    shippingVoucherInputRow: $("#shippingVoucherInputRow"),
    applyShippingVoucherBtn: $("#applyShippingVoucherBtn"),
    appliedShippingVoucherBar: $("#appliedShippingVoucherBar"),
    appliedShippingVoucherCode: $("#appliedShippingVoucherCode"),
    appliedShippingVoucherLabel: $("#appliedShippingVoucherLabel"),
    removeShippingVoucherBtn: $("#removeShippingVoucherBtn"),
    shippingVoucherFeedback: $("#shippingVoucherFeedback"),
    placeOrderButton: $("#placeOrderButton"),
    downloadReceiptBtn: $("#downloadReceiptBtn"),
    emailReceiptBtn: $("#emailReceiptBtn"),
    receiptStatusNote: $("#receiptStatusNote"),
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

      const safeId = escapeHTML(p.id);
      const sizes = SIZES.map((s) => {
        const v = getVariant(p, s);
        const isOut = v.stock <= 0;
        const checked = s === defaultSize ? " checked" : "";
        const disabled = isOut ? " disabled" : "";
        return (
          '<label class="size-option' + (isOut ? " is-out" : "") + '" title="' + (isOut ? "Out of stock" : pesoShort(v.price) + " · " + v.stock + " in stock") + '">' +
          '<input type="radio" name="size-' + safeId + '" value="' + s + '"' + checked + disabled + ">" +
          "<span>" + s + "</span></label>"
        );
      }).join("");

      const frontUrl = resolveAssetUrl(p.image_url);
      const backUrl = resolveAssetUrl(p.back_image_url);
      const mediaHTML = frontUrl
        ? '<img class="product-photo" src="' + escapeHTML(frontUrl) + '" alt="' + escapeHTML(p.name) + '" loading="lazy" decoding="async" data-front="' + escapeHTML(frontUrl) + '"' +
          (backUrl ? ' data-back="' + escapeHTML(backUrl) + '"' : "") + ">" +
          (backUrl ? '<button type="button" class="view-toggle-btn" data-toggle-view="' + safeId + '">See Back View</button>' : "")
        : (ART[p.art] || ART.shirt);

      const allOut = SIZES.every((s) => getVariant(p, s).stock <= 0);
      const guideType = p.art === "trousers" || /\b(pants|trousers|bottom)\b/i.test(p.name) ? "bottom" : "top";
      const ratingHTML = buildProductRatingHTML(p.id);

      return (
        '<article class="product-card" data-id="' + safeId + '">' +
        '<div class="product-media' + (p.image_url ? " has-photo" : "") + '">' +
        (p.badge ? '<span class="product-badge">' + escapeHTML(p.badge) + "</span>" : "") +
        mediaHTML +
        "</div>" +
        '<div class="product-body">' +
        '<span class="eco-tag">' + escapeHTML(p.tag) + "</span>" +
        '<h3 class="product-name">' + escapeHTML(p.name) + "</h3>" +
        ratingHTML +
        '<p class="product-desc">' + escapeHTML(p.desc) + "</p>" +
        '<div class="size-header">' +
        '<p class="size-label" id="size-label-' + safeId + '">Select Size</p>' +
        '<div class="size-header-meta">' +
        '<button type="button" class="size-guide-inline-btn" data-open-size-guide="' + guideType + '">' +
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' +
        '<path d="M21.3 8.7 8.7 21.3c-1 1-2.5 1-3.4 0l-2.6-2.6c-1-1-1-2.5 0-3.4L15.3 2.7c1-1 2.5-1 3.4 0l2.6 2.6c1 1 1 2.5 0 3.4Z"/>' +
        '<path d="m7.5 10.5 2 2"/><path d="m10.5 7.5 2 2"/><path d="m13.5 4.5 2 2"/></svg>' +
        "<span>Size Guide</span></button>" +
        '<span class="stock-status ' + stockInfo.cls + '" data-stock-status>' + stockInfo.text + "</span>" +
        "</div>" +
        "</div>" +
        '<div class="size-selector" role="radiogroup" aria-labelledby="size-label-' + safeId + '">' + sizes + "</div>" +
        '<div class="product-footer">' +
        '<span class="product-price" data-product-price>' + pesoShort(activeVar.price) + "</span>" +
        '<button type="button" class="btn-add" data-add="' + safeId + '"' + (allOut || activeVar.stock <= 0 ? " disabled" : "") + ">" +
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
        if (!p) return "";
        const unitPrice = getVariant(p, item.size).price;
        const safeSize = escapeHTML(item.size);
        const safeQty = Math.max(1, Number(item.qty) || 1);
        const thumbHTML = p.image_url
          ? '<img src="' + escapeHTML(resolveAssetUrl(p.image_url)) + '" alt="' + escapeHTML(p.name) + '" loading="lazy" decoding="async">'
          : (ART[p.art] || ART.shirt);
        return (
          '<li class="cart-item">' +
          '<div class="cart-thumb">' + thumbHTML + "</div>" +
          '<div class="cart-info">' +
          '<div class="cart-top">' +
          "<div>" +
          '<p class="cart-name">' + escapeHTML(p.name) + "</p>" +
          '<p class="cart-meta">Size: <strong>' + safeSize + "</strong> · " + pesoShort(unitPrice) + " each</p>" +
          "</div>" +
          '<button type="button" class="cart-remove" data-remove="' + index + '" aria-label="Remove ' + escapeHTML(p.name) + ' size ' + safeSize + '">Remove</button>' +
          "</div>" +
          '<div class="cart-bottom">' +
          '<div class="qty-control">' +
          '<button type="button" class="qty-btn" data-dec="' + index + '" aria-label="Decrease quantity">−</button>' +
          '<span class="qty-value" aria-live="polite">' + safeQty + "</span>" +
          '<button type="button" class="qty-btn" data-inc="' + index + '" aria-label="Increase quantity">+</button>' +
          "</div>" +
          '<span class="cart-line-total">' + peso(unitPrice * safeQty) + "</span>" +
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

    const totalCartQty = cart.reduce((n, i) => n + (Number(i.qty) || 0), 0);
    if (totalCartQty + 1 > MAX_QTY_PER_ORDER) {
      showToast("Maximum of " + MAX_QTY_PER_ORDER + " total items per order. Contact us for wholesale orders.");
      return false;
    }

    const existing = cart.find((i) => i.id === id && i.size === size);
    const nextQty = existing ? existing.qty + 1 : 1;
    if (nextQty > MAX_QTY_PER_LINE) {
      showToast("Maximum of " + MAX_QTY_PER_LINE + " units per item/size per order.");
      return false;
    }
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
      const totalCartQty = cart.reduce((n, i) => n + (Number(i.qty) || 0), 0);
      if (totalCartQty + delta > MAX_QTY_PER_ORDER) {
        showToast("Maximum of " + MAX_QTY_PER_ORDER + " total items per order.");
        return;
      }
      if (item.qty + delta > MAX_QTY_PER_LINE) {
        showToast("Maximum of " + MAX_QTY_PER_LINE + " units per item/size per order.");
        return;
      }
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

  async function removeItem(index) {
    const item = cart[index];
    if (!item) return;
    const name = findProduct(item.id).name;
    const ok = await window.ltConfirm({
      title: "Remove Item?",
      message: "Remove " + name + " (Size " + item.size + ") from your cart?",
      confirmText: "Remove",
      variant: "danger",
    });
    if (!ok) return;
    cart.splice(index, 1);
    saveCart();
    renderCart();
    showToast(name + " removed from cart");
  }

  function setPageScrollLock(locked) {
    document.documentElement.classList.toggle("no-scroll", locked);
    document.body.classList.toggle("no-scroll", locked);
  }

  /* ---------- Drawer ---------- */
  function openDrawer() {
    lastFocused = document.activeElement;
    el.overlay.hidden = false;
    requestAnimationFrame(() => el.overlay.classList.add("visible"));
    el.cartDrawer.inert = false;
    el.cartDrawer.classList.add("open");
    el.cartDrawer.setAttribute("aria-hidden", "false");
    setPageScrollLock(true);
    el.closeCart.focus();
  }

  function closeDrawer(restoreFocus) {
    el.overlay.classList.remove("visible");
    el.cartDrawer.classList.remove("open");
    el.cartDrawer.setAttribute("aria-hidden", "true");
    el.cartDrawer.inert = true;
    setPageScrollLock(false);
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
    const subtotal = cart.reduce((sum, item) => sum + getVariant(findProduct(item.id), item.size).price * item.qty, 0);
    const shipping = getShippingFee(subtotal);
    if (appliedItemVoucher) {
      const minSpend = Number(appliedItemVoucher.min_spend) || 0;
      if (minSpend > 0 && subtotal < minSpend) removeVoucher("item", true);
    }
    if (appliedShippingVoucher) {
      const minSpend = Number(appliedShippingVoucher.min_spend) || 0;
      if (shipping === 0 || (minSpend > 0 && subtotal < minSpend)) removeVoucher("shipping", true);
    }
    if (el.voucherAccordion && !appliedItemVoucher && !appliedShippingVoucher) {
      el.voucherAccordion.open = false;
    }
    populateVoucherDropdowns();
    renderVoucherUI("item");
    renderVoucherUI("shipping");
    loadPublicVouchers().then(() => {
      populateVoucherDropdowns();
      updateVoucherAccordionBadge();
    });
    updatePaymentUI();
    renderSavedCheckoutCard();
    el.modal.hidden = false;
    setPageScrollLock(true);
    setTimeout(() => $("#fullName").focus(), 50);
  }

  function closeCheckout() {
    el.modal.hidden = true;
    setPageScrollLock(false);
    if (lastFocused) lastFocused.focus();
  }

  function summaryListHTML(items) {
    return items
      .map((item) => {
        const p = findProduct(item.id);
        const name = item.name || (p ? p.name : item.id || "Item");
        const qty = Math.max(1, Number(item.qty) || 1);
        const unitPrice =
          typeof item.unitPrice === "number" && item.unitPrice > 0
            ? item.unitPrice
            : p
            ? getVariant(p, item.size).price
            : 0;
        const lineTotal =
          typeof item.lineTotal === "number" && item.lineTotal > 0
            ? item.lineTotal
            : unitPrice * qty;
        return (
          '<li class="summary-item"><span>' + escapeHTML(name) +
          "<small>Size " + escapeHTML(item.size || "-") + " × " + qty + "</small></span>" +
          '<span class="summary-item-price">' + peso(lineTotal) + "</span></li>"
        );
      })
      .join("");
  }

  function renderSummary() {
    const t = getTotals();
    el.summaryItems.innerHTML = summaryListHTML(cart);
    el.summarySubtotal.textContent = peso(t.subtotal);
    el.summaryShipping.textContent = t.shipping === 0 ? "FREE" : peso(t.shipping);

    if (el.summaryDiscountRow) {
      const hasDiscount = appliedItemVoucher && t.discount > 0;
      el.summaryDiscountRow.hidden = !hasDiscount;
      if (hasDiscount) {
        if (el.summaryDiscountCode) el.summaryDiscountCode.textContent = "(" + appliedItemVoucher.code + ")";
        if (el.summaryDiscount) el.summaryDiscount.textContent = "−" + peso(t.discount);
      }
    }

    if (el.summaryShippingDiscountRow) {
      const hasShipDisc = appliedShippingVoucher && t.shippingDiscount > 0;
      el.summaryShippingDiscountRow.hidden = !hasShipDisc;
      if (hasShipDisc) {
        if (el.summaryShippingDiscountCode) el.summaryShippingDiscountCode.textContent = "(" + appliedShippingVoucher.code + ")";
        if (el.summaryShippingDiscount) el.summaryShippingDiscount.textContent = "−" + peso(t.shippingDiscount);
      }
    }

    el.summaryTotal.textContent = peso(t.total);
    el.gcashAmount.textContent = peso(t.total);
  }

  /* ---------- Dual Discount / Voucher Redemption (Item + Shipping) ---------- */
  const VOUCHER_ENDPOINT = "../api/validate_voucher.php";
  const PUBLIC_VOUCHERS_ENDPOINT = "../api/api_vouchers.php";

  function getVoucherRefs(scope) {
    if (scope === "shipping") {
      return {
        select: el.shippingVoucherSelect,
        input: el.shippingVoucherInput,
        inputRow: el.shippingVoucherInputRow,
        applyBtn: el.applyShippingVoucherBtn,
        appliedBar: el.appliedShippingVoucherBar,
        appliedCode: el.appliedShippingVoucherCode,
        appliedLabel: el.appliedShippingVoucherLabel,
        feedback: el.shippingVoucherFeedback,
        getApplied: () => appliedShippingVoucher,
        setApplied: (v) => { appliedShippingVoucher = v; },
      };
    }
    return {
      select: el.itemVoucherSelect,
      input: el.voucherInput,
      inputRow: el.voucherInputRow,
      applyBtn: el.applyVoucherBtn,
      appliedBar: el.appliedVoucherBar,
      appliedCode: el.appliedVoucherCode,
      appliedLabel: el.appliedVoucherLabel,
      feedback: el.voucherFeedback,
      getApplied: () => appliedItemVoucher,
      setApplied: (v) => { appliedItemVoucher = v; },
    };
  }

  function setVoucherFeedback(scope, msg, type) {
    const refs = getVoucherRefs(scope);
    if (!refs.feedback) return;
    refs.feedback.textContent = msg || "";
    refs.feedback.className = "voucher-feedback" + (type ? " is-" + type : "");
  }

  async function loadPublicVouchers() {
    if (window.location.protocol === "file:") return;
    try {
      const res = await fetch(PUBLIC_VOUCHERS_ENDPOINT, { headers: { Accept: "application/json" } });
      if (!res.ok) return;
      const data = await res.json();
      if (data && data.success === true) {
        publicVouchers = {
          item: Array.isArray(data.item_vouchers) ? data.item_vouchers : [],
          shipping: Array.isArray(data.shipping_vouchers) ? data.shipping_vouchers : [],
        };
      }
    } catch (e) {
      /* ignore if offline */
    }
  }

  function updateVoucherAccordionBadge() {
    if (!el.voucherAccordionBadge) return;
    const appliedCount = (appliedItemVoucher ? 1 : 0) + (appliedShippingVoucher ? 1 : 0);
    if (appliedCount > 0) {
      el.voucherAccordionBadge.textContent = appliedCount + " applied";
      el.voucherAccordionBadge.classList.add("is-applied");
      return;
    }
    el.voucherAccordionBadge.classList.remove("is-applied");
    const subtotal = cart.reduce((sum, item) => sum + getVariant(findProduct(item.id), item.size).price * item.qty, 0);
    const shipping = getShippingFee(subtotal);
    const availCount = publicVouchers.item.length + (shipping > 0 ? publicVouchers.shipping.length : 0);
    el.voucherAccordionBadge.textContent = availCount > 0 ? availCount + " available" : "Optional";
  }

  function populateVoucherDropdowns() {
    const subtotal = cart.reduce((sum, item) => sum + getVariant(findProduct(item.id), item.size).price * item.qty, 0);
    const shipping = getShippingFee(subtotal);

    [
      { scope: "item", list: publicVouchers.item, emptyText: "No public item vouchers available" },
      { scope: "shipping", list: publicVouchers.shipping, emptyText: "No public shipping vouchers available" },
    ].forEach((cfg) => {
      const refs = getVoucherRefs(cfg.scope);
      if (!refs.select) return;
      const applied = refs.getApplied();

      if (cfg.scope === "shipping" && shipping === 0 && subtotal > 0) {
        refs.select.innerHTML =
          '<option value="">Shipping is already FREE' +
          (shippingConfig.freeMin > 0 ? " (orders " + pesoShort(shippingConfig.freeMin) + "+)" : "") +
          "</option>";
        refs.select.disabled = true;
        syncVoucherPicker(refs.select);
        return;
      }

      if (!cfg.list.length) {
        refs.select.innerHTML = '<option value="">' + escapeHTML(cfg.emptyText) + "</option>";
        refs.select.disabled = true;
        syncVoucherPicker(refs.select);
        return;
      }

      const placeholder = cfg.scope === "shipping"
        ? "Choose a shipping voucher (" + cfg.list.length + " available)"
        : "Choose an item voucher (" + cfg.list.length + " available)";

      const opts = ['<option value="">' + escapeHTML(placeholder) + "</option>"];
      cfg.list.forEach((v) => {
        const minSpend = Number(v.min_spend) || 0;
        const needsMore = minSpend > 0 && subtotal < minSpend;
        const selected = applied && applied.code === v.code ? " selected" : "";
        const disabled = needsMore ? " disabled" : "";
        let text = v.code + " — " + v.label;
        if (minSpend > 0) {
          text += needsMore
            ? " (Min. " + pesoShort(minSpend) + " · add " + pesoShort(Math.ceil(minSpend - subtotal)) + " more)"
            : " (Min. " + pesoShort(minSpend) + ")";
        }
        if (v.description) text += " · " + v.description;
        opts.push('<option value="' + escapeHTML(v.code) + '"' + selected + disabled + ">" + escapeHTML(text) + "</option>");
      });

      refs.select.innerHTML = opts.join("");
      refs.select.disabled = false;
      syncVoucherPicker(refs.select);
    });
  }

  function syncVoucherPicker(selectEl) {
    if (!selectEl || !selectEl.parentElement) return;
    selectEl.classList.add("voucher-select-native");

    let picker = selectEl.parentElement.querySelector('.voucher-picker[data-for="' + selectEl.id + '"]');
    if (!picker) {
      picker = document.createElement("div");
      picker.className = "voucher-picker";
      picker.dataset.for = selectEl.id;
      picker.innerHTML =
        '<button type="button" class="voucher-picker-trigger" aria-haspopup="listbox" aria-expanded="false">' +
          '<span class="voucher-picker-label"></span>' +
          '<svg class="voucher-picker-chevron" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
            '<polyline points="5 8 10 13 15 8"/>' +
          '</svg>' +
        '</button>' +
        '<div class="voucher-picker-menu" role="listbox" hidden></div>';
      selectEl.insertAdjacentElement("afterend", picker);

      const trigger = picker.querySelector(".voucher-picker-trigger");
      const menu = picker.querySelector(".voucher-picker-menu");

      trigger.addEventListener("click", (e) => {
        e.stopPropagation();
        if (trigger.disabled) return;
        const willOpen = menu.hidden;
        document.querySelectorAll(".voucher-picker.is-open").forEach((other) => {
          if (other !== picker) {
            other.classList.remove("is-open");
            const om = other.querySelector(".voucher-picker-menu");
            const ot = other.querySelector(".voucher-picker-trigger");
            if (om) om.hidden = true;
            if (ot) ot.setAttribute("aria-expanded", "false");
          }
        });
        menu.hidden = !willOpen;
        picker.classList.toggle("is-open", willOpen);
        trigger.setAttribute("aria-expanded", willOpen ? "true" : "false");
      });

      document.addEventListener("click", (e) => {
        if (!menu.hidden && !picker.contains(e.target)) {
          menu.hidden = true;
          picker.classList.remove("is-open");
          trigger.setAttribute("aria-expanded", "false");
        }
      });

      document.addEventListener("keydown", (e) => {
        if (e.key === "Escape" && !menu.hidden) {
          e.stopImmediatePropagation();
          e.preventDefault();
          menu.hidden = true;
          picker.classList.remove("is-open");
          trigger.setAttribute("aria-expanded", "false");
          trigger.focus();
        }
      });
    }

    const trigger = picker.querySelector(".voucher-picker-trigger");
    const labelEl = picker.querySelector(".voucher-picker-label");
    const menu = picker.querySelector(".voucher-picker-menu");
    const options = Array.from(selectEl.options);
    const activeOpt = options[selectEl.selectedIndex] || options[0];

    trigger.disabled = selectEl.disabled;
    picker.classList.toggle("is-disabled", selectEl.disabled);
    labelEl.textContent = activeOpt ? activeOpt.textContent : "";

    menu.innerHTML = "";
    options.forEach((opt) => {
      if (!opt.value) return;
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "voucher-picker-option" + (opt.selected ? " is-selected" : "");
      btn.setAttribute("role", "option");
      btn.setAttribute("aria-selected", opt.selected ? "true" : "false");
      btn.disabled = opt.disabled;

      const full = opt.textContent || "";
      const dashIdx = full.indexOf(" — ");
      if (dashIdx > 0) {
        const codePart = full.slice(0, dashIdx);
        const restPart = full.slice(dashIdx + 3);
        btn.innerHTML =
          '<span class="voucher-opt-code">' + escapeHTML(codePart) + '</span>' +
          '<span class="voucher-opt-detail">' + escapeHTML(restPart) + '</span>';
      } else {
        btn.innerHTML = '<span class="voucher-opt-detail">' + escapeHTML(full) + '</span>';
      }

      btn.addEventListener("click", () => {
        if (opt.disabled) return;
        selectEl.value = opt.value;
        menu.hidden = true;
        picker.classList.remove("is-open");
        trigger.setAttribute("aria-expanded", "false");
        syncVoucherPicker(selectEl);
        selectEl.dispatchEvent(new Event("change", { bubbles: true }));
      });
      menu.appendChild(btn);
    });
  }

  function renderVoucherUI(scope) {
    const refs = getVoucherRefs(scope);
    const applied = refs.getApplied();
    if (refs.appliedBar && refs.inputRow) {
      if (applied) {
        refs.inputRow.hidden = true;
        refs.appliedBar.hidden = false;
        if (refs.appliedCode) refs.appliedCode.textContent = applied.code;
        if (refs.appliedLabel) refs.appliedLabel.textContent = applied.label || "";
        if (refs.select && refs.select.querySelector('option[value="' + applied.code + '"]')) {
          refs.select.value = applied.code;
          syncVoucherPicker(refs.select);
        }
      } else {
        refs.inputRow.hidden = false;
        refs.appliedBar.hidden = true;
        if (refs.input) refs.input.value = "";
        if (refs.select) {
          refs.select.value = "";
          syncVoucherPicker(refs.select);
        }
      }
    }
    updateVoucherAccordionBadge();
    renderSummary();
  }

  function removeVoucher(scope, silent) {
    const refs = getVoucherRefs(scope);
    refs.setApplied(null);
    setVoucherFeedback(scope, "", "");
    renderVoucherUI(scope);
    if (!silent) showToast(scope === "shipping" ? "Shipping voucher removed" : "Item voucher removed");
  }

  async function applyVoucher(scope, overrideCode) {
    const refs = getVoucherRefs(scope);
    const rawCode = String(overrideCode !== undefined ? overrideCode : (refs.input ? refs.input.value : "")).trim().toUpperCase();
    setVoucherFeedback(scope, "", "");

    if (!rawCode) {
      setVoucherFeedback(scope, "Please select a voucher or enter a code.", "error");
      if (refs.input) refs.input.focus();
      return;
    }

    if (window.location.protocol === "file:") {
      setVoucherFeedback(scope, "Please open the site through XAMPP (http://localhost/...) to redeem vouchers.", "error");
      return;
    }

    const subtotal = cart.reduce((sum, item) => sum + getVariant(findProduct(item.id), item.size).price * item.qty, 0);
    const shipping = getShippingFee(subtotal);
    const emailInput = $("#email");
    const mobileInput = $("#mobile");

    if (refs.applyBtn) {
      refs.applyBtn.disabled = true;
      refs.applyBtn.textContent = "Checking…";
    }

    try {
      const res = await fetch(VOUCHER_ENDPOINT, {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({
          code: rawCode,
          scope: scope,
          subtotal: subtotal,
          shipping: shipping,
          customer_email: emailInput ? emailInput.value.trim().toLowerCase() : "",
          mobile_number: mobileInput ? mobileInput.value.trim() : "",
        }),
      });

      const data = await res.json();
      if (!res.ok || !data || data.success !== true || !data.voucher) {
        setVoucherFeedback(scope, (data && data.message) || "Invalid or expired voucher code.", "error");
        if (refs.select && !refs.getApplied()) refs.select.value = "";
        return;
      }

      refs.setApplied({
        code: data.voucher.code,
        label: data.voucher.label,
        scope: data.voucher.scope || scope,
        discount_type: data.voucher.discount_type,
        discount_value: Number(data.voucher.discount_value) || 0,
        min_spend: Number(data.voucher.min_spend) || 0,
        max_discount: data.voucher.max_discount != null ? Number(data.voucher.max_discount) : null,
        discount_amount: Number(data.discount_amount) || 0,
      });

      renderVoucherUI(scope);
      setVoucherFeedback(scope, "Saved " + peso(Number(data.discount_amount) || 0) + " with " + data.voucher.code + "!", "success");
      showToast((scope === "shipping" ? "Shipping voucher " : "Item voucher ") + data.voucher.code + " applied!");
    } catch (err) {
      setVoucherFeedback(scope, "Cannot verify voucher right now. Make sure XAMPP is running.", "error");
    } finally {
      if (refs.applyBtn) {
        refs.applyBtn.disabled = false;
        refs.applyBtn.textContent = "Apply";
      }
    }
  }

  function selectedPayment() {
    const checked = $('input[name="payment"]:checked', el.form);
    return checked ? checked.value : "cod";
  }

  let receiptPreviewObjectUrl = "";

  function clearReceiptUpload() {
    if (el.paymentReceipt) el.paymentReceipt.value = "";
    if (receiptPreviewObjectUrl) {
      URL.revokeObjectURL(receiptPreviewObjectUrl);
      receiptPreviewObjectUrl = "";
    }
    if (el.receiptPreviewImg) el.receiptPreviewImg.removeAttribute("src");
    if (el.receiptPreviewCard) el.receiptPreviewCard.hidden = true;
    if (el.receiptDropzone) el.receiptDropzone.hidden = false;
    if (el.receiptFileLabel) el.receiptFileLabel.textContent = "Tap to upload payment receipt screenshot";
    clearError("paymentReceipt");
  }

  function handleReceiptFileChange() {
    if (!el.paymentReceipt) return;
    const file = el.paymentReceipt.files && el.paymentReceipt.files[0];
    if (!file) {
      clearReceiptUpload();
      return;
    }
    const allowedTypes = ["image/jpeg", "image/png", "image/webp"];
    if (!allowedTypes.includes(file.type)) {
      clearReceiptUpload();
      setError("paymentReceipt", "Receipt must be a JPG, PNG, or WebP image.");
      return;
    }
    if (file.size > 5 * 1024 * 1024) {
      clearReceiptUpload();
      setError("paymentReceipt", "Receipt screenshot must be 5 MB or smaller.");
      return;
    }
    if (receiptPreviewObjectUrl) URL.revokeObjectURL(receiptPreviewObjectUrl);
    receiptPreviewObjectUrl = URL.createObjectURL(file);
    if (el.receiptPreviewImg) el.receiptPreviewImg.src = receiptPreviewObjectUrl;
    if (el.receiptPreviewName) el.receiptPreviewName.textContent = file.name;
    if (el.receiptPreviewSize) {
      const kb = Math.max(1, Math.round(file.size / 1024));
      el.receiptPreviewSize.textContent = kb >= 1024 ? (file.size / (1024 * 1024)).toFixed(2) + " MB" : kb + " KB";
    }
    if (el.receiptDropzone) el.receiptDropzone.hidden = true;
    if (el.receiptPreviewCard) el.receiptPreviewCard.hidden = false;
    clearError("paymentReceipt");
  }

  function updatePaymentUI() {
    const method = selectedPayment();
    const isGcash = method === "gcash";
    const isPaymongo = method === "paymongo";
    el.gcashBox.hidden = !isGcash;
    el.codNote.hidden = isGcash || isPaymongo;
    if (el.paymongoNote) el.paymongoNote.hidden = !isPaymongo;
    el.gcashRef.required = isGcash;
    if (el.paymentReceipt) el.paymentReceipt.required = isGcash;
    if (!isGcash) {
      clearError("gcashRef");
      clearError("paymentReceipt");
    }
    if (el.placeOrderButton && !el.placeOrderButton.disabled) {
      el.placeOrderButton.textContent = isPaymongo ? "Proceed to PayMongo" : "Place Order";
    }
  }

  /* ---------- QR Code (decorative fallback if no real QR image exists) ---------- */
  function buildQR() {
    if (!el.qrCode || $("#gcashQrImg")) return;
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
      '<text x="' + (mid + 0.02) + '" y="' + (mid + 1.35) + '" text-anchor="middle" font-family="DM Sans, Arial, sans-serif" font-weight="700" font-size="3.8" fill="#FFFFFF">G</text>' +
      "</svg>";
  }

  /* ---------- Structured Address Selector (PSGC Cascading Dropdowns) ---------- */
  const PSGC_BASE = "https://psgc.gitlab.io/api";
  const psgcCache = new Map();
  let phApiFailed = false;

  const addrEl = {
    country: () => $("#addrCountry"),
    phWrap: () => $("#phAddressFields"),
    intlWrap: () => $("#intlAddressFields"),
    region: () => $("#addrRegion"),
    province: () => $("#addrProvince"),
    city: () => $("#addrCity"),
    barangay: () => $("#addrBarangay"),
    intlRegion: () => $("#addrIntlRegion"),
    intlCity: () => $("#addrIntlCity"),
    street: () => $("#addrStreet"),
    postal: () => $("#addrPostal"),
    hidden: () => $("#address"),
    preview: () => $("#addressPreview"),
    previewText: () => $("#addressPreviewText"),
  };

  function isPhDropdownMode() {
    const c = addrEl.country();
    return Boolean(c && c.value === "Philippines" && !phApiFailed);
  }

  async function fetchPSGC(path) {
    if (psgcCache.has(path)) return psgcCache.get(path);
    const res = await fetch(PSGC_BASE + path, { headers: { Accept: "application/json" } });
    if (!res.ok) throw new Error("PSGC request failed (" + res.status + ")");
    const data = await res.json();
    if (!Array.isArray(data)) throw new Error("Unexpected PSGC payload");
    psgcCache.set(path, data);
    return data;
  }

  function setSelectOptions(selectEl, items, placeholder, labelFn) {
    if (!selectEl) return;
    const opts = ['<option value="">' + escapeHTML(placeholder) + "</option>"];
    items.forEach((item) => {
      const label = labelFn ? labelFn(item) : item.name;
      opts.push(
        '<option value="' + escapeHTML(item.code) + '" data-name="' + escapeHTML(label) + '">' +
          escapeHTML(label) +
        "</option>"
      );
    });
    selectEl.innerHTML = opts.join("");
    selectEl.disabled = false;
  }

  function resetSelect(selectEl, placeholder, disabled) {
    if (!selectEl) return;
    selectEl.innerHTML = '<option value="">' + escapeHTML(placeholder) + "</option>";
    selectEl.value = "";
    selectEl.disabled = Boolean(disabled);
    clearError(selectEl.id);
  }

  function selectedOptionLabel(selectEl) {
    if (!selectEl || !selectEl.value) return "";
    const opt = selectEl.options[selectEl.selectedIndex];
    return opt ? (opt.dataset.name || opt.textContent || "").trim() : "";
  }

  function formatBarangay(name) {
    if (!name) return "";
    return /^(brgy\.?|barangay)\s/i.test(name) ? name : "Brgy. " + name;
  }

  function composeFullAddress() {
    const country = addrEl.country() ? addrEl.country().value.trim() : "";
    const street = addrEl.street() ? addrEl.street().value.trim() : "";
    const postal = addrEl.postal() ? addrEl.postal().value.trim() : "";
    let parts = [];

    if (isPhDropdownMode()) {
      const brgy = formatBarangay(selectedOptionLabel(addrEl.barangay()));
      const city = selectedOptionLabel(addrEl.city());
      const province = selectedOptionLabel(addrEl.province());
      const region = selectedOptionLabel(addrEl.region());
      parts = [street, brgy, city, province, region, postal, country].filter(Boolean);
    } else {
      const intlCity = addrEl.intlCity() ? addrEl.intlCity().value.trim() : "";
      const intlRegion = addrEl.intlRegion() ? addrEl.intlRegion().value.trim() : "";
      parts = [street, intlCity, intlRegion, postal, country].filter(Boolean);
    }

    const full = parts.join(", ");
    if (addrEl.hidden()) addrEl.hidden().value = full;

    const preview = addrEl.preview();
    const previewText = addrEl.previewText();
    if (preview && previewText) {
      if (parts.length >= 2) {
        previewText.textContent = full;
        preview.hidden = false;
      } else {
        previewText.textContent = "";
        preview.hidden = true;
      }
    }
    return full;
  }

  function syncAddressModeUI() {
    const usePh = isPhDropdownMode();
    const phWrap = addrEl.phWrap();
    const intlWrap = addrEl.intlWrap();
    if (phWrap) phWrap.hidden = !usePh;
    if (intlWrap) intlWrap.hidden = usePh;

    ["addrRegion", "addrProvince", "addrCity", "addrBarangay"].forEach((id) => {
      const field = $("#" + id);
      if (field) field.required = usePh;
      if (!usePh) clearError(id);
    });
    ["addrIntlRegion", "addrIntlCity"].forEach((id) => {
      const field = $("#" + id);
      if (field) field.required = !usePh;
      if (usePh) clearError(id);
    });

    const postal = addrEl.postal();
    if (postal) {
      const isPh = addrEl.country() && addrEl.country().value === "Philippines";
      postal.inputMode = isPh ? "numeric" : "text";
      postal.placeholder = isPh ? "e.g. 1100" : "e.g. 90001";
    }
    composeFullAddress();
  }

  function enableManualFallback() {
    phApiFailed = true;
    syncAddressModeUI();
  }

  async function loadRegions() {
    const regionSel = addrEl.region();
    if (!regionSel) return;
    resetSelect(regionSel, "Loading regions…", true);
    resetSelect(addrEl.province(), "Select Region first", true);
    resetSelect(addrEl.city(), "Select Province first", true);
    resetSelect(addrEl.barangay(), "Select City / Municipality first", true);

    try {
      const regions = await fetchPSGC("/regions/");
      const sorted = regions.slice().sort((a, b) => {
        if (a.code === "130000000") return -1;
        if (b.code === "130000000") return 1;
        return String(a.code).localeCompare(String(b.code));
      });
      setSelectOptions(regionSel, sorted, "Select Region", (r) =>
        r.regionName && r.regionName !== r.name ? r.regionName + " — " + r.name : r.name
      );
    } catch (err) {
      enableManualFallback();
    }
  }

  async function handleRegionChange() {
    const regionCode = addrEl.region().value;
    resetSelect(addrEl.province(), "Select Province", true);
    resetSelect(addrEl.city(), "Select Province first", true);
    resetSelect(addrEl.barangay(), "Select City / Municipality first", true);
    composeFullAddress();

    if (!regionCode) {
      resetSelect(addrEl.province(), "Select Region first", true);
      return;
    }

    resetSelect(addrEl.province(), "Loading provinces…", true);
    try {
      const provinces = await fetchPSGC("/regions/" + regionCode + "/provinces/");
      if (provinces.length === 0) {
        // Regions without provinces (e.g., NCR / Metro Manila)
        const provLabel = regionCode === "130000000" ? "Metro Manila" : selectedOptionLabel(addrEl.region());
        addrEl.province().innerHTML =
          '<option value="NCR_METRO_MANILA" data-name="' + escapeHTML(provLabel) + '" selected>' +
            escapeHTML(provLabel) +
          "</option>";
        addrEl.province().disabled = false;
        clearError("addrProvince");
        await loadCitiesForPath("/regions/" + regionCode + "/cities-municipalities/");
      } else {
        const sorted = provinces.slice().sort((a, b) => a.name.localeCompare(b.name));
        setSelectOptions(addrEl.province(), sorted, "Select Province");
      }
      composeFullAddress();
    } catch (err) {
      enableManualFallback();
    }
  }

  async function loadCitiesForPath(path) {
    resetSelect(addrEl.city(), "Loading cities / municipalities…", true);
    resetSelect(addrEl.barangay(), "Select City / Municipality first", true);
    try {
      const cities = await fetchPSGC(path);
      const sorted = cities.slice().sort((a, b) => a.name.localeCompare(b.name));
      setSelectOptions(addrEl.city(), sorted, "Select City / Municipality");
      composeFullAddress();
    } catch (err) {
      enableManualFallback();
    }
  }

  async function handleProvinceChange() {
    const provinceCode = addrEl.province().value;
    resetSelect(addrEl.city(), "Select Province first", true);
    resetSelect(addrEl.barangay(), "Select City / Municipality first", true);
    composeFullAddress();

    if (!provinceCode || provinceCode === "NCR_METRO_MANILA") return;
    await loadCitiesForPath("/provinces/" + provinceCode + "/cities-municipalities/");
  }

  async function handleCityChange() {
    const cityCode = addrEl.city().value;
    resetSelect(addrEl.barangay(), "Select City / Municipality first", true);
    composeFullAddress();

    if (!cityCode) return;
    resetSelect(addrEl.barangay(), "Loading barangays…", true);
    try {
      const barangays = await fetchPSGC("/cities-municipalities/" + cityCode + "/barangays/");
      const sorted = barangays.slice().sort((a, b) => a.name.localeCompare(b.name));
      setSelectOptions(addrEl.barangay(), sorted, "Select Barangay");
      composeFullAddress();
    } catch (err) {
      enableManualFallback();
    }
  }

  function resetAddressSelector() {
    if (addrEl.country()) addrEl.country().value = "Philippines";
    syncAddressModeUI();
    if (isPhDropdownMode()) {
      loadRegions();
    }
    composeFullAddress();
  }

  /* ---------- Remember Checkout Details (Device-Local) ---------- */
  function loadSavedCheckoutDetails() {
    try {
      const raw = localStorage.getItem(SAVED_CHECKOUT_KEY);
      if (!raw) return null;
      const parsed = JSON.parse(raw);
      if (!parsed || typeof parsed !== "object") return null;
      if (!parsed.fullName && !parsed.email && !parsed.mobile) return null;
      if (parsed.savedAt) {
        const savedTs = Date.parse(parsed.savedAt);
        if (!Number.isNaN(savedTs) && Date.now() - savedTs > SAVED_CHECKOUT_TTL_MS) {
          try {
            localStorage.removeItem(SAVED_CHECKOUT_KEY);
          } catch (_) {
            /* ignore */
          }
          return null;
        }
      }
      return parsed;
    } catch (e) {
      return null;
    }
  }

  function saveCheckoutDetailsFromForm() {
    const country = addrEl.country() ? addrEl.country().value.trim() : "Philippines";
    const usePh = isPhDropdownMode();
    const profile = {
      version: 1,
      savedAt: new Date().toISOString(),
      fullName: ($("#fullName") ? $("#fullName").value : "").trim(),
      email: ($("#email") ? $("#email").value : "").trim().toLowerCase(),
      mobile: ($("#mobile") ? $("#mobile").value : "").trim(),
      country: country || "Philippines",
      regionCode: usePh && addrEl.region() ? addrEl.region().value : "",
      regionName: usePh ? selectedOptionLabel(addrEl.region()) : "",
      provinceCode: usePh && addrEl.province() ? addrEl.province().value : "",
      provinceName: usePh ? selectedOptionLabel(addrEl.province()) : "",
      cityCode: usePh && addrEl.city() ? addrEl.city().value : "",
      cityName: usePh ? selectedOptionLabel(addrEl.city()) : "",
      barangayCode: usePh && addrEl.barangay() ? addrEl.barangay().value : "",
      barangayName: usePh ? selectedOptionLabel(addrEl.barangay()) : "",
      intlRegion: addrEl.intlRegion() ? addrEl.intlRegion().value.trim() : "",
      intlCity: addrEl.intlCity() ? addrEl.intlCity().value.trim() : "",
      street: addrEl.street() ? addrEl.street().value.trim() : "",
      postal: addrEl.postal() ? addrEl.postal().value.trim() : "",
      fullAddressPreview: composeFullAddress(),
      payment: ["gcash", "paymongo"].includes(selectedPayment()) ? selectedPayment() : "cod",
    };

    try {
      localStorage.setItem(SAVED_CHECKOUT_KEY, JSON.stringify(profile));
    } catch (e) {
      // Ignore storage quota / private-mode restrictions
    }
    renderSavedCheckoutCard();
  }

  function clearSavedCheckoutDetails() {
    try {
      localStorage.removeItem(SAVED_CHECKOUT_KEY);
    } catch (e) {
      // Ignore storage errors
    }
    if (el.rememberCheckoutDetails) el.rememberCheckoutDetails.checked = false;
    renderSavedCheckoutCard();
    showToast("Saved details removed from this device.");
  }

  function setSavedDetailsPreviewOpen(isOpen) {
    if (el.savedDetailsPreview) el.savedDetailsPreview.hidden = !isOpen;
    if (el.toggleSavedDetailsBtn) {
      el.toggleSavedDetailsBtn.setAttribute("aria-expanded", String(Boolean(isOpen)));
      el.toggleSavedDetailsBtn.textContent = isOpen ? "Hide" : "View";
    }
  }

  function renderSavedCheckoutCard() {
    if (!el.savedDetailsCard) return;
    const saved = loadSavedCheckoutDetails();
    if (!saved) {
      el.savedDetailsCard.hidden = true;
      setSavedDetailsPreviewOpen(false);
      return;
    }

    if (el.savedDetailsName) {
      el.savedDetailsName.textContent = saved.fullName || saved.email || "Saved Customer";
    }
    if (el.savedDetailsMeta) {
      const addrShort =
        saved.fullAddressPreview ||
        [saved.street, saved.cityName || saved.intlCity, saved.country].filter(Boolean).join(", ");
      const paymentLabel =
        saved.payment === "paymongo"
          ? "PayMongo (Instant Online Payment)"
          : saved.payment === "gcash"
          ? "Online Payment (InstaPay / QR Ph)"
          : "Cash on Delivery (COD)";
      const lines = [
        saved.mobile ? "<strong>Mobile:</strong> " + escapeHTML(saved.mobile) : "",
        saved.email ? "<strong>Email:</strong> " + escapeHTML(saved.email) : "",
        addrShort ? "<strong>Address:</strong> " + escapeHTML(addrShort) : "",
        "<strong>Payment:</strong> " + escapeHTML(paymentLabel),
      ].filter(Boolean);
      el.savedDetailsMeta.innerHTML = lines.join("<br>");
    }
    setSavedDetailsPreviewOpen(false);
    el.savedDetailsCard.hidden = false;
  }

  function selectOptionByValue(selectEl, value) {
    if (!selectEl || !value) return false;
    const hasMatch = Array.from(selectEl.options).some((opt) => opt.value === value);
    if (!hasMatch) return false;
    selectEl.value = value;
    return true;
  }

  let isApplyingSavedDetails = false;

  async function applySavedCheckoutDetails() {
    if (isApplyingSavedDetails) return;
    const saved = loadSavedCheckoutDetails();
    if (!saved) {
      renderSavedCheckoutCard();
      return;
    }

    isApplyingSavedDetails = true;
    const btn = el.useSavedDetailsBtn;
    const originalLabel = btn ? btn.textContent : "Use Saved Details";
    if (btn) {
      btn.disabled = true;
      btn.textContent = "Filling…";
    }

    try {
      if ($("#fullName")) $("#fullName").value = saved.fullName || "";
      if ($("#email")) $("#email").value = saved.email || "";
      if ($("#mobile")) $("#mobile").value = saved.mobile || "";
      if (addrEl.street()) addrEl.street().value = saved.street || "";
      if (addrEl.postal()) addrEl.postal().value = saved.postal || "";

      if (addrEl.country()) {
        if (!selectOptionByValue(addrEl.country(), saved.country || "Philippines")) {
          addrEl.country().value = "Philippines";
        }
      }

      syncAddressModeUI();

      if (addrEl.country() && addrEl.country().value === "Philippines" && isPhDropdownMode()) {
        if (addrEl.region() && addrEl.region().options.length <= 1) {
          await loadRegions();
        }
        if (isPhDropdownMode() && saved.regionCode && selectOptionByValue(addrEl.region(), saved.regionCode)) {
          await handleRegionChange();
          if (isPhDropdownMode() && saved.provinceCode && selectOptionByValue(addrEl.province(), saved.provinceCode)) {
            if (saved.provinceCode !== "NCR_METRO_MANILA") {
              await handleProvinceChange();
            }
          }
          if (isPhDropdownMode() && saved.cityCode && selectOptionByValue(addrEl.city(), saved.cityCode)) {
            await handleCityChange();
          }
          if (isPhDropdownMode() && saved.barangayCode) {
            selectOptionByValue(addrEl.barangay(), saved.barangayCode);
          }
        }
        // If PSGC fell back to manual inputs mid-restore, fill manual fields from saved names
        if (!isPhDropdownMode()) {
          if (addrEl.intlRegion()) {
            addrEl.intlRegion().value =
              saved.intlRegion || [saved.provinceName, saved.regionName].filter(Boolean).join(", ");
          }
          if (addrEl.intlCity()) {
            addrEl.intlCity().value =
              saved.intlCity ||
              [saved.cityName, saved.barangayName ? formatBarangay(saved.barangayName) : ""].filter(Boolean).join(", ");
          }
        }
      } else {
        if (addrEl.intlRegion()) {
          addrEl.intlRegion().value =
            saved.intlRegion || [saved.provinceName, saved.regionName].filter(Boolean).join(", ");
        }
        if (addrEl.intlCity()) {
          addrEl.intlCity().value =
            saved.intlCity ||
            [saved.cityName, saved.barangayName ? formatBarangay(saved.barangayName) : ""].filter(Boolean).join(", ");
        }
      }

      let preferredPayment = ["gcash", "paymongo"].includes(saved.payment) ? saved.payment : "cod";
      if (preferredPayment === "paymongo" && el.paymongoOptionWrap && el.paymongoOptionWrap.hidden) {
        preferredPayment = "cod";
      }
      const payRadio = $('input[name="payment"][value="' + preferredPayment + '"]', el.form);
      if (payRadio) payRadio.checked = true;
      updatePaymentUI();

      composeFullAddress();
      populateVoucherDropdowns();
      updateVoucherAccordionBadge();
      renderSummary();

      [
        "fullName",
        "email",
        "mobile",
        "addrCountry",
        "addrRegion",
        "addrProvince",
        "addrCity",
        "addrBarangay",
        "addrIntlRegion",
        "addrIntlCity",
        "addrStreet",
        "addrPostal",
      ].forEach((id) => clearError(id));

      if (el.rememberCheckoutDetails) el.rememberCheckoutDetails.checked = true;
      showToast("Saved details filled in!");
    } finally {
      isApplyingSavedDetails = false;
      if (btn) {
        btn.disabled = false;
        btn.textContent = originalLabel;
      }
    }
  }

  function initAddressSelector() {
    if (!addrEl.country()) return;

    addrEl.country().addEventListener("change", () => {
      syncAddressModeUI();
      if (isPhDropdownMode() && addrEl.region().options.length <= 1) {
        loadRegions();
      }
      validateField("addrCountry");
      populateVoucherDropdowns();
      updateVoucherAccordionBadge();
      renderSummary();
    });

    addrEl.region().addEventListener("change", () => {
      handleRegionChange();
      if (addrEl.region().closest(".form-group").classList.contains("invalid")) validateField("addrRegion");
    });

    addrEl.province().addEventListener("change", () => {
      handleProvinceChange();
      if (addrEl.province().closest(".form-group").classList.contains("invalid")) validateField("addrProvince");
    });

    addrEl.city().addEventListener("change", () => {
      handleCityChange();
      if (addrEl.city().closest(".form-group").classList.contains("invalid")) validateField("addrCity");
    });

    addrEl.barangay().addEventListener("change", () => {
      composeFullAddress();
      if (addrEl.barangay().closest(".form-group").classList.contains("invalid")) validateField("addrBarangay");
    });

    ["addrIntlRegion", "addrIntlCity", "addrStreet", "addrPostal"].forEach((id) => {
      const input = $("#" + id);
      if (!input) return;
      input.addEventListener("input", () => {
        if (id === "addrPostal" && addrEl.country().value === "Philippines") {
          input.value = input.value.replace(/\D/g, "").slice(0, 4);
        }
        composeFullAddress();
        if (input.closest(".form-group").classList.contains("invalid")) validateField(id);
      });
      input.addEventListener("blur", () => {
        if (input.value.trim() !== "") validateField(id);
      });
    });

    syncAddressModeUI();
    loadRegions();
  }

  /* ---------- Validation ---------- */
  function setError(field, msg) {
    const input = $("#" + field);
    if (!input) return;
    const group = input.closest(".form-group");
    if (group) group.classList.add("invalid");
    input.setAttribute("aria-invalid", "true");
    input.setAttribute("aria-describedby", field + "Error");
    const errEl = $("#" + field + "Error");
    if (errEl) errEl.textContent = msg;
  }

  function clearError(field) {
    const input = $("#" + field);
    if (!input) return;
    const group = input.closest(".form-group");
    if (group) group.classList.remove("invalid");
    input.removeAttribute("aria-invalid");
    const errEl = $("#" + field + "Error");
    if (errEl) errEl.textContent = "";
  }

  function validateField(field) {
    const input = $("#" + field);
    if (!input) return true;
    const value = input.value.trim();
    switch (field) {
      case "fullName":
        if (value.length < 2) return setError(field, "Please enter your full name."), false;
        break;
      case "email":
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value))
          return setError(field, "Please enter a valid email address."), false;
        break;
      case "mobile": {
        const digits = value.replace(/[\s\-()]/g, "");
        const country = getSelectedCountry();
        const isPH = !country || country.toLowerCase() === "philippines";
        if (isPH) {
          if (!/^(09\d{9}|\+639\d{9})$/.test(digits))
            return setError(field, "Enter a valid PH mobile number (e.g. 09171234567)."), false;
        } else if (!/^\+?\d{7,15}$/.test(digits)) {
          return setError(field, "Enter a valid international phone number (e.g. +1 555 234 5678)."), false;
        }
        break;
      }
      case "addrCountry":
        if (!value) return setError(field, "Please select your country."), false;
        break;
      case "addrRegion":
        if (isPhDropdownMode() && !value) return setError(field, "Please select your region."), false;
        break;
      case "addrProvince":
        if (isPhDropdownMode() && !value) return setError(field, "Please select your province."), false;
        break;
      case "addrCity":
        if (isPhDropdownMode() && !value) return setError(field, "Please select your city or municipality."), false;
        break;
      case "addrBarangay":
        if (isPhDropdownMode() && !value) return setError(field, "Please select your barangay."), false;
        break;
      case "addrIntlRegion":
        if (!isPhDropdownMode() && value.length < 2)
          return setError(field, "Please enter your state, province, or region."), false;
        break;
      case "addrIntlCity":
        if (!isPhDropdownMode() && value.length < 2)
          return setError(field, "Please enter your city or town."), false;
        break;
      case "addrStreet":
        if (value.length < 4)
          return setError(field, "Please enter your street name, building, or house/unit number."), false;
        break;
      case "addrPostal": {
        const isPh = addrEl.country() && addrEl.country().value === "Philippines";
        if (isPh && !/^\d{4}$/.test(value))
          return setError(field, "Enter a valid 4-digit PH postal code (e.g. 1100)."), false;
        if (!isPh && value.length < 3)
          return setError(field, "Please enter your postal / ZIP code."), false;
        break;
      }
      case "address":
        if (composeFullAddress().length < 10)
          return setError("addrStreet", "Please complete your delivery address."), false;
        break;
      case "gcashRef":
        if (selectedPayment() !== "gcash") break;
        if (!/^[A-Za-z0-9-]{6,30}$/.test(value.replace(/\s/g, "")))
          return setError(field, "Enter your payment reference number (6–30 letters or numbers)."), false;
        break;
      case "paymentReceipt": {
        if (selectedPayment() !== "gcash") break;
        const file = el.paymentReceipt && el.paymentReceipt.files && el.paymentReceipt.files[0];
        if (!file)
          return setError(field, "Please upload your payment receipt screenshot along with the reference number."), false;
        if (!["image/jpeg", "image/png", "image/webp"].includes(file.type))
          return setError(field, "Receipt must be a JPG, PNG, or WebP image."), false;
        if (file.size > 5 * 1024 * 1024)
          return setError(field, "Receipt screenshot must be 5 MB or smaller."), false;
        break;
      }
    }
    clearError(field);
    return true;
  }

  function validateForm() {
    composeFullAddress();
    const addressFields = isPhDropdownMode()
      ? ["addrCountry", "addrRegion", "addrProvince", "addrCity", "addrBarangay", "addrStreet", "addrPostal"]
      : ["addrCountry", "addrIntlRegion", "addrIntlCity", "addrStreet", "addrPostal"];
    const fields = ["fullName", "email", "mobile"].concat(addressFields, ["gcashRef", "paymentReceipt"]);
    let firstInvalid = null;
    fields.forEach((f) => {
      if (!validateField(f) && !firstInvalid) firstInvalid = f;
    });
    if (firstInvalid && $("#" + firstInvalid)) $("#" + firstInvalid).focus();
    return !firstInvalid;
  }

  /* ---------- Place Order (PHP + MySQL backend) ---------- */
  const ORDER_ENDPOINT = "../api/place_order.php";
  let pendingIdempotencyKey = "";
  let pendingIdempotencyFingerprint = "";

  function createIdempotencyKey() {
    if (window.crypto && typeof window.crypto.randomUUID === "function") {
      return "lt-" + window.crypto.randomUUID();
    }
    return "lt-" + Date.now().toString(36) + "-" + Math.random().toString(36).slice(2, 12) + "-" + Math.random().toString(36).slice(2, 10);
  }

  // Maps server-side field names to the form input IDs
  const SERVER_FIELD_MAP = {
    customer_name: "fullName",
    customer_email: "email",
    mobile_number: "mobile",
    delivery_address: "addrStreet",
    gcash_reference: "gcashRef",
    payment_receipt: "paymentReceipt",
  };

  function setPlacingState(isPlacing) {
    el.placeOrderButton.disabled = isPlacing;
    const isPaymongo = selectedPayment() === "paymongo";
    el.placeOrderButton.textContent = isPlacing
      ? (isPaymongo ? "Opening PayMongo…" : "Placing Order…")
      : (isPaymongo ? "Proceed to PayMongo" : "Place Order");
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
    const isPaymongo = payment === "paymongo";
    const ok = await window.ltConfirm({
      title: isPaymongo ? "Proceed to PayMongo Checkout" : "Confirm Your Order",
      message: isPaymongo
        ? "Continue to PayMongo Secure Checkout for " +
          peso(totals.total) +
          "?\nOnce your payment succeeds, you will be redirected back here automatically."
        : "Place this order for " +
          peso(totals.total) +
          "?\nPlease make sure your delivery address and payment details are correct.",
      confirmText: isPaymongo ? "Continue to PayMongo" : "Yes, Place Order",
    });
    if (!ok) return;
    const gcashRef = String(data.get("gcashRef") || "").replace(/\s/g, "");
    const receiptFile = el.paymentReceipt && el.paymentReceipt.files ? el.paymentReceipt.files[0] : null;
    const items = cart.map((i) => ({ id: i.id, size: i.size, qty: i.qty }));

    const paymentMethodLabel =
      payment === "paymongo" ? "PayMongo" : payment === "gcash" ? "Online Payment" : "COD";

    const payload = {
      customer_name: String(data.get("fullName") || "").trim(),
      customer_email: String(data.get("email") || "").trim().toLowerCase(),
      mobile_number: String(data.get("mobile") || "").trim(),
      delivery_country: getSelectedCountry(),
      delivery_address: composeFullAddress(),
      order_notes: String(data.get("notes") || "").trim(),
      items_json: items,
      total_amount: totals.total,
      payment_method: paymentMethodLabel,
      gcash_reference: payment === "gcash" ? gcashRef : "",
      voucher_code: appliedItemVoucher ? appliedItemVoucher.code : "",
      shipping_voucher_code: appliedShippingVoucher ? appliedShippingVoucher.code : "",
    };

    const fingerprint = JSON.stringify({
      email: payload.customer_email,
      mobile: payload.mobile_number,
      address: payload.delivery_address,
      items: payload.items_json,
      total: payload.total_amount,
      payment: payload.payment_method,
      ref: payload.gcash_reference,
      receipt: receiptFile ? receiptFile.name + ":" + receiptFile.size : "",
      v1: payload.voucher_code,
      v2: payload.shipping_voucher_code,
    });
    if (!pendingIdempotencyKey || pendingIdempotencyFingerprint !== fingerprint) {
      pendingIdempotencyKey = createIdempotencyKey();
      pendingIdempotencyFingerprint = fingerprint;
    }
    payload.idempotency_key = pendingIdempotencyKey;

    setPlacingState(true);

    try {
      let fetchOpts;
      if (payment === "gcash" && receiptFile) {
        const fd = new FormData();
        Object.keys(payload).forEach((k) => {
          fd.append(k, k === "items_json" ? JSON.stringify(payload[k]) : String(payload[k] ?? ""));
        });
        fd.append("payment_receipt", receiptFile);
        fetchOpts = {
          method: "POST",
          headers: { Accept: "application/json" },
          body: fd,
        };
      } else {
        fetchOpts = {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
          },
          body: JSON.stringify(payload),
        };
      }

      const response = await fetch(ORDER_ENDPOINT, fetchOpts);

      let result;
      try {
        result = await response.json();
      } catch (parseError) {
        throw new Error("The server returned an invalid response. Is PHP running in XAMPP?");
      }

      if (!response.ok || !result || result.success !== true) {
        if (result && result.errors) {
          if (result.errors.voucher_code) {
            if (el.voucherAccordion) el.voucherAccordion.open = true;
            setVoucherFeedback("item", result.errors.voucher_code, "error");
          }
          if (result.errors.shipping_voucher_code) {
            if (el.voucherAccordion) el.voucherAccordion.open = true;
            setVoucherFeedback("shipping", result.errors.shipping_voucher_code, "error");
          }
          Object.keys(result.errors).forEach((key) => {
            if (SERVER_FIELD_MAP[key]) setError(SERVER_FIELD_MAP[key], result.errors[key]);
          });
          const firstKey = Object.keys(result.errors).find((k) => SERVER_FIELD_MAP[k]);
          if (firstKey && $("#" + SERVER_FIELD_MAP[firstKey])) $("#" + SERVER_FIELD_MAP[firstKey]).focus();
        }
        throw new Error((result && result.message) || "Unable to place your order. Please try again.");
      }

      // PayMongo redirect flow: validate PayMongo URL, save form prefs if requested, then redirect
      if (result.paymongo_checkout_url) {
        if (!isTrustedPayMongoUrl(result.paymongo_checkout_url)) {
          throw new Error("Received an invalid payment redirect URL. Please try again.");
        }
        if (el.rememberCheckoutDetails && el.rememberCheckoutDetails.checked) {
          saveCheckoutDetailsFromForm();
        }
        pendingIdempotencyKey = "";
        pendingIdempotencyFingerprint = "";
        window.location.href = result.paymongo_checkout_url;
        return;
      }

      const order = {
        id: "#" + result.tracking_id,
        trackingCode: String(result.tracking_id),
        name: payload.customer_name,
        email: payload.customer_email,
        mobile: payload.mobile_number,
        address: payload.delivery_address,
        notes: payload.order_notes,
        payment:
          payload.payment_method !== "COD"
            ? "Online Payment / InstaPay (Ref. " + payload.gcash_reference + ")"
            : "Cash on Delivery (COD)",
        items: items.map((i) => {
          const p = findProduct(i.id);
          const unitPrice = getVariant(p, i.size).price;
          return {
            id: i.id,
            name: p ? p.name : i.id,
            size: i.size,
            qty: i.qty,
            unitPrice: unitPrice,
            lineTotal: unitPrice * i.qty,
          };
        }),
        voucherCode: result.voucher_code || null,
        voucherLabel: result.voucher_label || null,
        shippingVoucherCode: result.shipping_voucher_code || null,
        shippingVoucherLabel: result.shipping_voucher_label || null,
        totals: {
          subtotal: Number(result.subtotal),
          shipping: Number(result.shipping),
          discount: Number(result.discount_amount) || 0,
          shippingDiscount: Number(result.shipping_discount_amount) || 0,
          total: Number(result.total_amount),
        },
        date: new Date(result.created_at || Date.now()).toLocaleString("en-PH", {
          dateStyle: "medium",
          timeStyle: "short",
        }),
        emailSent: Boolean(result.email_sent),
      };

      lastConfirmedOrder = order;
      if (el.rememberCheckoutDetails && el.rememberCheckoutDetails.checked) {
        saveCheckoutDetailsFromForm();
      }
      showConfirmation(order);

      // Clear cart, vouchers, idempotency key, reset form & refresh live stock/vouchers after the order is saved
      pendingIdempotencyKey = "";
      pendingIdempotencyFingerprint = "";
      cart = [];
      appliedItemVoucher = null;
      appliedShippingVoucher = null;
      setVoucherFeedback("item", "", "");
      setVoucherFeedback("shipping", "", "");
      saveCart();
      renderCart();
      renderVoucherUI("item");
      renderVoucherUI("shipping");
      el.form.reset();
      clearReceiptUpload();
      resetAddressSelector();
      updatePaymentUI();
      await Promise.all([loadProductsFromServer(), loadPublicVouchers()]);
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
    $("#confirmEmail").textContent = order.email || "—";
    $("#confirmMobile").textContent = order.mobile;
    $("#confirmAddress").textContent = order.address;
    $("#confirmNotes").textContent = order.notes || "—";
    $("#confirmPayment").textContent = order.payment;
    $("#confirmDate").textContent = order.date;
    $("#confirmItems").innerHTML = summaryListHTML(order.items);
    $("#confirmSubtotal").textContent = peso(order.totals.subtotal);
    $("#confirmShipping").textContent = order.totals.shipping === 0 ? "FREE" : peso(order.totals.shipping);
    const confirmDiscRow = $("#confirmDiscountRow");
    if (confirmDiscRow) {
      const hasDisc = Number(order.totals.discount) > 0;
      confirmDiscRow.hidden = !hasDisc;
      if (hasDisc) {
        const codeEl = $("#confirmDiscountCode");
        if (codeEl) codeEl.textContent = order.voucherCode ? "(" + order.voucherCode + ")" : "";
        const valEl = $("#confirmDiscount");
        if (valEl) valEl.textContent = "−" + peso(order.totals.discount);
      }
    }
    const confirmShipDiscRow = $("#confirmShippingDiscountRow");
    if (confirmShipDiscRow) {
      const hasShipDisc = Number(order.totals.shippingDiscount) > 0;
      confirmShipDiscRow.hidden = !hasShipDisc;
      if (hasShipDisc) {
        const codeEl = $("#confirmShippingDiscountCode");
        if (codeEl) codeEl.textContent = order.shippingVoucherCode ? "(" + order.shippingVoucherCode + ")" : "";
        const valEl = $("#confirmShippingDiscount");
        if (valEl) valEl.textContent = "−" + peso(order.totals.shippingDiscount);
      }
    }
    $("#confirmTotal").textContent = peso(order.totals.total);

    if (el.receiptStatusNote) {
      if (order.emailSent && order.email) {
        el.receiptStatusNote.textContent =
          "Order confirmation email sent to " +
          order.email +
          " — please check your inbox (or spam folder).";
        el.receiptStatusNote.hidden = false;
      } else {
        el.receiptStatusNote.hidden = true;
        el.receiptStatusNote.textContent = "";
      }
    }

    handleEmailReceipt();
    el.checkoutView.hidden = true;
    el.confirmationView.hidden = false;
    $(".modal-dialog", el.modal).scrollTop = 0;
    if (el.downloadReceiptBtn) el.downloadReceiptBtn.focus();
    else el.continueShopping.focus();
  }

  /* ---------- Official Downloadable / Printable Receipt ---------- */
  function buildReceiptHTML(order) {
    const rows = order.items
      .map(
        (it) =>
          "<tr>" +
          "<td><strong>" + escapeHTML(it.name) + "</strong><br><span class='muted'>Size: " + escapeHTML(it.size) + "</span></td>" +
          "<td class='num'>" + escapeHTML(it.qty) + "</td>" +
          "<td class='num'>" + escapeHTML(peso(it.unitPrice)) + "</td>" +
          "<td class='num'><strong>" + escapeHTML(peso(it.lineTotal)) + "</strong></td>" +
          "</tr>"
      )
      .join("");

    const shippingText = order.totals.shipping === 0 ? "FREE" : peso(order.totals.shipping);

    return (
      "<!DOCTYPE html><html lang='en'><head><meta charset='UTF-8'>" +
      "<title>Official Receipt " + escapeHTML(order.id) + " — Leafs &amp; Thread</title>" +
      "<link rel='preconnect' href='https://fonts.googleapis.com'>" +
      "<link rel='preconnect' href='https://fonts.gstatic.com' crossorigin>" +
      "<link href='https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@1,600;1,700&family=DM+Sans:wght@400;500;600;700&family=Roboto:wght@400;500;600;700&display=swap' rel='stylesheet'>" +
      "<style>" +
      "*{box-sizing:border-box;margin:0;padding:0}" +
      "body{font-family:'DM Sans','Segoe UI',Arial,sans-serif;background:#F4F1EA;color:#1E1E1E;padding:32px 16px;line-height:1.5}" +
      ".sheet{max-width:700px;margin:0 auto;background:#FFFFFF;border:1px solid #DFD7C8;border-radius:14px;overflow:hidden;box-shadow:0 12px 30px rgba(30,30,30,.08)}" +
      ".top{background:#4B5320;color:#F4F1EA;padding:28px 32px;display:flex;justify-content:space-between;align-items:flex-start;gap:16px}" +
      ".brand h1{font-family:'Cormorant Garamond',Georgia,serif;font-style:italic;font-size:30px;font-weight:600;letter-spacing:-.005em}" +
      ".brand p{font-size:12px;opacity:.85;margin-top:4px}" +
      ".badge{background:rgba(244,241,234,.15);border:1px solid rgba(244,241,234,.35);padding:8px 14px;border-radius:8px;text-align:right}" +
      ".badge small{display:block;font-size:10px;text-transform:uppercase;letter-spacing:.1em;opacity:.85}" +
      ".badge strong{font-size:18px;letter-spacing:.04em}" +
      ".body{padding:28px 32px}" +
      ".grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:24px;padding-bottom:20px;border-bottom:1px solid #EAE3D5}" +
      ".label{font-size:11px;text-transform:uppercase;letter-spacing:.08em;color:#6E6B61;margin-bottom:4px;font-weight:600}" +
      ".val{font-size:14px;margin-bottom:10px}" +
      "table{width:100%;border-collapse:collapse;margin-bottom:20px}" +
      "th{text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.07em;color:#6E6B61;padding:10px 8px;border-bottom:2px solid #4B5320}" +
      "td{padding:12px 8px;border-bottom:1px solid #EFEAE0;font-size:14px;vertical-align:top}" +
      "th.num,td.num{text-align:right;white-space:nowrap}" +
      ".muted{color:#6E6B61;font-size:12px}" +
      ".totals{margin-left:auto;width:280px}" +
      ".trow{display:flex;justify-content:space-between;padding:6px 0;font-size:14px}" +
      ".trow.grand{border-top:2px solid #4B5320;margin-top:8px;padding-top:10px;font-size:18px;font-weight:700;color:#4B5320}" +
      ".foot{background:#FAF7F0;padding:18px 32px;border-top:1px solid #EAE3D5;display:flex;justify-content:space-between;align-items:center;font-size:12px;color:#6E6B61}" +
      ".actions{text-align:center;margin:20px auto 0;max-width:700px}" +
      ".btn{font-family:'Roboto',sans-serif;background:#4B5320;color:#fff;border:none;padding:10px 20px;border-radius:999px;font-size:13px;font-weight:600;cursor:pointer}" +
      "@media print{body{background:#fff;padding:0}.sheet{box-shadow:none;border:none;border-radius:0}.actions{display:none}}" +
      "</style></head><body>" +
      "<div class='sheet'>" +
      "<div class='top'>" +
      "<div class='brand'><h1>Leafs &amp; Thread</h1><p>Woven by Nature, Made with Purpose · Official Order Receipt</p></div>" +
      "<div class='badge'><small>Tracking ID</small><strong>" + escapeHTML(order.id) + "</strong></div>" +
      "</div>" +
      "<div class='body'>" +
      "<div class='grid'>" +
      "<div>" +
      "<div class='label'>Billed &amp; Shipped To</div>" +
      "<div class='val'><strong>" + escapeHTML(order.name) + "</strong><br>" +
      escapeHTML(order.email) + "<br>" +
      escapeHTML(order.mobile) + "<br>" +
      escapeHTML(order.address) + "</div>" +
      "</div>" +
      "<div>" +
      "<div class='label'>Order Date</div><div class='val'>" + escapeHTML(order.date) + "</div>" +
      "<div class='label'>Payment Method</div><div class='val'>" + escapeHTML(order.payment) + "</div>" +
      (order.notes ? "<div class='label'>Order Notes</div><div class='val'>" + escapeHTML(order.notes) + "</div>" : "") +
      "</div>" +
      "</div>" +
      "<table><thead><tr><th>Item</th><th class='num'>Qty</th><th class='num'>Unit Price</th><th class='num'>Amount</th></tr></thead><tbody>" +
      rows +
      "</tbody></table>" +
      "<div class='totals'>" +
      "<div class='trow'><span>Subtotal</span><span>" + escapeHTML(peso(order.totals.subtotal)) + "</span></div>" +
      "<div class='trow'><span>Shipping</span><span>" + escapeHTML(shippingText) + "</span></div>" +
      (Number(order.totals.discount) > 0
        ? "<div class='trow' style='color:#2E6A3E'><span>Item Discount" +
          (order.voucherCode ? " (" + escapeHTML(order.voucherCode) + ")" : "") +
          "</span><span>−" + escapeHTML(peso(order.totals.discount)) + "</span></div>"
        : "") +
      (Number(order.totals.shippingDiscount) > 0
        ? "<div class='trow' style='color:#2E6A3E'><span>Shipping Discount" +
          (order.shippingVoucherCode ? " (" + escapeHTML(order.shippingVoucherCode) + ")" : "") +
          "</span><span>−" + escapeHTML(peso(order.totals.shippingDiscount)) + "</span></div>"
        : "") +
      "<div class='trow grand'><span>Total Paid / Due</span><span>" + escapeHTML(peso(order.totals.total)) + "</span></div>" +
      "</div>" +
      "</div>" +
      "<div class='foot'><span>Thank you for supporting sustainable Philippine apparel.</span><span>Leafs &amp; Thread Apparel</span></div>" +
      "</div>" +
      "<div class='actions'><button class='btn' onclick='window.print()'>Print / Save as PDF</button></div>" +
      "</body></html>"
    );
  }

  function downloadReceipt() {
    if (!lastConfirmedOrder) return;
    const html = buildReceiptHTML(lastConfirmedOrder);
    const win = window.open("", "_blank", "width=820,height=920");
    if (win) {
      win.document.open();
      win.document.write(html);
      win.document.close();
      win.focus();
      setTimeout(() => {
        try {
          win.print();
        } catch (e) {
          /* user can click the Print / Save as PDF button manually */
        }
      }, 250);
      return;
    }

    // Fallback if popup is blocked: download standalone HTML receipt file
    const blob = new Blob([html], { type: "text/html;charset=utf-8" });
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    a.href = url;
    a.download = "Leafs-and-Thread-Receipt-" + (lastConfirmedOrder.trackingCode || "order") + ".html";
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    showToast("Receipt downloaded.");
  }

  function handleEmailReceipt() {
    if (!lastConfirmedOrder || !el.receiptStatusNote) return;
    if (lastConfirmedOrder.emailSent) {
      el.receiptStatusNote.textContent =
        "Order confirmation email was already sent to " +
        lastConfirmedOrder.email +
        ". Please check your inbox (or spam folder).";
    } else {
      el.receiptStatusNote.textContent =
        "We couldn't send the email receipt to " +
        lastConfirmedOrder.email +
        " right now — you can still download or print your receipt above.";
    }
    el.receiptStatusNote.hidden = false;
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
    const links = $$('a.nav-link[href^="#"]');
    const sections = links
      .map((l) => document.querySelector(l.getAttribute("href")))
      .filter(Boolean);
    const homeEl = document.querySelector("#home");
    if (homeEl && !sections.includes(homeEl)) {
      sections.unshift(homeEl);
    }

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
    if (el.useSavedDetailsBtn) el.useSavedDetailsBtn.addEventListener("click", applySavedCheckoutDetails);
    if (el.toggleSavedDetailsBtn) {
      el.toggleSavedDetailsBtn.addEventListener("click", () => {
        const isCurrentlyOpen = el.savedDetailsPreview && !el.savedDetailsPreview.hidden;
        setSavedDetailsPreviewOpen(!isCurrentlyOpen);
      });
    }
    if (el.forgetSavedDetailsBtn) el.forgetSavedDetailsBtn.addEventListener("click", clearSavedCheckoutDetails);
    renderSavedCheckoutCard();
    el.modal.addEventListener("click", (e) => {
      if (e.target === el.modal) closeCheckout();
    });
    el.continueShopping.addEventListener("click", () => {
      closeCheckout();
      document.getElementById("shop").scrollIntoView({ behavior: "smooth" });
    });
    if (el.downloadReceiptBtn) el.downloadReceiptBtn.addEventListener("click", downloadReceipt);
    if (el.emailReceiptBtn) el.emailReceiptBtn.addEventListener("click", handleEmailReceipt);

    // Dual vouchers (Item + Shipping) dropdown & code inputs
    ["item", "shipping"].forEach((scope) => {
      const refs = getVoucherRefs(scope);
      const removeBtn = scope === "shipping" ? el.removeShippingVoucherBtn : el.removeVoucherBtn;
      if (refs.select) {
        refs.select.addEventListener("change", () => {
          const code = refs.select.value;
          if (!code) {
            if (refs.getApplied()) removeVoucher(scope, false);
          } else {
            applyVoucher(scope, code);
          }
        });
      }
      if (refs.applyBtn) refs.applyBtn.addEventListener("click", () => applyVoucher(scope));
      if (removeBtn) removeBtn.addEventListener("click", () => removeVoucher(scope, false));
      if (refs.input) {
        refs.input.addEventListener("input", () => {
          refs.input.value = refs.input.value.toUpperCase().replace(/[^A-Z0-9_-]/g, "").slice(0, 40);
          if (refs.feedback && refs.feedback.textContent) setVoucherFeedback(scope, "", "");
        });
        refs.input.addEventListener("keydown", (e) => {
          if (e.key === "Enter") {
            e.preventDefault();
            applyVoucher(scope);
          }
        });
      }
    });

    $$('input[name="payment"]', el.form).forEach((r) => r.addEventListener("change", updatePaymentUI));

    ["fullName", "email", "mobile", "gcashRef"].forEach((f) => {
      const input = $("#" + f);
      if (!input) return;
      input.addEventListener("blur", () => {
        if (input.value.trim() !== "") validateField(f);
      });
      input.addEventListener("input", () => {
        if (input.closest(".form-group").classList.contains("invalid")) validateField(f);
      });
    });

    el.gcashRef.addEventListener("input", () => {
      el.gcashRef.value = el.gcashRef.value.replace(/[^A-Za-z0-9-]/g, "").slice(0, 30);
    });

    if (el.paymentReceipt) {
      el.paymentReceipt.addEventListener("change", handleReceiptFileChange);
    }
    if (el.removeReceiptBtn) {
      el.removeReceiptBtn.addEventListener("click", clearReceiptUpload);
    }

    const copyBtn = $("#copyGcashNumber");
    if (copyBtn) {
      copyBtn.addEventListener("click", async () => {
        const numEl = $("#gcashAccountNumber");
        const num = numEl ? numEl.textContent.trim() : "";
        if (!num) return;
        try {
          await navigator.clipboard.writeText(num.replace(/[\s-]/g, ""));
          showToast("GCash number copied: " + num);
        } catch (err) {
          showToast("GCash number: " + num);
        }
      });
    }

    // GCash QR popup lightbox
    const qrLightbox = $("#qrLightbox");
    const closeQrLightbox = $("#closeQrLightbox");
    const openQrPopup = () => {
      if (!qrLightbox) return;
      qrLightbox.hidden = false;
      if (closeQrLightbox) closeQrLightbox.focus();
    };
    const closeQrPopup = () => {
      if (!qrLightbox || qrLightbox.hidden) return;
      qrLightbox.hidden = true;
      if (el.qrCode) el.qrCode.focus();
    };
    if (el.qrCode && qrLightbox) {
      el.qrCode.addEventListener("click", openQrPopup);
      if (closeQrLightbox) closeQrLightbox.addEventListener("click", closeQrPopup);
      qrLightbox.addEventListener("click", (e) => {
        if (e.target === qrLightbox) closeQrPopup();
      });
    }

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
      const qrLightbox = $("#qrLightbox");
      const trackModal = $("#trackModal");
      const sizeGuideModal = $("#sizeGuideModal");
      const reviewsModal = $("#reviewsModal");
      if (qrLightbox && !qrLightbox.hidden) {
        qrLightbox.hidden = true;
        if (el.qrCode) el.qrCode.focus();
      } else if (reviewsModal && !reviewsModal.hidden) {
        closeReviewsModal();
      } else if (sizeGuideModal && !sizeGuideModal.hidden) {
        closeSizeGuide();
      } else if (trackModal && !trackModal.hidden) {
        closeTrackOrder();
      } else if (!el.modal.hidden) closeCheckout();
      else if (el.cartDrawer.classList.contains("open")) closeDrawer();
      else closeMobileNav();
    });

    // Sizing & Fit Guide triggers (delegated so dynamically rendered product cards also work)
    document.addEventListener("click", (e) => {
      const trigger = e.target.closest("[data-open-size-guide]");
      if (trigger) {
        e.preventDefault();
        openSizeGuide(trigger.getAttribute("data-open-size-guide") || "top");
        return;
      }
      const revTrigger = e.target.closest("[data-open-reviews]");
      if (revTrigger) {
        e.preventDefault();
        openReviewsModal(revTrigger.getAttribute("data-open-reviews") || "");
      }
    });

    setupSizeGuide();

    // Product Reviews modal
    const closeReviewsBtn = $("#closeReviewsModal");
    const reviewsModal = $("#reviewsModal");
    const reviewsOpenTrackBtn = $("#reviewsOpenTrackBtn");
    if (closeReviewsBtn) closeReviewsBtn.addEventListener("click", closeReviewsModal);
    if (reviewsModal) {
      reviewsModal.addEventListener("click", (e) => {
        if (e.target === reviewsModal) closeReviewsModal();
      });
    }
    if (reviewsOpenTrackBtn) {
      reviewsOpenTrackBtn.addEventListener("click", () => {
        closeReviewsModal();
        openTrackOrder();
      });
    }

    // Guest Order Tracker
    const openTrackBtn = $("#openTrackOrder");
    const footerTrackBtn = $("#footerTrackOrder");
    const closeTrackBtn = $("#closeTrackModal");
    const trackModal = $("#trackModal");
    const trackForm = $("#trackForm");

    if (openTrackBtn) {
      openTrackBtn.addEventListener("click", (e) => {
        e.preventDefault();
        closeMobileNav();
        openTrackOrder();
      });
    }
    if (footerTrackBtn) {
      footerTrackBtn.addEventListener("click", (e) => {
        e.preventDefault();
        openTrackOrder();
      });
    }
    if (closeTrackBtn) closeTrackBtn.addEventListener("click", closeTrackOrder);
    if (trackModal) {
      trackModal.addEventListener("click", (e) => {
        if (e.target === trackModal) closeTrackOrder();
      });
    }
    if (trackForm) trackForm.addEventListener("submit", handleTrackSubmit);
  }

  /* ---------- Sizing & Fit Guide Modal ---------- */
  let sgCurrentGarment = "top";
  let sgCurrentUnit = "in";
  let sgLastFocused = null;

  function setSizeGuideGarment(garment) {
    sgCurrentGarment = garment === "bottom" ? "bottom" : "top";
    const modal = $("#sizeGuideModal");
    if (!modal) return;

    $$("[data-sg-garment]", modal).forEach((btn) => {
      const active = btn.dataset.sgGarment === sgCurrentGarment;
      btn.classList.toggle("active", active);
      btn.setAttribute("aria-selected", String(active));
    });

    const tableTop = $("#sgTableTop");
    const tableBottom = $("#sgTableBottom");
    const diagTop = $("#sgDiagramTop");
    const diagBottom = $("#sgDiagramBottom");
    const label = $("#sgMeasureLabel");
    const input = $("#sgMeasureInput");
    const result = $("#sgFinderResult");

    if (tableTop) tableTop.toggleAttribute("hidden", sgCurrentGarment !== "top");
    if (tableBottom) tableBottom.toggleAttribute("hidden", sgCurrentGarment !== "bottom");
    if (diagTop) diagTop.toggleAttribute("hidden", sgCurrentGarment !== "top");
    if (diagBottom) diagBottom.toggleAttribute("hidden", sgCurrentGarment !== "bottom");
    if (label) label.textContent = sgCurrentGarment === "top" ? "Your Chest" : "Your Waist";

    $$(".sg-table tbody tr", modal).forEach((r) => r.classList.remove("is-highlighted"));
    if (result) {
      result.textContent = "";
      result.classList.remove("is-error");
    }
    if (input) {
      input.value = "";
      input.placeholder =
        sgCurrentGarment === "top"
          ? sgCurrentUnit === "in" ? "e.g. 37" : "e.g. 94"
          : sgCurrentUnit === "in" ? "e.g. 30" : "e.g. 76";
    }
  }

  function setSizeGuideUnit(unit) {
    const nextUnit = unit === "cm" ? "cm" : "in";
    const prevUnit = sgCurrentUnit;
    sgCurrentUnit = nextUnit;
    const modal = $("#sizeGuideModal");
    if (!modal) return;

    $$("[data-sg-unit]", modal).forEach((btn) => {
      btn.classList.toggle("active", btn.dataset.sgUnit === nextUnit);
    });
    $$(".sg-unit-label", modal).forEach((lbl) => {
      lbl.textContent = nextUnit;
    });
    $$(".sg-table td[data-in]", modal).forEach((cell) => {
      cell.textContent = cell.dataset[nextUnit];
    });

    const input = $("#sgMeasureInput");
    if (input) {
      input.placeholder =
        sgCurrentGarment === "top"
          ? nextUnit === "in" ? "e.g. 37" : "e.g. 94"
          : nextUnit === "in" ? "e.g. 30" : "e.g. 76";

      // Convert any existing typed measurement smoothly instead of discarding it
      const existing = parseFloat(input.value);
      if (!Number.isNaN(existing) && existing > 0 && prevUnit !== nextUnit) {
        const converted = nextUnit === "cm" ? existing * 2.54 : existing / 2.54;
        input.value = String(Math.round(converted * 2) / 2);
        recommendSizeGuide();
      }
    }
  }

  function recommendSizeGuide() {
    const modal = $("#sizeGuideModal");
    const input = $("#sgMeasureInput");
    const result = $("#sgFinderResult");
    if (!modal || !input || !result) return;

    const table = sgCurrentGarment === "top" ? $("#sgTableTop") : $("#sgTableBottom");
    const rows = table ? $$("tbody tr", table) : [];
    rows.forEach((r) => r.classList.remove("is-highlighted"));
    result.classList.remove("is-error");

    const val = parseFloat(input.value);
    const isIn = sgCurrentUnit === "in";
    const unit = sgCurrentUnit;
    const ranges =
      sgCurrentGarment === "top"
        ? isIn ? [26, 56] : [66, 142]
        : isIn ? [22, 48] : [56, 122];

    if (Number.isNaN(val) || val < ranges[0] || val > ranges[1]) {
      result.classList.add("is-error");
      result.textContent =
        "Enter a valid " +
        (sgCurrentGarment === "top" ? "chest" : "waist") +
        " measurement (" +
        ranges[0] +
        "–" +
        ranges[1] +
        " " +
        unit +
        ").";
      return;
    }

    const minKey = isIn ? "minIn" : "minCm";
    const maxKey = isIn ? "maxIn" : "maxCm";
    const firstMin = parseFloat(rows[0].dataset[minKey]);
    const lastMax = parseFloat(rows[rows.length - 1].dataset[maxKey]);

    if (val < firstMin) {
      rows[0].classList.add("is-highlighted");
      result.textContent =
        sgCurrentGarment === "top"
          ? "Recommended: Size S (relaxed fit) — below our S range; contact us for custom tailoring."
          : "Recommended: Size S (26–29 in / 66–73.5 cm elastic waist) — contact us for custom tailoring.";
      return;
    }

    if (val > lastMax) {
      const lastRow = rows[rows.length - 1];
      lastRow.classList.add("is-highlighted");
      result.textContent =
        "Recommended: Size XL is our largest ready-to-wear size — contact us for custom tailoring.";
      return;
    }

    let matchedRow = rows[rows.length - 1];
    for (const row of rows) {
      const rowMax = parseFloat(row.dataset[maxKey]);
      if (val <= rowMax) {
        matchedRow = row;
        break;
      }
    }

    matchedRow.classList.add("is-highlighted");
    const size = matchedRow.dataset.size;

    if (sgCurrentGarment === "top") {
      const garmentChest = parseFloat(matchedRow.dataset[isIn ? "garmentIn" : "garmentCm"]);
      const ease = Math.round((garmentChest - val) * 10) / 10;
      result.textContent =
        "Recommended Fit: Size " +
        size +
        " (" +
        garmentChest.toFixed(1) +
        " " +
        unit +
        " garment chest · +" +
        ease.toFixed(1) +
        " " +
        unit +
        " extra room)";
    } else {
      const waistRange = matchedRow.querySelector("td[data-in]").dataset[unit];
      result.textContent =
        "Recommended Fit: Size " +
        size +
        " (fits " +
        waistRange +
        " " +
        unit +
        " waist)";
    }
  }

  function openSizeGuide(garment) {
    const modal = $("#sizeGuideModal");
    if (!modal) return;
    sgLastFocused = document.activeElement;
    setSizeGuideGarment(garment || "top");
    modal.hidden = false;
    setPageScrollLock(true);
    const closeBtn = $("#closeSizeGuide");
    if (closeBtn) setTimeout(() => closeBtn.focus(), 40);
  }

  function closeSizeGuide() {
    const modal = $("#sizeGuideModal");
    if (!modal || modal.hidden) return;
    modal.hidden = true;
    setPageScrollLock(false);
    if (sgLastFocused && typeof sgLastFocused.focus === "function") {
      sgLastFocused.focus();
    }
  }

  function setupSizeGuide() {
    const modal = $("#sizeGuideModal");
    if (!modal) return;

    const closeBtn = $("#closeSizeGuide");
    const findBtn = $("#sgFindBtn");
    const input = $("#sgMeasureInput");

    if (closeBtn) closeBtn.addEventListener("click", closeSizeGuide);
    modal.addEventListener("click", (e) => {
      if (e.target === modal) closeSizeGuide();
    });

    $$("[data-sg-garment]", modal).forEach((btn) => {
      btn.addEventListener("click", () => setSizeGuideGarment(btn.dataset.sgGarment));
    });
    $$("[data-sg-unit]", modal).forEach((btn) => {
      btn.addEventListener("click", () => setSizeGuideUnit(btn.dataset.sgUnit));
    });

    if (findBtn) findBtn.addEventListener("click", recommendSizeGuide);
    if (input) {
      input.addEventListener("keydown", (e) => {
        if (e.key === "Enter") {
          e.preventDefault();
          recommendSizeGuide();
        }
      });
    }
  }

  /* ---------- Guest Order Tracker (No Sign-in Required) ---------- */
  function openTrackOrder(prefillId, focusReviews) {
    const trackModal = $("#trackModal");
    const trackInput = $("#trackInput");
    if (!trackModal) return;
    trackModal.hidden = false;
    setPageScrollLock(true);
    if (prefillId && trackInput) {
      trackInput.value = prefillId;
      lookupTrackedOrder(prefillId, Boolean(focusReviews));
    } else if (trackInput) {
      setTimeout(() => trackInput.focus(), 50);
    }
  }

  function closeTrackOrder() {
    const trackModal = $("#trackModal");
    if (!trackModal) return;
    trackModal.hidden = true;
    setPageScrollLock(false);
  }

  async function handleTrackSubmit(e) {
    e.preventDefault();
    const input = $("#trackInput");
    const val = input ? input.value.trim() : "";
    await lookupTrackedOrder(val, false);
  }

  async function lookupTrackedOrder(rawId, focusReviews) {
    const errEl = $("#trackError");
    const resultEl = $("#trackResult");
    const btn = $("#trackSubmitBtn");
    const cleaned = String(rawId || "").trim().replace(/^#/, "").toUpperCase();

    if (errEl) errEl.textContent = "";
    if (!/^LT-[A-Z0-9]{4,12}$/.test(cleaned)) {
      if (errEl) errEl.textContent = "Please enter a valid Tracking ID (e.g. LT-8K4P9M2Q).";
      if (resultEl) resultEl.hidden = true;
      return;
    }

    if (window.location.protocol === "file:") {
      if (errEl) errEl.textContent = "Order tracking is only available when hosted on a web server.";
      return;
    }

    if (btn) {
      btn.disabled = true;
      btn.textContent = "Checking…";
    }

    try {
      const res = await fetch("../api/track_order.php?tracking_id=" + encodeURIComponent(cleaned), {
        headers: { Accept: "application/json" },
      });
      const data = await res.json();
      if (!res.ok || !data || data.success !== true || !data.order) {
        if (errEl) errEl.textContent = (data && data.message) || "Order not found.";
        if (resultEl) resultEl.hidden = true;
        return;
      }
      renderTrackedOrder(data.order, Boolean(focusReviews));
    } catch (err) {
      if (errEl) errEl.textContent = "Cannot reach the server right now. Please try again in a moment.";
      if (resultEl) resultEl.hidden = true;
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.textContent = "Track Order";
      }
    }
  }

  function renderTrackedOrder(order, focusReviews) {
    const resultEl = $("#trackResult");
    const banner = $("#trackStatusBanner");
    const stepper = $("#trackStepper");
    const status = order.order_status || "pending_verification";

    const statusInfo = {
      pending_payment: {
        cls: "is-pending",
        step: 1,
        title: "Awaiting PayMongo Payment",
        desc: "This order is awaiting instant online payment via PayMongo. Unpaid sessions automatically expire and release reserved stock.",
      },
      pending_verification: {
        cls: "is-pending",
        step: 1,
        title: "Pending Payment Verification",
        desc: "We received your order and reference number. Our manager is verifying your payment before preparing it for shipping.",
      },
      confirmed: {
        cls: "is-verified",
        step: 2,
        title: "Payment Verified · Preparing for Shipment",
        desc: "Your order has been accepted and is now being packed for dispatch.",
      },
      shipped: {
        cls: "is-shipped",
        step: 3,
        title: "Shipped · On the Way",
        desc: "Your package has been handed over to our courier and is on its way to your address.",
      },
      delivered: {
        cls: "is-delivered",
        step: 4,
        title: "Delivered",
        desc: "Your order has been delivered. Thank you for supporting sustainable fashion!",
      },
      rejected: {
        cls: "is-rejected",
        step: 0,
        title: "Payment / Order Rejected",
        desc: order.status_note || "Your payment reference number could not be verified. Please contact the store or place a new order.",
      },
    };

    const meta = statusInfo[status] || statusInfo.pending_verification;
    if (banner) {
      banner.className = "track-status-banner " + meta.cls;
      banner.innerHTML = "<strong>" + escapeHTML(meta.title) + "</strong>" + escapeHTML(meta.desc);
    }

    if (stepper) {
      stepper.hidden = status === "rejected";
      $$("li", stepper).forEach((li) => {
        const s = Number(li.dataset.step);
        li.classList.toggle("is-done", s < meta.step);
        li.classList.toggle("is-active", s === meta.step);
      });
    }

    $("#trackIdOut").textContent = "#" + order.tracking_id;
    $("#trackNameOut").textContent = order.customer_name || "—";
    const contactParts = [order.mobile_number, order.customer_email].filter(Boolean);
    $("#trackContactOut").textContent = contactParts.join(" · ") || "—";
    $("#trackAddressOut").textContent = order.delivery_address || "—";
    $("#trackPaymentOut").textContent = order.payment_ref
      ? order.payment_method + " (Ref. " + order.payment_ref + ")"
      : order.payment_method || "—";
    $("#trackDateOut").textContent = order.created_at
      ? new Date(order.created_at.replace(" ", "T")).toLocaleString("en-PH", {
          dateStyle: "medium",
          timeStyle: "short",
        })
      : "—";

    const items = Array.isArray(order.items) ? order.items : [];
    $("#trackItemsOut").innerHTML = items
      .map(
        (it) =>
          '<li class="summary-item"><span>' + escapeHTML(it.name || "Item") +
          "<small>Size " + escapeHTML(it.size || "-") + " × " + escapeHTML(it.qty || 1) + "</small></span>" +
          '<span class="summary-item-price">' + peso(it.line_total || 0) + "</span></li>"
      )
      .join("");
    $("#trackSubtotalOut").textContent = peso(order.subtotal || 0);
    $("#trackShippingOut").textContent = Number(order.shipping) === 0 ? "FREE" : peso(order.shipping);
    const trackDiscRow = $("#trackDiscountRow");
    if (trackDiscRow) {
      const hasDisc = Number(order.discount_amount) > 0;
      trackDiscRow.hidden = !hasDisc;
      if (hasDisc) {
        const codeEl = $("#trackDiscountCode");
        if (codeEl) codeEl.textContent = order.voucher_code ? "(" + order.voucher_code + ")" : "";
        const valEl = $("#trackDiscount");
        if (valEl) valEl.textContent = "−" + peso(order.discount_amount);
      }
    }
    const trackShipDiscRow = $("#trackShippingDiscountRow");
    if (trackShipDiscRow) {
      const hasShipDisc = Number(order.shipping_discount_amount) > 0;
      trackShipDiscRow.hidden = !hasShipDisc;
      if (hasShipDisc) {
        const codeEl = $("#trackShippingDiscountCode");
        if (codeEl) codeEl.textContent = order.shipping_voucher_code ? "(" + order.shipping_voucher_code + ")" : "";
        const valEl = $("#trackShippingDiscount");
        if (valEl) valEl.textContent = "−" + peso(order.shipping_discount_amount);
      }
    }
    $("#trackTotalOut").textContent = peso(order.total_amount || 0);

    const trackRevSection = $("#trackReviewSection");
    const trackRevList = $("#trackReviewList");
    if (status === "delivered") {
      renderOrderReviewCards(
        trackRevSection,
        trackRevList,
        order.tracking_id,
        items,
        order.reviews || {}
      );
    } else {
      if (trackRevSection) trackRevSection.hidden = true;
      if (trackRevList) trackRevList.innerHTML = "";
    }

    if (resultEl) resultEl.hidden = false;

    if (focusReviews && status === "delivered" && trackRevSection && !trackRevSection.hidden) {
      setTimeout(() => {
        trackRevSection.scrollIntoView({ behavior: "smooth", block: "start" });
      }, 80);
    }
  }

  /* ---------- Customer Ratings & Reviews ---------- */
  let reviewsLastFocused = null;

  function renderStaticStars(avg) {
    const rounded = Math.round(Number(avg) || 0);
    let out = '<span class="rating-stars" aria-hidden="true">';
    for (let i = 1; i <= 5; i++) {
      out += '<span class="rating-star' + (i <= rounded ? " is-filled" : "") + '">★</span>';
    }
    out += "</span>";
    return out;
  }

  function buildProductRatingHTML(sku) {
    const s = reviewSummaries[sku] || { avg_rating: 0, review_count: 0 };
    const count = Number(s.review_count) || 0;
    const avg = Number(s.avg_rating) || 0;
    const label =
      count > 0
        ? avg.toFixed(1) + " out of 5 from " + count + (count === 1 ? " review" : " reviews")
        : "No reviews yet — click to view";

    return (
      '<button type="button" class="product-rating-btn" data-open-reviews="' + escapeHTML(sku) + '" aria-label="' + escapeHTML(label) + '">' +
      renderStaticStars(count > 0 ? avg : 0) +
      (count > 0
        ? '<span class="product-rating-score">' + avg.toFixed(1) + '</span>' +
          '<span class="product-rating-count">(' + count + " " + (count === 1 ? "review" : "reviews") + ")</span>"
        : '<span class="product-rating-empty">No reviews yet</span>') +
      "</button>"
    );
  }

  function updateProductCardRating(sku) {
    const card = el.productGrid && el.productGrid.querySelector('.product-card[data-id="' + CSS.escape(sku) + '"]');
    if (!card) return;
    const oldBtn = card.querySelector(".product-rating-btn");
    if (!oldBtn) return;
    const wrap = document.createElement("div");
    wrap.innerHTML = buildProductRatingHTML(sku);
    const nextBtn = wrap.firstElementChild;
    if (nextBtn) oldBtn.replaceWith(nextBtn);
  }

  async function loadReviewSummaries() {
    if (window.location.protocol === "file:") return;
    try {
      const res = await fetch(REVIEWS_ENDPOINT, { headers: { Accept: "application/json" } });
      if (!res.ok) return;
      const data = await res.json();
      if (data && data.success === true && data.summaries && typeof data.summaries === "object") {
        reviewSummaries = data.summaries;
      }
    } catch (e) {
      /* keep empty summaries if offline */
    }
  }

  function renderOrderReviewCards(sectionEl, listEl, trackingId, items, existingReviews) {
    if (!sectionEl || !listEl) return;
    const cleanTid = String(trackingId || "").replace(/^#/, "").trim().toUpperCase();
    const list = Array.isArray(items) ? items : [];
    // Deduplicate by product SKU so each ordered product has one review card
    const seen = new Set();
    const uniqueItems = [];
    for (const it of list) {
      const sku = String((it && it.id) || "").trim();
      if (!sku || seen.has(sku)) continue;
      seen.add(sku);
      const prod = findProduct(sku);
      uniqueItems.push({
        sku: sku,
        name: (it && it.name) || (prod && prod.name) || sku,
      });
    }

    if (!cleanTid || uniqueItems.length === 0 || window.location.protocol === "file:") {
      sectionEl.hidden = true;
      listEl.innerHTML = "";
      return;
    }

    sectionEl.hidden = false;
    listEl.innerHTML = "";

    uniqueItems.forEach((item) => {
      const existing = existingReviews && existingReviews[item.sku];
      const card = document.createElement("div");
      card.className = "order-review-card" + (existing ? " is-submitted" : "");

      if (existing) {
        card.innerHTML = buildSubmittedReviewCardHTML(item.name, existing.rating, existing.comment);
        listEl.appendChild(card);
        return;
      }

      let selectedRating = 0;

      const prefillVerify =
        lastConfirmedOrder && lastConfirmedOrder.trackingCode === cleanTid && lastConfirmedOrder.email
          ? lastConfirmedOrder.email
          : "";

      card.innerHTML =
        '<div class="order-review-top">' +
        '<strong class="order-review-product">' + escapeHTML(item.name) + "</strong>" +
        '<div class="star-picker" role="radiogroup" aria-label="Rating for ' + escapeHTML(item.name) + '">' +
        [1, 2, 3, 4, 5]
          .map(
            (n) =>
              '<button type="button" class="star-pick-btn" data-star="' + n + '" aria-label="' + n + " " + (n === 1 ? "star" : "stars") + '" aria-checked="false" role="radio">★</button>'
          )
          .join("") +
        '<span class="star-picker-hint" data-star-hint>Tap to rate</span>' +
        "</div>" +
        "</div>" +
        '<input type="text" class="order-review-verify" maxlength="190" value="' + escapeHTML(prefillVerify) + '" placeholder="Verify with your full order email or mobile number *" aria-label="Verify order ownership with your full email or mobile number" autocomplete="off">' +
        '<textarea class="order-review-comment" rows="2" maxlength="1000" placeholder="Share your thoughts on fit, fabric, or quality (optional)…"></textarea>' +
        '<div class="order-review-footer">' +
        '<small class="order-review-error" role="alert"></small>' +
        '<button type="button" class="btn btn-primary btn-sm order-review-submit">Submit Review</button>' +
        "</div>";

      const starBtns = $$(".star-pick-btn", card);
      const hintEl = $("[data-star-hint]", card);
      const verifyEl = $(".order-review-verify", card);
      const commentEl = $(".order-review-comment", card);
      const errorEl = $(".order-review-error", card);
      const submitBtn = $(".order-review-submit", card);
      const ratingLabels = ["", "Poor", "Fair", "Good", "Very Good", "Excellent"];

      const paintStars = (val) => {
        starBtns.forEach((b) => {
          const n = Number(b.dataset.star);
          b.classList.toggle("is-active", n <= val);
          b.setAttribute("aria-checked", String(n === selectedRating));
        });
        if (hintEl) {
          hintEl.textContent = val > 0 ? val + "/5 · " + ratingLabels[val] : "Tap to rate";
        }
      };

      starBtns.forEach((btn) => {
        const n = Number(btn.dataset.star);
        btn.addEventListener("mouseenter", () => paintStars(n));
        btn.addEventListener("mouseleave", () => paintStars(selectedRating));
        btn.addEventListener("click", () => {
          selectedRating = n;
          if (errorEl) errorEl.textContent = "";
          paintStars(selectedRating);
        });
      });

      submitBtn.addEventListener("click", async () => {
        if (errorEl) errorEl.textContent = "";
        if (selectedRating < 1 || selectedRating > 5) {
          if (errorEl) errorEl.textContent = "Please choose a star rating (1–5) first.";
          return;
        }
        const contactVerify = verifyEl ? verifyEl.value.trim() : "";
        if (!contactVerify) {
          if (errorEl) errorEl.textContent = "Please enter the full email address or mobile number used on your order.";
          if (verifyEl) verifyEl.focus();
          return;
        }
        submitBtn.disabled = true;
        submitBtn.textContent = "Submitting…";
        try {
          const res = await fetch(REVIEWS_ENDPOINT, {
            method: "POST",
            headers: { "Content-Type": "application/json", Accept: "application/json" },
            body: JSON.stringify({
              tracking_id: cleanTid,
              product_sku: item.sku,
              rating: selectedRating,
              comment: commentEl ? commentEl.value.trim() : "",
              contact_verify: contactVerify,
            }),
          });
          const data = await res.json().catch(() => ({}));
          if (!res.ok || !data.success) {
            if (errorEl) errorEl.textContent = (data && data.message) || "Could not submit review. Please try again.";
            submitBtn.disabled = false;
            submitBtn.textContent = "Submit Review";
            return;
          }
          if (data.summary) {
            reviewSummaries[item.sku] = data.summary;
            updateProductCardRating(item.sku);
          }
          card.classList.add("is-submitted");
          card.innerHTML = buildSubmittedReviewCardHTML(
            item.name,
            selectedRating,
            commentEl ? commentEl.value.trim() : ""
          );
          showToast("Thank you for rating " + item.name + "!");
        } catch (err) {
          if (errorEl) errorEl.textContent = "Network error. Please try again.";
          submitBtn.disabled = false;
          submitBtn.textContent = "Submit Review";
        }
      });

      listEl.appendChild(card);
    });
  }

  function buildSubmittedReviewCardHTML(productName, rating, comment) {
    return (
      '<div class="order-review-done">' +
      '<div class="order-review-top">' +
      '<strong class="order-review-product">' + escapeHTML(productName) + "</strong>" +
      '<span class="order-review-badge">Reviewed · ' + renderStaticStars(rating) + " <strong>" + Number(rating) + "/5</strong></span>" +
      "</div>" +
      (comment ? '<p class="order-review-saved-comment">“' + escapeHTML(comment) + '”</p>' : "") +
      '<p class="order-review-thanks">Thank you for your feedback!</p>' +
      "</div>"
    );
  }

  async function openReviewsModal(sku, page) {
    const reqPage = Math.max(1, Number(page) || 1);
    const modal = $("#reviewsModal");
    const titleEl = $("#reviewsModalTitle");
    const summaryBar = $("#reviewsSummaryBar");
    const bodyEl = $("#reviewsModalBody");
    if (!modal || !sku) return;

    const product = findProduct(sku);
    if (titleEl) {
      titleEl.innerHTML = escapeHTML(product ? product.name : "Product") + " <em>Reviews</em>";
    }
    if (summaryBar && modal.hidden) summaryBar.innerHTML = "";
    if (bodyEl) bodyEl.innerHTML = '<p class="reviews-loading">Loading customer reviews…</p>';

    if (modal.hidden) {
      reviewsLastFocused = document.activeElement;
      modal.hidden = false;
      setPageScrollLock(true);
      const closeBtn = $("#closeReviewsModal");
      if (closeBtn) closeBtn.focus();
    }

    if (window.location.protocol === "file:") {
      if (bodyEl) bodyEl.innerHTML = '<p class="reviews-empty">Customer reviews are available when the store is running on the web server.</p>';
      return;
    }

    try {
      const res = await fetch(
        REVIEWS_ENDPOINT + "?product_sku=" + encodeURIComponent(sku) + "&page=" + reqPage + "&per_page=10",
        { headers: { Accept: "application/json" } }
      );
      const data = await res.json();
      if (!res.ok || !data || data.success !== true) {
        if (bodyEl) bodyEl.innerHTML = '<p class="reviews-empty">Could not load reviews right now.</p>';
        return;
      }

      const summary = data.summary || { avg_rating: 0, review_count: 0 };
      reviewSummaries[sku] = summary;
      updateProductCardRating(sku);

      if (summaryBar) {
        if (summary.review_count > 0) {
          summaryBar.innerHTML =
            renderStaticStars(summary.avg_rating) +
            '<strong>' + Number(summary.avg_rating).toFixed(1) + ' / 5.0</strong>' +
            '<span>(' + summary.review_count + " verified " + (summary.review_count === 1 ? "review" : "reviews") + ")</span>";
        } else {
          summaryBar.innerHTML = "<span>No verified reviews yet</span>";
        }
      }

      const reviews = Array.isArray(data.reviews) ? data.reviews : [];
      if (reviews.length === 0) {
        if (bodyEl) {
          bodyEl.innerHTML =
            '<div class="reviews-empty">' +
            "<p>No customer reviews for this item yet.</p>" +
            "<small>Be the first to share your thoughts after placing an order!</small>" +
            "</div>";
        }
        return;
      }

      if (bodyEl) {
        const pg = data.pagination || {};
        const totalRevs = Number(pg.total != null ? pg.total : summary.review_count || reviews.length);
        const curPage = Math.max(1, Number(pg.page || reqPage));
        const totalPages = Math.max(1, Number(pg.total_pages || Math.ceil(totalRevs / 10)));
        const showPager = totalRevs > 10 && totalPages > 1;

        const pagerHtml = showPager
          ? '<nav class="audit-pagination" aria-label="Product reviews pagination">' +
            '<span class="audit-page-info">Page <strong>' + curPage + "</strong> of <strong>" + totalPages + "</strong></span>" +
            '<div class="audit-pagination-controls">' +
            (curPage > 1
              ? '<button type="button" class="audit-page-btn" data-reviews-page="' + (curPage - 1) + '">&larr; Prev</button>'
              : '<span class="audit-page-btn is-disabled" aria-disabled="true">&larr; Prev</span>') +
            (curPage < totalPages
              ? '<button type="button" class="audit-page-btn" data-reviews-page="' + (curPage + 1) + '">Next &rarr;</button>'
              : '<span class="audit-page-btn is-disabled" aria-disabled="true">Next &rarr;</span>') +
            "</div></nav>"
          : "";

        bodyEl.innerHTML =
          '<ul class="reviews-list">' +
          reviews
            .map((r) => {
              const dateStr = r.created_at
                ? new Date(r.created_at.replace(" ", "T")).toLocaleDateString("en-PH", {
                    year: "numeric",
                    month: "short",
                    day: "numeric",
                  })
                : "";
              return (
                '<li class="review-item">' +
                '<div class="review-item-head">' +
                '<div class="review-author-wrap">' +
                '<strong class="review-author">' + escapeHTML(r.customer_name || "Verified Customer") + "</strong>" +
                '<span class="review-verified-pill">Verified Order</span>' +
                "</div>" +
                '<span class="review-date">' + escapeHTML(dateStr) + "</span>" +
                "</div>" +
                '<div class="review-item-stars">' + renderStaticStars(r.rating) + " <span>" + Number(r.rating) + ".0</span></div>" +
                (r.comment ? '<p class="review-item-comment">' + escapeHTML(r.comment) + "</p>" : "") +
                "</li>"
              );
            })
            .join("") +
          "</ul>" +
          pagerHtml;

        if (showPager) {
          bodyEl.querySelectorAll("[data-reviews-page]").forEach((btn) => {
            btn.addEventListener("click", () => {
              const nextPg = Number(btn.getAttribute("data-reviews-page")) || 1;
              openReviewsModal(sku, nextPg);
            });
          });
        }
      }
    } catch (err) {
      if (bodyEl) bodyEl.innerHTML = '<p class="reviews-empty">Cannot reach the server right now. Please try again.</p>';
    }
  }

  function closeReviewsModal() {
    const modal = $("#reviewsModal");
    if (!modal || modal.hidden) return;
    modal.hidden = true;
    setPageScrollLock(false);
    if (reviewsLastFocused && typeof reviewsLastFocused.focus === "function") {
      reviewsLastFocused.focus();
    }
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

  /* ---------- Hero Product Trailer Autoplay ---------- */
  function setupHeroReel() {
    const video = $("#heroVideo");
    if (!video) return;
    const reducedMotion = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    const conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
    const saveData = !!(conn && (conn.saveData || conn.effectiveType === "slow-2g" || conn.effectiveType === "2g"));
    if (reducedMotion || saveData) {
      video.removeAttribute("autoplay");
      video.pause();
      return;
    }
    if ("IntersectionObserver" in window) {
      const observer = new IntersectionObserver(
        (entries) => {
          entries.forEach((entry) => {
            if (entry.isIntersecting) {
              video.play().catch(() => {});
            } else if (!video.paused) {
              video.pause();
            }
          });
        },
        { threshold: 0.25 }
      );
      observer.observe(video);
    } else {
      video.play().catch(() => {});
    }
  }

  /* ---------- Load public GCash payment config from .env ---------- */
  async function loadPaymentConfig() {
    if (window.location.protocol === "file:") return;
    try {
      const res = await fetch("../api/api_config.php", { headers: { Accept: "application/json" } });
      if (!res.ok) return;
      const data = await res.json();
      if (!data || data.success !== true) return;
      const nameEl = $("#gcashAccountName");
      const numEl = $("#gcashAccountNumber");
      if (nameEl && data.gcash_account_name) nameEl.textContent = data.gcash_account_name;
      if (numEl && data.gcash_number) numEl.textContent = data.gcash_number;
      if (data.gcash_qr_url) {
        const qrUrl = resolveAssetUrl(data.gcash_qr_url);
        const img = $("#gcashQrImg");
        const lbImg = $("#qrLightboxImg");
        const dlLink = $("#qrDownloadLink");
        if (img) img.src = qrUrl;
        if (lbImg) lbImg.src = qrUrl;
        if (dlLink) dlLink.href = qrUrl;
      }
      if (data.shipping_fee_ph != null && !Number.isNaN(Number(data.shipping_fee_ph))) {
        shippingConfig.ph = Math.max(0, Number(data.shipping_fee_ph));
      }
      if (data.shipping_fee_intl != null && !Number.isNaN(Number(data.shipping_fee_intl))) {
        shippingConfig.intl = Math.max(0, Number(data.shipping_fee_intl));
      }
      if (data.free_shipping_min != null && !Number.isNaN(Number(data.free_shipping_min))) {
        shippingConfig.freeMin = Math.max(0, Number(data.free_shipping_min));
      }
      if (el.paymongoOptionWrap) {
        el.paymongoOptionWrap.hidden = !Boolean(data.paymongo_enabled);
      }
    } catch (e) {
      /* keep fallback display if offline */
    } finally {
      const aboutVal = $("#aboutFreeShippingValue");
      const aboutLbl = $("#aboutFreeShippingLabel");
      if (aboutVal) {
        if (shippingConfig.freeMin > 0) {
          aboutVal.textContent = pesoShort(shippingConfig.freeMin);
          if (aboutLbl) aboutLbl.textContent = "Free shipping minimum";
        } else {
          aboutVal.textContent = pesoShort(shippingConfig.ph);
          if (aboutLbl) aboutLbl.textContent = "PH standard shipping";
        }
      }
      const drawerNote = $(".drawer-note");
      if (drawerNote) {
        drawerNote.textContent =
          shippingConfig.freeMin > 0
            ? "Shipping: " + pesoShort(shippingConfig.ph) + " (PH) · " + pesoShort(shippingConfig.intl) + " (Intl). Free delivery on orders " + pesoShort(shippingConfig.freeMin) + " and up."
            : "Shipping: " + pesoShort(shippingConfig.ph) + " (Philippines) · " + pesoShort(shippingConfig.intl) + " (International).";
      }
    }
  }

  async function handlePayMongoReturn(pmStatus, trackingId, sig, exp) {
    const clearReturnParams = () => {
      if (window.history && typeof window.history.replaceState === "function") {
        window.history.replaceState(null, "", window.location.pathname + window.location.hash);
      }
    };

    if (pmStatus === "cancelled") {
      try {
        await fetch("../api/paymongo_verify.php", {
          method: "POST",
          headers: { "Content-Type": "application/json", Accept: "application/json" },
          body: JSON.stringify({
            action: "cancel",
            tracking_id: trackingId,
            sig: sig || "",
            exp: Number(exp) || 0,
          }),
        });
      } catch (e) {
        /* ignore */
      }
      clearReturnParams();
      showToast("PayMongo payment was cancelled. Your cart is still saved if you'd like to try again.");
      return;
    }

    const endpoint =
      "../api/paymongo_verify.php?tracking_id=" +
      encodeURIComponent(trackingId) +
      "&exp=" +
      encodeURIComponent(exp || "") +
      "&sig=" +
      encodeURIComponent(sig || "");

    showToast("Verifying your PayMongo payment…");
    try {
      let res = null;
      let data = null;
      const maxAttempts = 4;

      for (let attempt = 1; attempt <= maxAttempts; attempt++) {
        res = await fetch(endpoint, { headers: { Accept: "application/json" } });
        data = await res.json();
        if (res.ok && data && data.success === true && data.paid) {
          break;
        }
        // Retry briefly if payment is still finalizing or transient 502
        if (attempt < maxAttempts && ((!res.ok && res.status === 502) || (res.ok && data && data.success === true && !data.paid))) {
          await new Promise((r) => setTimeout(r, 2000));
          continue;
        }
        break;
      }

      if (!res || !res.ok || !data || data.success !== true) {
        showToast((data && data.message) || "Could not verify PayMongo payment right now. Please refresh to retry.");
        return;
      }

      if (!data.paid) {
        showToast(data.message || "Payment is still processing. Please refresh in a moment or check Track Order.");
        return;
      }

      // Only strip URL params once payment is confirmed
      clearReturnParams();

      const itemsList = Array.isArray(data.items)
        ? data.items.map((it) => ({
            id: String(it.id || ""),
            name: String(it.name || it.id || "Item"),
            size: String(it.size || ""),
            qty: Number(it.qty) || 1,
            unitPrice: Number(it.unit_price) || 0,
            lineTotal: Number(it.line_total) || 0,
          }))
        : [];

      const order = {
        id: "#" + data.tracking_id,
        trackingCode: String(data.tracking_id),
        name: String(data.customer_name || "Customer"),
        email: String(data.customer_email || ""),
        mobile: String(data.mobile_number || "—"),
        address: String(data.delivery_address || ""),
        notes: String(data.order_notes || ""),
        payment:
          "PayMongo Instant Payment" +
          (data.gcash_reference ? " (Ref. " + data.gcash_reference + ")" : ""),
        items: itemsList,
        voucherCode: data.voucher_code || null,
        voucherLabel: data.voucher_label || null,
        shippingVoucherCode: data.shipping_voucher_code || null,
        shippingVoucherLabel: data.shipping_voucher_label || null,
        totals: {
          subtotal: Number(data.subtotal) || 0,
          shipping: Number(data.shipping) || 0,
          discount: Number(data.discount_amount) || 0,
          shippingDiscount: Number(data.shipping_discount_amount) || 0,
          total: Number(data.total_amount) || 0,
        },
        date: new Date(data.created_at || Date.now()).toLocaleString("en-PH", {
          dateStyle: "medium",
          timeStyle: "short",
        }),
        emailSent: Boolean(data.email_sent),
      };

      lastConfirmedOrder = order;
      cart = [];
      appliedItemVoucher = null;
      appliedShippingVoucher = null;
      saveCart();
      renderCart();

      el.modal.hidden = false;
      setPageScrollLock(true);
      showConfirmation(order);
      showToast("Payment verified! Thank you for your order.");

      await Promise.all([loadProductsFromServer(), loadPublicVouchers()]);
      renderProducts();
    } catch (err) {
      showToast("Could not verify PayMongo payment. Please check Track Order with #" + trackingId + ".");
    }
  }

  /* ---------- Init ---------- */
  async function init() {
    el.year.textContent = new Date().getFullYear();
    if (el.cartDrawer) el.cartDrawer.inert = true;

    // Render and wire core interactions immediately so nav, cart, and tracker are responsive right away
    renderProducts();
    renderCart();
    buildQR();
    bindEvents();
    setupScrollSpy();
    setupHeroReel();
    initAddressSelector();

    await Promise.all([loadProductsFromServer(), loadPaymentConfig(), loadPublicVouchers(), loadReviewSummaries()]);
    renderProducts();
    renderCart();

    // Handle PayMongo automatic return (?paymongo_status=success|cancelled&tracking_id=LT-...)
    try {
      const params = new URLSearchParams(window.location.search);
      const pmStatus = (params.get("paymongo_status") || "").trim().toLowerCase();
      const pmTrack = (params.get("tracking_id") || "").trim().replace(/^#/, "").toUpperCase();
      const pmSig = (params.get("sig") || "").trim();
      const pmExp = (params.get("exp") || "").trim();
      if ((pmStatus === "success" || pmStatus === "cancelled") && /^LT-[A-Z0-9]{4,12}$/.test(pmTrack) && pmSig) {
        await handlePayMongoReturn(pmStatus, pmTrack, pmSig, pmExp);
      }
    } catch (e) {
      /* ignore PayMongo return handling errors */
    }

    // Auto-open Order Tracker (and jump to Rate Your Products when ?rate=1) from status emails
    try {
      const params = new URLSearchParams(window.location.search);
      const trackParam = (params.get("track") || "").trim().replace(/^#/, "").toUpperCase();
      const rateParam = params.get("rate") === "1";
      if (/^LT-[A-Z0-9]{4,12}$/.test(trackParam)) {
        openTrackOrder(trackParam, rateParam);
        if (window.history && typeof window.history.replaceState === "function") {
          window.history.replaceState(null, "", window.location.pathname + window.location.hash);
        }
      }
    } catch (e) {
      /* ignore URL parsing issues */
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();

