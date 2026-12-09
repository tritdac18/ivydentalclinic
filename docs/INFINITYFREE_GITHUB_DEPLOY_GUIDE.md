# Ivy Dental Clinic — Recovery & InfinityFree + GitHub Deployment Guide

This guide covers:
1. **Fixing Gmail API Token Expiry** (and preventing future 1-hour / 7-day lockouts)
2. **Using the Built-in Mock PayMongo (`demo`) Mode** (locally and on InfinityFree)
3. **Deploying Easily to InfinityFree and Connecting GitHub** (automated deploys via GitHub Actions FTPS)

---

## 1. Recovering & Permanently Fixing Gmail Email Token Expiry

### Why Your Email Tokens Kept Expiring
1. **No `refresh_token` was being requested**: Previously `auth/google/setup.php` did not set `access_type=offline` and `prompt=consent`, so Google only returned a 1-hour access token that could never auto-refresh. **(Fixed in code.)**
2. **Refresh token was overwritten on refresh**: When Google refreshes an access token, the response often omits `refresh_token`. Overwriting `config/gmail_token.json` erased it. **(Fixed in code — existing `refresh_token` is now preserved.)**
3. **Google Cloud OAuth Consent Screen left in "Testing" mode**: Google automatically revokes refresh tokens **every 7 days** for apps in Testing mode!
4. **Verification page crashed on expired tokens**: `verify_email.php` initialized the Gmail client even when only checking a code in MySQL. **(Fixed in code — Gmail client is now lazy-loaded only when sending.)**

