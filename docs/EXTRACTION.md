# Extraction notes: from the CRM's Lead Dashboards module to Lead Tracker

Lead Tracker was the "Client Lead Dashboards" module of the agency CRM (the repository this folder sits in). This
page records what was copied, what was changed, what was left behind, and what is still to do.

## How it was done

- The module was **copied out**, not moved. Nothing in the CRM was changed or deleted: on the branch
  `lead-managment`, `git diff main -- . ':!lead-tracker'` is empty. The CRM still has its own Lead Dashboards pages.
- The new app is a fresh Laravel 12 project in `lead-tracker/`. It can be moved to its own repository as it is: it
  refers to nothing outside its folder.
- Classes keep their names and the `App\...` namespace, so the business logic is the CRM's line for line and saved
  notification rows (`App\Models\LeadDashboardUser`) still resolve.
- URLs are the same: `/lead-intake/{token}`, `/lead-intake/{token}/snippet.js`, `/lead-dashboard/{slug}/...`,
  `/lead-dashboards/...`. A script line or sign-in link only changes its domain.

"Lead Management" here means the Client Lead Dashboards. The CRM's two other lead features, AI voice leads (`/leads`,
`/sales`) and CRM-H leads, are different products and stay in the CRM.

## Files copied without changes

| Part | Files |
| --- | --- |
| Models | `app/Models/LeadDashboardActivity.php`, `LeadDashboardAudit.php`, `LeadDashboardLead.php`, `LeadDashboardTask.php`, `LeadDashboardUser.php` |
| Services | `app/Services/LeadDashboard/`: `DashboardInput`, `LandingPageChecker`, `LeadAssignment`, `LeadAudit`, `LeadChannel`, `LeadDateRange`, `LeadExporter`, `LeadFilters`, `LeadHistory`, `LeadImporter`, `LeadIntake`, `LeadReport`, `LeadStats`, `LeadVisitor`, `LeadWordExport`, `LeadWork`, `NewLeadNotifier`, `Spreadsheet` |
| Notifications | `app/Notifications/LeadDashboard/NewLeadReceived.php`, `TeamAlert.php` |
| Controllers | `app/Http/Controllers/LeadDashboard/ExportController.php`, `IntakeController.php`, `LoginController.php`, `OpenClientDashboardController.php` |
| Middleware | `app/Http/Middleware/LeadDashboardAuthenticate.php`, `LeadIntakeCors.php` |
| Trait | `app/Livewire/LeadPortal/ResolvesLeadDashboard.php` |
| Client pages | `resources/views/livewire/lead-portal/` (`account`, `activity`, `bell`, `login`, `overview`, `reports`, `tasks`, `team`, `leads/index`), `resources/views/layouts/lead-portal.blade.php` |
| Components | `resources/views/components/lead-portal/` (`breakdown-chart`, `donut-chart`, `sparkline`), `components/input-error.blade.php` |
| Other views | `resources/views/lead-dashboard/thanks.blade.php`, `layouts/partials/keep-session-fresh.blade.php`, `livewire/lead-dashboards/partials/activity-row.blade.php` |
| Intake script | `resources/lead-dashboard/snippet.js` |
| Config | `config/lead_dashboards.php` |
| Styles | `public/css/crm-themes.css`, `public/css/humyn-auth.css`, `postcss.config.js` |

Comments in these files still say "the CRM" in places. They describe where the code ran; the code itself has no
link to the CRM.

## Files copied and changed

