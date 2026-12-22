# USEO Lead Tracker

Lead-tracking dashboards an agency creates for its clients, fed by the clients' landing pages. It replaces the
"Leads Tracking Sheet" Excel template: every form enquiry lands on a sheet the client's sales team works, with
attribution, follow-ups, tasks, reports, import and export.

This is a standalone Laravel application. It was extracted from the Lead Dashboards module of the agency CRM and
no longer needs the CRM: it has its own code, database, sign-in, configuration and deployment.

| Who | Where | What |
| --- | --- | --- |
| The agency's team | `/lead-dashboards` | Create client dashboards, connect landing pages, manage client logins, open a client's dashboard, import, export, see the team's activity |
| A client | `/lead-dashboard/{slug}` | Their own dashboard: overview, leads sheet, reports, tasks, activity, their team |
| Landing pages | `/lead-intake/{token}` | Where forms post leads (public; one script line or a plain form) |

## Requirements

- PHP 8.2 or newer with these extensions: `ctype`, `curl`, `dom`, `fileinfo`, `mbstring`, `openssl`, `pdo`, `tokenizer`, `xml`, `zip`, and `pdo_mysql` (or `pdo_sqlite`)
- Composer 2
- Node.js 20.19+ or 22.12+ (only to build the CSS and JavaScript)
- MySQL 8 / MariaDB 10.6+ in production. SQLite works for a local try-out and is what the tests use

No Redis, queue worker or scheduled task is needed.

## Quick start (local)

```bash
cd lead-tracker
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite        # .env.example uses SQLite; for MySQL see docs/INSTALL.md
php artisan migrate
php artisan lead-tracker:install      # asks for the agency name and the first admin's name, email and password
npm install
npm run build
php artisan serve
```

Open <http://localhost:8000> and sign in with the admin you just created.

## Tests

```bash
php artisan test
```

140 tests, on SQLite in memory. They need no `.env`, no database server and no built assets.

## Documentation

| File | What |
| --- | --- |
| [docs/INSTALL.md](docs/INSTALL.md) | Installing step by step, every `.env` setting, database setup, dependencies |
| [docs/DEPLOY.md](docs/DEPLOY.md) | Building and deploying to a server or shared hosting, updating, backups |
| [docs/lead-dashboards.md](docs/lead-dashboards.md) | How the product works, for the team and for clients; where each part of the code is |
| [docs/EXTRACTION.md](docs/EXTRACTION.md) | What was taken from the CRM, what changed, what was left behind, moving the CRM's leads over, known limits |

## Stack

Laravel 12, Livewire 3 with Volt single-file pages, Tailwind CSS 3, Vite 7, spatie/laravel-permission 6 for the
team's roles. Excel and Word files are read and written by the app's own code (`app/Services/LeadDashboard`).
