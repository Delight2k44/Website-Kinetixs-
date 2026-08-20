# 🚀 WordPress to Static HTML Migration (GitHub Pages)

This repository contains the converted static HTML/CSS/JS version of the WordPress website (**[sport.alristyle.co.za](https://sport.alristyle.co.za)**), formatted for hosting on **GitHub Pages**.

---

## 📌 Migration Summary & Work Completed

1. **Extraction of WordPress Assets:**
   - Unpacked the full WordPress site backup (`sport.alristyle.co.za.zip`) containing `hostinger-ai-theme`, Elementor plugins, uploads, and site assets.

2. **Static HTML Conversion:**
   - Crawled and exported all rendered pages (`index.html`, `about/`, `services/`, `contact/`, `case-studies/`, etc.) from the WordPress installation into static `.html` files.
   - Inlined PHP template partials and resolved server-side PHP dependencies.
   - Updated internal links from `.php` to `.html` navigation.

3. **Asset Optimization & Organization:**
   - Downloaded and mapped all static assets (stylesheets, JavaScript files, Elementor UI scripts, images, icons, and web fonts) into standard relative directory structures (`wp-content/`, `wp-includes/`).
   - Cleaned up lingering server-side PHP tags while preserving client-side interactivity.

---

## 📁 Repository Structure

```text
├── index.html                   # Main Homepage
├── about/
│   └── index.html               # About Us Page
├── services/
│   └── index.html               # Services Page
├── contact/
│   └── index.html               # Contact Page
├── case-studies/
│   └── index.html               # Case Studies Page
├── wp-content/                  # Theme Styles, Plugins & Uploaded Media
│   ├── themes/hostinger-ai-theme/
│   ├── plugins/elementor/
│   └── uploads/
├── wp-includes/                 # Core JavaScript libraries (jQuery, Dashicons, etc.)
└── convert_php_to_html.py       # Custom Python conversion utility
```

---

## ⚡ How to Deploy on GitHub Pages

1. Go to your repository on GitHub: **[Delight2k44/Website-Kinetixs-](https://github.com/Delight2k44/Website-Kinetixs-)**
2. Click **Settings** (top tab) ➔ **Pages** (left sidebar).
3. Under **Build and deployment**:
   - **Source:** `Deploy from a branch`
   - **Branch:** `main` ➔ `/ (root)`
4. Click **Save**.
5. Your live site will be deployed for free at:
   `https://delight2k44.github.io/Website-Kinetixs-/`

---

## ⚙️ Dynamic Features Note
Because GitHub Pages serves static files, dynamic server-side PHP features (such as standard WP-Admin dashboard or MySQL database calls) do not run on GitHub Pages. 
- **Contact Forms:** Can be connected to free serverless form providers like [Formspree](https://formspree.io) or [Web3Forms](https://web3forms.com).
- **Comments:** Can be connected to [Giscus](https://giscus.app) or Disqus if needed.