| File | Change |
| --- | --- |
| `app/Models/LeadDashboard.php` | The `client()` relation to the CRM's `Client` model is removed. The `client_id` column stays as a plain number |
| `app/Services/LeadDashboard/LeadDashboardAccess.php` | The list of CRM pages a lead-only user could open (`SHARED_ROUTES`) is removed. The rules are unchanged |
| `app/Http/Controllers/LeadDashboard/AdminLoginController.php` | No longer uses the CRM's workspace service; the "where were they going" check is `App\Support\SafeRedirect`. The refusal message no longer points to "the main sign-in page" |
| `resources/views/livewire/lead-dashboards/index.blade.php` | New layout; no longer loads or shows the linked CRM client |
| `resources/views/livewire/lead-dashboards/show.blade.php` | New layout; the "CRM client" picker and line are removed (saving settings leaves `client_id` as it is); the test lead is labelled "Lead Tracker" instead of "CRM" (`utm_source` `lead-tracker-test`, channel tag `Lead-Tracker-Test`) |
| `resources/views/livewire/lead-dashboards/users.blade.php` | New layout; wording; a removed person's email can be added again (in the CRM that was done on the CRM's Users page) |
| `resources/views/livewire/lead-dashboards/activity.blade.php` | New layout |
| `resources/views/livewire/pages/auth/lead-login.blade.php` | Comment only |
| `resources/views/livewire/pages/auth/forgot-password.blade.php`, `reset-password.blade.php` | Links go to the Lead Tracker sign-in; the CRM's privacy policy link is removed |
| `resources/views/layouts/guest.blade.php` | Without the CRM's branding settings, passkey script and idle sign-out script |
| `resources/lead-dashboard/ajax-form.html` | One comment ("sends to Lead Tracker") |
| `resources/css/app.css` | The CRM's stylesheet without the rules for its old login animation, Trix and the email editor |
| `docs/lead-dashboards.md` | Rewritten where it described the CRM around the module |
| `tests/Feature/LeadDashboard*.php`, `LeadManagementLoginTest.php` | See "Tests" below |

## New in Lead Tracker

| File | What it replaces |
| --- | --- |
| `app/Models/User.php` | The CRM's `User`, reduced to what the module used: organization, roles, `isAdmin()`, the dashboards a member looks after |
| `app/Models/Organization.php` | The CRM's `Organization`: id, name, slug |
| `app/Support/Branding.php`, `config/branding.php` | The CRM's Settings → Branding. Now three `.env` values |
| `app/Support/SafeRedirect.php` | One method of the CRM's `Services\CrmH\Workspace` |
| `app/Http/Controllers/Auth/LogoutController.php` | The CRM's sign-out route |
| `app/Console/Commands/InstallLeadTracker.php` | Nothing: the CRM had its users already. Creates the organization and the first admin |
| `resources/views/layouts/admin.blade.php` | The CRM's shell (`layouts/marketing`): sidebar with the three team pages, profile menu, pop-ups |
| `resources/views/livewire/lead-dashboards/account.blade.php` | The CRM's profile page, for name, email and password only |
| `resources/views/components/application-logo.blade.php`, `auth-session-status.blade.php`, `auth/humyn-panel.blade.php` | The CRM's components of the same names, without CRM branding |
| `routes/web.php`, `routes/auth.php`, `bootstrap/app.php`, `app/Providers/` | The module's lines from the CRM's files of the same names |
| `database/migrations/` | See "Database" |
| `tests/Feature/LeadTrackerStandaloneTest.php` | Tests for what is new |

## Left behind on purpose

- **Everything else in the CRM**: clients, projects, tasks, finance, HR, email, AI voice leads, CRM-H, the client portal.
- **`ConfineLeadDashboardManagers`** middleware: it kept lead-only users out of the CRM's other pages. There are no other pages now.
- **Passkey (face) sign-in** and the **20-minute idle sign-out** for the team: both are CRM-wide features with their own tables and scripts. The session still ends after `SESSION_LIFETIME` minutes without activity.
- **The CRM's rule that "Admin" and "Head of Client Service" run Lead Dashboards**: here the `Admin` role alone is the super admin (see "Roles").
- **Composer packages** the module never used: Google API client, WebAuthn, Slack notifications, SimpleXLSX, the database export package. **npm**: Trix, Quill.
- **The CRM's maintenance routes and scripts.** The CRM's `routes/web.php` has addresses that run migrations, clear caches or change data, open to anyone or guarded only by a fixed token in the code, and its `public/` folder and project root hold debug scripts and database dumps. None of that was copied. They are worth removing from the CRM too; that is a separate job.