### Step-by-Step Recovery
1. Open [Google Cloud Console → APIs & Services → OAuth consent screen](https://console.cloud.google.com/apis/credentials/consent).
   - Under **Publishing status**, click **Publish App** (change from *Testing* to *In Production*).
   - *Note*: You do **not** need Google verification just to send from your own Gmail account — you will see an "Unverified app" warning once during authorization; click **Advanced → Go to [App Name] (unsafe)** to approve your own clinic Gmail. Doing this stops the 7-day token expiry!
2. Go to **APIs & Services → Credentials → OAuth 2.0 Client IDs**:
   - Under **Authorized redirect URIs**, make sure you have BOTH:
     - Local: `http://localhost/ivydentalclinic/auth/google/callback.php`
     - Production (InfinityFree): `https://YOUR-INFINITYFREE-DOMAIN/auth/google/callback.php`
   - Download the updated JSON and save it to `config/credentials.json`.
3. Update `config/gmail_config.php`:
   - Set `GMAIL_REDIRECT_URI` to match the exact URL of the environment you are authorizing.
   - Set `GMAIL_SENDER_EMAIL` to your clinic Gmail address.
4. Visit `https://YOUR-DOMAIN/auth/google/setup.php?force=1` in your browser and complete the Google sign-in.
5. Verify the page says: **`Refresh token present: Yes (auto-refresh enabled)`**.

### Recommended Long-Term Alternative (Zero OAuth Expiry)
If you ever want to stop dealing with OAuth tokens altogether:
- Enable **2-Step Verification** on the clinic Gmail account → create a **Google App Password** → send mail with **PHPMailer** via SMTP (`smtp.gmail.com`, port `587` TLS) or a free transactional email API like **Brevo / Resend** (Note: InfinityFree blocks outbound SMTP ports 25/465/587 on free accounts, so **Gmail API over HTTPS (port 443)** or **Brevo/Resend HTTP API** is the best choice on InfinityFree!).

---

## 2. Using the Mock PayMongo (`demo`) Payment Mode

Because your PayMongo account is deactivated, `config/payment_mode.php` now supports `demo` mode on **any host** (XAMPP, PHP built-in server, and InfinityFree):

- **How it works**:
  - When `demo` mode is active, online downpayments (`process_downpayment_paymongo.php`) and online invoice payments (`payments.php`) skip the PayMongo API, create a `DEMO-...` transaction record, and redirect to `payments/demo/checkout.php?payment_id=...`.
  - On the demo checkout screen, you can click **Simulate successful payment** (marks payment `Completed`, updates appointment to `Scheduled` or invoice to `Paid`/`Partial`, and renders a local confirmation email preview without calling Gmail) or **Simulate failed payment**.
  - `verify_my_payments.php` automatically skips PayMongo API polling in demo mode.

- **How to enable / disable**:
  - Create (or edit) `config/payment_mode.local.php` (this file is git-ignored so secrets/mode stay per-server; copy from `config/payment_mode.local.example.php`):
    ```php
    <?php
    define('IVY_PAYMENT_MODE', 'demo'); // change to 'paymongo' once you have active PayMongo keys
    ```
  - Locally, `config/payment_mode.local.php` is already set to `'demo'` for you.

---

## 3. Full Step-by-Step Guide: Deploying to InfinityFree & Connecting GitHub

InfinityFree free hosting does not provide SSH or `git pull` directly on the server, so the cleanest, zero-manual-FTP workflow is **GitHub Actions + FTPS** (every `git push` to `main` automatically deploys to InfinityFree's `htdocs/`!).

### Phase A — Prepare Your InfinityFree Account & Database
1. Sign in to [InfinityFree Client Area](https://dash.infinityfree.com/) and open your hosting account (or create a new free hosting account + subdomain).
2. Note your **FTP Details** (from the Account Details page):
   - **FTP Hostname**: e.g. `ftpupload.net`
   - **FTP Username**: e.g. `if0_40821754`
   - **FTP Password**: click *Show/Hide* to copy
   - **Website folder**: `/htdocs` (or `/yourdomain.com/htdocs` for addon domains)
3. Open **Control Panel (VistaPanel) → MySQL Databases**:
   - Create a database (e.g. `if0_40821754_db_ivydental`) and note:
     - **MySQL Hostname** (e.g. `sql205.infinityfree.com`)
     - **MySQL Username**, **MySQL Password**, **Database Name**
4. Click **phpMyAdmin** next to your database → **Import** → upload your latest SQL dump from `database/dumps/if0_40821754_db_ivydental.sql` → click **Go**.
5. In VistaPanel → **Select PHP Version**, ensure PHP **8.2** (or 8.1+) is selected.

### Phase B — Push Your Project to GitHub Safely
1. Verify `config/` secrets are **NOT** tracked by Git (`.gitignore` already ignores `config/*` except `config/*.example.php` and `config/payment_mode.php`):
   ```powershell
   git status
   ```
2. Commit and push to your GitHub repository:
   ```powershell
   git add .
   git commit -m "Fix layouts, broken handlers, Gmail refresh token, and demo payment mode"
   git push origin main
   ```

### Phase C — Connect GitHub to InfinityFree (Auto-Deploy on Every Push)
1. In your GitHub repo, go to **Settings → Secrets and variables → Actions → New repository secret** and add:
   - `FTP_SERVER` → `ftpupload.net`
   - `FTP_USERNAME` → your InfinityFree FTP username (e.g. `if0_40821754`)
   - `FTP_PASSWORD` → your InfinityFree FTP password
2. Create `.github/workflows/deploy-infinityfree.yml` in your repo:
   ```yaml
   name: Deploy to InfinityFree

   on:
     push:
       branches: [ main ]
     workflow_dispatch:

   jobs:
     deploy:
       runs-on: ubuntu-latest
       steps:
         - name: Checkout code
           uses: actions/checkout@v4

         - name: Install Composer dependencies (production)
           uses: php-actions/composer@v6
           with:
             args: --no-dev --optimize-autoloader

         - name: Deploy via FTPS to InfinityFree
           uses: SamKirkland/FTP-Deploy-Action@v4.3.5
           with:
             server: ${{ secrets.FTP_SERVER }}
             username: ${{ secrets.FTP_USERNAME }}
             password: ${{ secrets.FTP_PASSWORD }}
             protocol: ftps
             server-dir: /htdocs/
             exclude: |
               **/.git*
               **/.git*/**
               **/.github/**
               database/**
               docs/**
               config/db.php
               config/gmail_config.php
               config/paymongo_config.php
               config/security.php
               config/payment_mode.local.php
               config/credentials.json
               config/gmail_token.json
               uploads/**
   ```
   > **Why `config/*.php` and `uploads/**` are excluded**: Your live server credentials and uploaded patient files stay safely on InfinityFree and are never overwritten by GitHub deploys!
3. Push that workflow file to `main` — go to the **Actions** tab on GitHub to watch it upload your site automatically.

### Phase D — One-Time Server Configuration on InfinityFree
Using InfinityFree's **Online File Manager** (or FileZilla) inside `/htdocs/config/`:
1. Copy each `*.example.php` to its real filename and fill in your InfinityFree values:
   - `config/db.php` → InfinityFree MySQL host, DB name, username, password
   - `config/security.php` → copy from `config/security.example.php`
   - `config/payment_mode.local.php` → `<?php define('IVY_PAYMENT_MODE', 'demo');`
   - `config/gmail_config.php` → set `GMAIL_REDIRECT_URI` to `https://YOUR-DOMAIN/auth/google/callback.php`
   - `config/credentials.json` → upload from Google Cloud Console
   - `config/paymongo_config.php` → copy from `config/paymongo_config.example.php` (placeholders are fine while in `demo` mode)
2. Ensure `/htdocs/uploads/` exists and is writable (`755`).
3. Visit `https://YOUR-DOMAIN/auth/google/setup.php?force=1` once to authorize Gmail and generate `config/gmail_token.json`.
4. Open `https://YOUR-DOMAIN/` and test:
   - Login as Admin, Receptionist, Dentist, and Patient (verify consistent layout + role-specific sidebar)
   - Book an appointment → Demo Payment Checkout → Simulate Successful Payment
   - Create/edit/delete an invoice, search appointments, upload/view dentist files.

### InfinityFree Gotchas to Keep in Mind
- **No outbound SMTP**: Always use Gmail API (HTTPS) or an HTTP email API, never raw SMTP.
- **No real server cron jobs**: If you need `send_maintenance_reminders.php` to run daily, use a free external cron service like [cron-job.org](https://cron-job.org/) to ping the URL (protect it with a secret query token).
- **Large `vendor/` folder**: `google/apiclient-services` has thousands of unused service classes; InfinityFree has an **inode limit (~30,000 files)**. If FTPS upload is slow or hits the inode limit, add this to `composer.json` to keep ONLY Gmail:
  ```json
  "scripts": {
      "pre-autoload-dump": "Google\\Task\\Composer::cleanup"
  },
  "extra": {
      "google/apiclient-services": [
          "Gmail"
      ]
  }
  ```
  Then run `composer update` — this shrinks `vendor/` from ~15,000 files down to ~500 files!
