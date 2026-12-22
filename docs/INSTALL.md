# Installing Lead Tracker

For a production server, read this first and then [DEPLOY.md](DEPLOY.md).

## 1. What the server needs

| Need | Version | Why |
| --- | --- | --- |
| PHP | 8.2+ (developed on 8.4) | Laravel 12 |
| PHP extensions | `ctype`, `curl`, `dom`, `fileinfo`, `mbstring`, `openssl`, `pdo`, `tokenizer`, `xml` | Laravel |
| | `zip` | Reading and writing `.xlsx` and `.docx` (import, export) |
| | `curl`, `dom` | "Check page": reads a landing page to find its forms |
| | `pdo_mysql` or `pdo_sqlite` | The database |
| Composer | 2.x | PHP packages |
| Node.js | 20.19+ or 22.12+ | Building CSS and JavaScript (not needed on the server if you upload `public/build`) |
| Database | MySQL 8 / MariaDB 10.6+, or SQLite 3.35+ | |

Check PHP: `php -m` lists the extensions.

## 2. Get the code and packages

```bash
cd lead-tracker
composer install            # production: composer install --no-dev --optimize-autoloader
npm install
npm run build               # writes public/build
```

`vendor/`, `node_modules/` and `public/build/` are not in Git. They are created by these commands.

## 3. Environment (`.env`)

```bash
cp .env.example .env
php artisan key:generate
```

Then edit `.env`. Everything Lead Tracker reads:

| Setting | Default | Meaning |
| --- | --- | --- |
| `APP_NAME` | `Lead Tracker` | Name in emails |
| `APP_ENV` | `local` | `production` on a live server |
| `APP_KEY` | empty | Set by `php artisan key:generate`. Never change it on a live site: sessions and reset links stop working |
| `APP_DEBUG` | `true` | **`false` in production** (otherwise errors show code and settings to visitors) |
| `APP_URL` | `http://localhost:8000` | The public address, with the folder if installed in one (`https://example.com/leads`). Landing pages load the lead script from this address and post leads to it, so it must be the address visitors' browsers reach |
| `APP_TIMEZONE` | `Asia/Dubai` | Dates and times are saved and shown in this zone. Decide before the first lead arrives; keep the CRM's zone if you bring its leads over |
| `FORCE_HTTPS` | `false` | `true` behind a proxy that ends HTTPS when `APP_URL` cannot start with `https://` |
| `BRAND_AGENCY_NAME` | `APP_NAME` | The agency's name on the clients' sign-in page |
| `BRAND_FAVICON` | `favicon.ico` | A file under `public/` or a full URL |
| `BRAND_LOGO` | empty | Logo on the sign-in pages: a file under `public/` or a full URL |
| `BRAND_PRIVACY_URL` | empty | Link to your privacy policy (a full URL), shown under the "forgot password" and "new password" forms. Empty: no link |
| | | An admin can set all four `BRAND_` values in the app instead (**Branding** in the sidebar); what is saved there wins |
| `DB_CONNECTION` and `DB_*` | `sqlite` | See step 4 |
| `DB_TIMEZONE` | `+04:00` | MySQL / MariaDB only: the zone the database works in for this app, as the CRM set it. Keep it in step with `APP_TIMEZONE` |
| `CRM_DB_*` | not set | Only to bring the CRM's lead dashboards over once: see EXTRACTION.md, "Moving the CRM's leads over" |
| `SESSION_DRIVER` | `database` | Sessions in the `sessions` table |
| `SESSION_LIFETIME` | `120` | Minutes before a session ends by itself (clients, and the upper limit for the team) |
| `AUTH_IDLE_TIMEOUT` | `20` | Minutes without activity before a team member is signed out, as in the CRM. `0` switches it off. Clients are not affected |
| `SESSION_SECURE_COOKIE` | on when `APP_URL` starts with `https://` or `FORCE_HTTPS=true` | Sends the session cookie over HTTPS only. Set `true` or `false` to decide yourself |
| `CACHE_STORE` | `database` | Also holds the sign-in and intake rate limits |
| `QUEUE_CONNECTION` | `database` | Nothing is queued: alerts are sent while the lead is saved. No worker needed |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `log` | New-lead emails and the team's password reset emails. The CRM's mail settings work as they are: `MAIL_ENCRYPTION=tls` or `ssl` is read when `MAIL_SCHEME` is not set, and `MAIL_MAILER=sendgrid` with `SENDGRID_API_KEY` is there too. With `log` no email is sent: alerts still appear in the dashboards, and "Forgot Password?" cannot deliver its link |
| `LEAD_DASHBOARD_DEDUPE_MINUTES` | `30` | The same form submission again within this time is saved once |
| `LEAD_DASHBOARD_RATE_LIMIT` | `20` | Leads accepted per minute from one IP address to one dashboard |
| `LOG_CHANNEL`, `LOG_LEVEL` | `stack`, `debug` | Log file: `storage/logs/laravel.log`. Use `LOG_LEVEL=warning` or `error` in production |