## Roles

| Role in the database | Shown as | Can |
| --- | --- | --- |
| `Lead Dashboard Manager` | Admin | Everything: all client dashboards, create and delete them, Users, Activity |
| `Lead Dashboard Member` | Member (RM) | Only the client dashboards ticked for them; no creating, deleting, disabling or managing users |
| `Admin` | (super admin) | The same as Lead Dashboard Manager. Not listed on the Users page |

The `Admin` role is kept so that the access rules (`LeadDashboardAccess`) are the CRM's unchanged and CRM admins'
accounts keep working if they are brought over. `lead-tracker:install` gives the first person
`Lead Dashboard Manager`; nothing in the app hands out `Admin`.

Clients' logins are separate (table `lead_dashboard_users`, guard `lead_dashboard`): owner, head of sales, qualifier,
sales manager. Those are unchanged.

## Database

The CRM built the lead tables with eleven migrations (`2026_11_12_100000` to `2026_11_25_120000`). Lead Tracker
creates the result in one, `2026_12_01_000000_create_lead_dashboard_tables.php`, with the same tables, columns,
types and defaults. Differences:

- `lead_dashboards.client_id` has no foreign key (there is no `clients` table). The number is kept.
- `users` has only `org_id`, `name`, `email`, `email_verified_at`, `password`, `remember_token`. `org_id` is required.
- `organizations` has only `name` and `slug`.
- Index names are short fixed names (`ld_leads_date_index` and so on).
- The CRM's one-off data change (`2026_11_16_130000`: "Sales Qualified" → Qualified, SQL Yes / No → Qualified / Non Qualified) is not included, because a new database has no old values.

The consolidated schema was written from the CRM's migration files. It has not been compared against the live
CRM database, because no copy of that database with the lead tables was available (the SQL dumps in the CRM
repository do not contain them). Compare before moving data: see the next section.

## Moving the CRM's leads over (not done yet)

Lead Tracker starts empty. The CRM's live leads are only in its production database, and no export was available
during the extraction, so no data was moved and no import script was written. When an export is available:

1. In the CRM, run its migrations so every lead table is at its latest version.
2. Set `APP_TIMEZONE` in Lead Tracker to the CRM's (`Asia/Dubai`): saved times carry no zone.
3. Install Lead Tracker and run `php artisan migrate` (not `lead-tracker:install` yet).
4. Compare each table's columns between the two databases (`SHOW CREATE TABLE`), in case the live CRM differs from its migration files.
5. Copy, keeping the ids, in this order:
   1. `organizations`: `id`, `name`, `slug` (derive a slug if the CRM has none), timestamps.
   2. `users`: only people with the role `Admin`, `Lead Dashboard Manager` or `Lead Dashboard Member`, plus anyone named in `lead_dashboards.created_by`, `lead_dashboard_members.user_id` or `lead_dashboard_audits.user_id`. Columns: `id`, `org_id`, `name`, `email`, `email_verified_at`, `password`, timestamps. Passwords are bcrypt hashes and keep working.
   3. Roles: role ids differ between the two databases, so give each copied person their role again **by name** (`$user->assignRole('Lead Dashboard Manager')`), not by copying `model_has_roles`.
   4. `lead_dashboards`, then `lead_dashboard_users`, `lead_dashboard_leads`, `lead_dashboard_activities`, `lead_dashboard_tasks`, `lead_dashboard_members`, `lead_dashboard_audits`. All columns as they are.
   5. `notifications` rows whose `notifiable_type` is `App\Models\LeadDashboardUser` (the clients' bells). Optional.
6. Clients' usernames and passwords keep working. Their sign-in link changes domain only.
7. On each landing page, change the script line's domain (or the form's address) to Lead Tracker's. The connection keys are the same, so nothing else changes. Until a page is changed it keeps sending leads to the CRM.
8. Send a test lead to each dashboard and open it.

