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
- **No Login / Guest Checkout:** Frictionless ordering directly from the cart drawer.
- **Product Catalog (KATSA & Essentials):** Responsive product grid with eco-fabric tags, size selectors (`S`, `M`, `L`, `XL`), and prices in Philippine Pesos (`₱`).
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
├── assets/
│   └── logo.png          # Leafs & Thread transparent brand logo
├── index.html            # Main storefront, cart drawer, and checkout modal
├── style.css             # Responsive styles and brand design tokens
├── script.js             # Cart state, validation, and Fetch API checkout
├── db.php                # .env loader and PDO MySQL connection
├── place_order.php       # JSON POST endpoint for validating & saving orders
├── database.sql          # MySQL schema (leafs_and_thread_db & orders table)
├── .env.example          # Environment configuration template
├── .env                  # Local environment secrets (ignored by Git)
├── .htaccess             # Blocks direct web access to .env and .sql files
└── .gitignore            # Git ignore rules
```

---

## Database Details
- **Database Name:** `leafs_and_thread_db`
- **Table:** `orders`
- **Columns:**
  - `id` (Primary Key, Auto Increment)
  - `tracking_id` (Unique, e.g. `LT-48291`)
  - `customer_name`
  - `mobile_number`
  - `delivery_address`
  - `order_notes`
  - `items_json` (JSON snapshot of ordered items, subtotal, and shipping)
  - `total_amount` (`DECIMAL(10,2)`)
  - `payment_method` (`COD` or `GCash`)
  - `gcash_reference` (nullable, required for `GCash`)
  - `created_at` (Timestamp)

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
2. Open **http://localhost/phpmyadmin**, go to the **Import** tab, select `database.sql`, and click **Import**.

### 3. Start the Site
Run PHP's built-in server from the project folder:
```powershell
php -S 127.0.0.1:8080
```
Then open **http://127.0.0.1:8080** in your browser.

*(Alternatively, copy the folder into `xampp/htdocs/leafs-thread/` and visit `http://localhost/leafs-thread/`.)*