Never put `.env` in Git or anywhere the web server can serve it.

## 4. Database

Lead Tracker has its own database. It does not read or write the CRM's.

**MySQL / MariaDB** (production):

```sql
CREATE DATABASE lead_tracker CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'lead_tracker'@'localhost' IDENTIFIED BY 'choose-a-strong-password';
GRANT ALL PRIVILEGES ON lead_tracker.* TO 'lead_tracker'@'localhost';
```

```ini
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=lead_tracker
DB_USERNAME=lead_tracker
DB_PASSWORD=choose-a-strong-password
```

**SQLite** (local try-out): keep `DB_CONNECTION=sqlite` and create the file with `touch database/database.sqlite`.

Create the tables:

```bash
php artisan migrate           # production: php artisan migrate --force
```

| Migration | Tables |
| --- | --- |
| `0001_01_01_000000_create_users_table` | `organizations`, `users` (the team), `password_reset_tokens`, `sessions` |
| `0001_01_01_000001_create_cache_table` | `cache`, `cache_locks` |
| `0001_01_01_000002_create_jobs_table` | `jobs`, `job_batches`, `failed_jobs` |
| `0001_01_01_000003_create_permission_tables` | `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` |
| `0001_01_01_000004_create_notifications_table` | `notifications` (the bell in client dashboards) |
| `2026_12_01_000000_create_lead_dashboard_tables` | `lead_dashboards`, `lead_dashboard_users`, `lead_dashboard_leads`, `lead_dashboard_activities`, `lead_dashboard_tasks`, `lead_dashboard_members`, `lead_dashboard_audits` |
| `2026_12_01_000100_create_lead_tracker_roles` | Adds the roles `Lead Dashboard Manager`, `Lead Dashboard Member`, `Admin` |

There is nothing to seed.

## 5. The organization and the first admin

```bash
php artisan lead-tracker:install
```

It asks for the agency's name and the first admin's name, email and password (at least 8 characters), and prints
the sign-in address. Without questions:

```bash
php artisan lead-tracker:install --organization="Your Agency" --name="Your Name" --email="you@example.com"
```

(the password is still asked for, so it does not stay in the shell history). Run it again to add another admin; it
never changes an existing account. Everyone else is added in the app: **Users → New user**.

## 6. Files the web server must be able to write

`storage/` and `bootstrap/cache/`. Uploaded pictures (team members' photos, the agency's logo and icon) are kept in
`storage/app/public` and served by the app itself (`/media/...`), so `php artisan storage:link` is not needed.
On Linux, for a web server running as `www-data`:

```bash
chown -R www-data:www-data storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache
```

## 7. Run it

Local: `php artisan serve`, then open the address it prints.

Production: point the web server's document root at `lead-tracker/public` (see [DEPLOY.md](DEPLOY.md)).

Check it is up: `GET /up` answers 200.

## 8. First use

1. Sign in at `/lead-dashboards/login`.
2. **New lead dashboard**: the client's name, a username and password for them, their landing page links.
3. On the dashboard's **Connect landing pages** tab, copy the one script line into the landing page.
4. **Send test lead**, then **Open client dashboard** to see it as the client does.

## Dependencies

PHP packages (`composer.json`):

| Package | Used for |
| --- | --- |
| `laravel/framework` ^12 | The framework |
| `livewire/livewire` ^3.6, `livewire/volt` ^1.7 | Every page is a Volt single-file Livewire component |
| `spatie/laravel-permission` ^6.24 | The team's roles (Admin / Member) |
| `laravel/tinker` | `php artisan tinker` on the server |

Development only: `phpunit/phpunit`, `fakerphp/faker`, `mockery/mockery`, `nunomaduro/collision`, `laravel/pint`,
`laravel/pail`, `laravel/sail`.

JavaScript (`package.json`, build time only): `vite`, `laravel-vite-plugin`, `tailwindcss` 3, `@tailwindcss/forms`,
`postcss`, `autoprefixer`, `axios`, `concurrently`.

Loaded by the browser from other sites: SweetAlert2 (cdn.jsdelivr.net), the Inter and Plus Jakarta Sans fonts
(fonts.bunny.net, fonts.googleapis.com). The pages need these to look right, so visitors' browsers must reach them.