During the change-over both systems accept leads. Pick a moment, switch the landing pages, then copy once more or
re-import the last leads from the CRM with its Export and Lead Tracker's Import.

## Tests

`php artisan test`: 92 tests pass (SQLite in memory).

- The CRM's eight lead test files run here: 86 tests. 74 passed on the first run without any change. One more passed once the
  time zone default was set to the CRM's (`Asia/Dubai`). The other 11 were edited because they checked CRM pages
  (`/clients`, the CRM's Users page, the main `/login`, the CRM sidebar), the old refusal message, the "CRM"
  test-lead labels, or ran the CRM's one-off data migration. One of them was replaced ("the main login page is unchanged" → "someone already signed in skips the sign-in page").
- `LeadTrackerStandaloneTest` adds 6: the tables and roles the migrations create, `lead-tracker:install`, the home
  and sign-in redirects, the account page, password reset by email, and adding a removed person again.

The CRM itself was checked after the extraction: its code is unchanged (the diff outside `lead-tracker/` is empty)
and its own lead tests still pass there (`php vendor/bin/phpunit --filter "LeadDashboard|LeadManagementLogin"`:
86 tests, 1152 assertions, SQLite in memory). The rest of the CRM's test suite was not run.

## Checked by hand

On a local install (SQLite, `php artisan serve`): team sign-in; creating a dashboard; leads posted with `curl` as a
landing page does (CORS preflight, JSON post, the same lead twice saved once, a plain form post redirected to the
thank-you page, a honeypot post accepted but not saved, a wrong key refused, the script file served); Send test
lead; Open client dashboard; changing a cell on the sheet; CSV, Excel and Word exports; Reports; the team's Activity
page showing all of it; the client's own sign-in with username and password and every client page; the Users and
Account pages; the phone layout.

A clean install was also done from the committed files alone, in an empty folder outside the repository
(`git archive`, then the README's steps): `composer install`, `.env`, key, `migrate`, `lead-tracker:install`,
`npm ci`, `npm run build`, `php artisan test` (92 pass), the sign-in page and built CSS served, and
`config:cache`, `route:cache`, `view:cache`.

Not checked: sending real email (the local mailer was `log`), MySQL (tests and the local run used SQLite), an
install in a sub-folder, and a production server behind a proxy.

## Known limits and what is left

1. **Data**: the CRM's leads are not moved (above).
2. **MySQL**: the migrations use only standard column types and were written for MySQL, but were run on SQLite only. Run `php artisan migrate` on MySQL once before going live.
3. **One organization**: the code keeps the CRM's `org_id` on every query and the tests cover two organizations, but there is no page to create a second one. `lead-tracker:install` creates the first and adds admins to it.
4. **Branding** is in `.env` (name, favicon, logo). The product name "USEO Lead Tracker / Powered by Humyn" is written in the layouts and sign-in pages.
5. **Team sign-in** has no passkeys and no two-factor step, and no idle sign-out beyond the session lifetime.
6. **Email** is sent while the lead is saved, as in the CRM. A slow mail server slows the form's answer.
7. **Styles**: `public/css/crm-themes.css` is the CRM's whole theme file and `resources/css/app.css` still has rules for CRM pages that do not exist here. Harmless, and it keeps the look identical; it can be trimmed later.
8. **Confirmation boxes**: both shells register a pop-up for "Are you sure?" questions through a Livewire hook that this Livewire version does not call, so the browser's own box appears instead. The CRM has the same code and behaves the same.
9. **Fonts and SweetAlert2** load from other sites (INSTALL.md, "Dependencies").
10. The CRM still contains its copy of the module. Both work side by side. Removing it from the CRM is a later, separate change.
