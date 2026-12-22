# Building and deploying Lead Tracker

Install steps and every setting are in [INSTALL.md](INSTALL.md). This page is what is different on a live server.

## Before you start

- Lead Tracker gets its **own database and its own address** (a domain, a subdomain such as `leads.example.com`, or a folder). It shares nothing with the CRM.
- The address is part of every client's sign-in link and of the script line pasted into landing pages. Choose it once: changing it later means sending clients new links and editing every landing page.
- Use HTTPS. Landing pages on HTTPS cannot post leads to an `http://` address.

## Build

On your computer or a build server, inside `lead-tracker/`:

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
```

`npm run build` writes `public/build/` (one CSS file, one JavaScript file, `manifest.json`). The server needs that
folder but not Node.js: build anywhere and upload `public/build/` with the rest.

## Production `.env`

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://leads.example.com
# The session cookie is HTTPS-only by itself when APP_URL starts with https://
# AUTH_IDLE_TIMEOUT=20                    # minutes before an idle team member is signed out
LOG_LEVEL=warning
DB_CONNECTION=mysql
# DB_HOST, DB_DATABASE, DB_USERNAME, DB_PASSWORD
# DB_TIMEZONE=+04:00                      # the default; keep it in step with APP_TIMEZONE
MAIL_MAILER=smtp
# MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS
```

Generate `APP_KEY` once on the server (`php artisan key:generate`) and keep it.

## Web server

The document root is **`lead-tracker/public`**, never `lead-tracker/` itself: `.env`, `storage/` and the code must
not be reachable from the web.

**Apache** (and most shared hosting): `public/.htaccess` is included. Enable `mod_rewrite` and `AllowOverride All`.

**Nginx**:

```nginx
server {
    listen 443 ssl;
    server_name leads.example.com;
    root /var/www/lead-tracker/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

**Shared hosting without a choice of document root**: put the app outside the web folder (for example
`~/lead-tracker`) and make the web folder (`public_html`, or a subdomain's folder) a link to `~/lead-tracker/public`,
or point the subdomain at that folder in the hosting panel.

**In a folder** (`https://example.com/leads`): set `APP_URL` to the full address with the folder. Links, the lead
script and Livewire's requests follow it.

**Behind a proxy or CDN** (Cloudflare, a load balancer): the app trusts the proxy's forwarded headers to know the
visitor's IP address and that the request was HTTPS. The lead intake limit is per IP address, so the server must
only be reachable through that proxy; a server open to the internet directly lets a sender fake its address.

## First deploy

```bash
php artisan key:generate
php artisan migrate --force
php artisan lead-tracker:install
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Make `storage/` and `bootstrap/cache/` writable by the web server (INSTALL.md, step 6).

Then check:

1. `https://your-address/up` answers 200.
2. Sign in at `/lead-dashboards/login`.
3. Create a dashboard, **Send test lead**, **Open client dashboard**.
4. From another site (or with `curl`), post to the dashboard's intake address shown on **Connect landing pages** and see the lead arrive.
5. Use **Forgot Password?** once to confirm email is delivered.

## Updating

```bash
php artisan down
git pull                                   # or upload the new files
composer install --no-dev --optimize-autoloader
npm ci && npm run build                    # or upload the new public/build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan up
```

While the app is down, landing pages get an error instead of saving leads. Keep that window short, or update at a
quiet hour.

After changing `.env`, run `php artisan config:cache` again: a cached configuration ignores the file.

## Background work

None. New-lead alerts and emails are sent while the lead is being saved; there is no queue worker and no cron job
to set up. A slow mail server therefore slows the landing page's form answer: use a mail service that answers
quickly.

## Backups

Everything worth keeping is in the database (leads, logins, history) and in `.env` (the `APP_KEY`). Back up both,
and `storage/app/public` (team members' photos and the agency's logo and icon).
Import files are read once and not kept (Livewire holds an upload as a temporary file under `storage/app` and clears old ones itself).

## Security checklist

- `APP_DEBUG=false`, `APP_ENV=production`.
- Document root is `public/`.
- HTTPS, with `APP_URL` starting with `https://` (the session cookie is then HTTPS-only), or `SESSION_SECURE_COOKIE=true`.
- **Sign-ins** in the sidebar (admins) shows every team sign-in and failed attempt with its IP address; look at it now and then.
- `.env` readable only by the web server's user.
- A database user that can only use Lead Tracker's database.
- The first admin's password is strong; other people are added on the Users page and removed there when they leave.
- Each dashboard's intake address contains its secret key. If one leaks, **Change connection key** on the dashboard's Connect landing pages tab (admins) replaces it (the landing page's script line must then be updated).
