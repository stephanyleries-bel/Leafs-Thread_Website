# Leafs & Thread — Sustainable Apparel E-Commerce Website

> *Woven by Nature, Made with Purpose.*  
> **A Sustainable, Affordable, and Fashionable.**

A responsive, **guest-checkout** e-commerce website built for **Leafs & Thread (L&T)** — a sustainable Philippine clothing brand crafting everyday wardrobe essentials from upcycled zero-waste *katsa* textiles and organic linen.

Customers can browse garments, pick sizes, manage their cart, and place orders directly via **Cash on Delivery (COD)** or **GCash QR Payment** without needing to create an account or sign in.

---

## Brand Identity
- **Target Customers:** Urban professionals, eco-conscious consumers, and modern minimalists looking for sustainable, everyday wardrobe essentials.
- **Brand Personality:** Purpose-driven, authentic, professional, and earth-conscious.
- **Brand Voice:** *Versatile, Upcycled, Purposeful.*

---

## Key Features
- **Role-Selection Landing Page (`index.html`):** Visitors choose whether to continue as a **Customer** (straight to the storefront) or a **Manager** (to the Manager Log In / Sign Up portal).
- **No Login / Guest Checkout (`pages/shop.html`):** Frictionless ordering directly from the cart drawer for customers.
- **Manager Authentication & Dashboard (`admin/admin-auth.php`, `admin/admin.php`):** Secure PHP session login & sign-up (`password_hash` / `password_verify` + CSRF protection) where managers can publish/remove products in the live storefront catalog and review customer orders.
- **Product Catalog (KATSA & Essentials):** Responsive product grid synced with MySQL (`api/api_products.php`), with eco-fabric tags, size selectors (`S`, `M`, `L`, `XL`), and prices in Philippine Pesos (`₱`).
- **Persistent Slide-Out Cart:** Add, remove, and adjust item quantities with automatic subtotal calculation saved in `localStorage`.
- **Payment Methods:**
  - **Cash on Delivery (COD)**
  - **GCash (QR Code Payment)** with scannable-style QR box, account details, and 13-digit reference number validation.
- **Database-Backed Orders:** Server-side validation, price verification, unique Order Tracking ID generation (`LT-XXXXX`), and permanent storage in MySQL.

---

## Tech Stack
| Layer | Technology |
|---|---|
| **Frontend** | Semantic HTML5, Modern CSS3 (Flexbox & CSS Grid), Vanilla JavaScript (ES6+) |
| **Typography** | Google Fonts — *Cormorant Garamond* (Headings), *Roboto* (Buttons & UI), *DM Sans* (Body) |
| **Backend** | PHP 8+ (PDO with Prepared Statements, zero-dependency `.env` loader) |
| **Database** | MySQL / MariaDB (via XAMPP) |

### Color Palette
| Token | Hex | Usage |
|---|---|---|
| Natural Flax | `#F4F1EA` | Page background canvas |
| Dark Moss Green | `#4B5320` | Headers, primary buttons, footer |
| Warm Linen | `#EADEC9` | Product cards, hero container, summary boxes |
| Warm Ochre | `#D4A373` | Accents, highlights, italic emphasis |
| Dark Charcoal | `#1E1E1E` | Readable body text |

---

## Project Structure
```text
Leafs-Thread_Website/
├── admin/
│   ├── admin-auth.php       # Manager Log In & Sign Up portal
│   ├── admin.php            # Protected Manager Dashboard (products & orders)
│   └── admin-logout.php     # Manager session logout
├── api/
│   ├── api_products.php     # JSON GET endpoint returning live products from MySQL
│   └── place_order.php      # JSON POST endpoint for validating & saving orders
├── assets/
│   ├── css/
│   │   └── style.css        # Responsive styles and brand design tokens
│   ├── js/
│   │   └── script.js        # Cart state, live product fetch, validation, and checkout
│   ├── media/               # Campaign videos and media
│   ├── products/            # Product photos
│   └── logo.png             # Leafs & Thread transparent brand logo
├── config/
│   └── db.php               # .env loader, PDO connection, and schema bootstrap
├── database/
│   └── database.sql         # MySQL schema (orders, admins, and products tables)
├── pages/
│   └── shop.html            # Customer storefront, cart drawer, and checkout modal
├── index.html               # Role-selection landing page (Customer vs Manager)
├── .env.example             # Environment configuration template
├── .env                     # Local environment secrets (ignored by Git)
├── .htaccess                # Blocks direct web access to .env, .sql, and db.php
└── .gitignore               # Git ignore rules
```

---

## Database Details
- **Database Name:** `leafs_and_thread_db`
- **Tables:**
  - `orders` — Customer orders (`tracking_id`, `customer_name`, `mobile_number`, `delivery_address`, `order_notes`, `items_json`, `total_amount`, `payment_method`, `gcash_reference`, `created_at`)
  - `admins` — Registered manager accounts (`full_name`, `email`, `password_hash`, `role`, `created_at`)
  - `products` — Live storefront catalog (`sku`, `name`, `price`, `tag`, `badge`, `art`, `description`, `created_at`)

---

## How to Run Locally (XAMPP)

### 1. Configure Environment
Copy `.env.example` to `.env` (already configured for XAMPP defaults):
```env
APP_NAME="Leafs & Thread"
APP_URL=http://127.0.0.1:8080

DB_HOST=localhost
DB_PORT=3306
DB_NAME=leafs_and_thread_db
DB_USER=root
DB_PASS=
DB_CHARSET=utf8mb4
```

### 2. Start MySQL & Import the Database
1. Start **MySQL** (and **Apache** if using phpMyAdmin) in the **XAMPP Control Panel**.
2. Open **http://localhost/phpmyadmin**, go to the **Import** tab, select `database/database.sql`, and click **Import**.

### 3. Start the Site
Run PHP's built-in server with the security router from the project folder:
```powershell
php -S 127.0.0.1:8080 router.php
```
Then open **http://127.0.0.1:8080** in your browser.
*(Running with `router.php` enables the custom **404 Not Found** and **403 Restricted Access** UI pages and blocks direct access to sensitive files like `.env`, `config/db.php`, and `database/database.sql`.)*

*(Alternatively, copy the folder into `xampp/htdocs/leafs-thread/` and visit `http://localhost/leafs-thread/`.)*
