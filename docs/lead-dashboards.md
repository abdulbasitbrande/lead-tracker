# Client Lead Dashboards

A lead-tracking dashboard for an agency client, replacing the "Leads Tracking Sheet" Excel template.
The agency's team creates it in Lead Tracker; the client signs in at its own URL and works their landing page leads there.

Installing and hosting the app: [INSTALL.md](INSTALL.md) and [DEPLOY.md](DEPLOY.md). Where it came from and what changed: [EXTRACTION.md](EXTRACTION.md).

## For the agency (the team)

Who (**Users** in the sidebar, with **Activity**, for Admins; `lead-dashboards.users`; `App\Services\LeadDashboard\LeadDashboardAccess`):

- **Admins** (role "Lead Dashboard Manager"): every client dashboard of the organization; create and delete dashboards; manage these users. The first one is created by `php artisan lead-tracker:install`.
- **Super admins** (role "Admin" or "Head of Client Service"): the same rights. These are the roles that ran Lead Dashboards in the CRM, kept so their accounts carry over; they are not listed on the Users page and change their own details on their Account page.
- **Members** (an RM, role "Lead Dashboard Member"): only the client dashboards ticked for them on the Users page (table `lead_dashboard_members`). They open them, add logins, reset passwords, change landing page fields and settings, import and export. They delete or disable nothing: no creating or deleting dashboards, no Disable, no removing landing pages, no disabling or removing logins, no new connection key, no managing users; inside a client dashboard they opened with Open, no deleting leads and no disabling or removing the client's team (`LeadAudit::memberInClientDashboard`). Any other dashboard is "not found" for them. The list shows each dashboard's RMs.

Everyone on the team signs in at `/lead-dashboards/login` (`/` and `/login` lead there) and signing out goes back to it. **Forgot Password?** on that page emails a reset link (needs a real mailer, see INSTALL.md). Each person changes their own name, email, photo and password under their name (top right) → **Account, photo & password**, and can delete their own account there after typing their password (the only admin cannot: nobody could manage the users after; the client dashboards, leads and the activity log stay).

**Idle sign-out** (`App\Http\Middleware\LogoutIdleUsers`, `layouts/partials/idle-logout`, `.env` `AUTH_IDLE_TIMEOUT`, 20 minutes): a team member who does nothing for that long is signed out, with a warning a minute before and a note on the sign-in page after. Moving the mouse or typing in any open tab counts as activity. Clients are not signed out this way.

**Sign-ins** (`lead-dashboards.sign-ins`, admins only; table `user_login_logs`, `App\Services\SignInLog`): every sign-in to the team's pages and every failed attempt, with the email, IP address, browser and time, searched by name, email or IP and filtered by result.

**Branding** (`lead-dashboards.branding`, admins only; `App\Support\Branding`): the agency's name, logo, browser-tab icon and privacy policy link as clients see them on their sign-in page. Until something is saved the `.env` values show (`BRAND_AGENCY_NAME`, `BRAND_LOGO`, `BRAND_FAVICON`, `BRAND_PRIVACY_URL`). Uploaded pictures are in `storage/app/public` and served by `App\Http\Controllers\MediaController` (`/media/...`).

Open tabs and "419 Page expired": signing in to a client dashboard (Open, or its own sign-in) and signing out of one keep the page token (CSRF) when a team member is signed in in the same browser, so their Lead Dashboards tabs keep working. Every layout also fetches the current token when a tab is shown again (`layouts/partials/keep-session-fresh`, route `session.token`), and a Livewire request that still gets a 419 takes the fresh token (a visible page reloads) instead of showing the error box.

**Activity** (`lead-dashboards.activity`, admins only; table `lead_dashboard_audits`, `App\Services\LeadDashboard\LeadAudit`): everything the team did, grouped by person (most recently active first; each with their number of actions and latest five, and **See all** for the rest, page by page), with which client, what and when, filtered by person, client, kind and period, with a search. It holds signing in, Open, every change a team member makes to a dashboard (settings, logins, landing pages, fields, imports, exports, test leads, enabling and disabling, deleting) and to users, and everything they do inside a client dashboard after Open, marked "In client dashboard" (lead changes with old → new values). Only requests from the client dashboard's own pages count as in it (`LeadAudit::markClientPages`): what they do on the Lead Dashboards pages while a client dashboard is still open in the browser is logged as their own action there. After Open, the dashboard's own history names the team member, not the client's owner login. Entries stay when a dashboard is deleted ("Convertly (deleted)"). The clients' own changes are on each dashboard's Activity tab.

When an admin creates a client dashboard, **Responsible member (RM)** picks the member who looks after it (optional); Manage → **Settings** → Responsible members changes it later (admins only, one or more). It is the same link as the clients ticked on the Users page, so the member sees that client in their list as soon as they sign in.

**New user** asks for name, email, password (one is suggested), role and, for a member, their clients; the sign-in link, email and password are shown once (Copy all). Everyone signs in at `/lead-dashboards/login`. Edit changes the role and clients, name, email and a new password. **Remove** takes the roles and clients away and gives the person a random password, so they cannot sign in any more; adding the same email again later gives that person access back, with a new password. Nobody can make themselves a member or remove themselves. Someone with no Lead Tracker role cannot sign in. In the list, a dashboard's name opens the client dashboard (like Open, no client password); **Manage** opens its settings.

1. Sidebar → **Lead Dashboards** → **New lead dashboard**.
2. Enter the client name, a username and password (a password is suggested), and the landing page links.
   Optionally add a contact email for new-lead alerts and extra alert emails.
3. Copy the URL, username and password shown once, and send them to the client.
   The password can be reset later (Manage → Client logins), and more logins can be added.
4. Connect the landing pages (below), then press **Send test lead** to check the connection.

Usernames only need to be unique within a dashboard (two clients can both have `sales`). A login works once **Add login** has been pressed and it appears in the list; the client signs in at that dashboard's own URL, which is a normal form post (`LeadDashboard\LoginController`), not a Livewire action, because the host strips cookies from Livewire responses.

**Open** (on the list and the dashboard's page) goes straight into the client dashboard in a new tab, without the client's password. It signs you in as the dashboard's most senior active login (Owner, then Head of Sales, then Qualifier), so anything you change there is recorded under that login; the client's own "last signed in" time is not changed. A disabled dashboard, or one with only Sales Manager logins, cannot be opened this way (`LeadDashboard\OpenClientDashboardController`).

Disable a dashboard from the list or its page: the client can no longer sign in and landing page posts are refused (404) until it is enabled again.

URLs:

| What | URL |
| --- | --- |
| Client sign-in | `/lead-dashboard/{slug}/login` |
| Client dashboard | `/lead-dashboard/{slug}` |
| Lead intake (forms post here) | `POST /lead-intake/{token}` |
| Embeddable snippet | `/lead-intake/{token}/snippet.js` |
| Admin | `/lead-dashboards` |

The `{token}` is secret-ish: it only allows *adding* leads to that dashboard, and it is visible in the landing page's HTML.
If it leaks or is abused, use **Change connection key** (Manage → Connect landing pages) and update the landing pages.

## Connecting a landing page

The exact code, with the dashboard's own URL filled in, is on the dashboard's **Connect landing pages** tab.

### Recommended: the landing page's own form + one script line

No new form is needed. The Connect tab has three steps:

- **1. Your landing pages** lists the dashboard's landing pages (the same list as Settings), each with **Check page**, plus **Check all pages** and **+ Add and check** for a new page (it joins the dashboard's landing pages; × takes one off, its leads stay). A checked page shows whether the script is on it and each form on it, named as its leads will be marked (Form 1, Popup…), with its fields and whether the field list covers it. A form not covered has **Add its fields**; when any are missing, **Add the fields of every form** adds them all at once (each name once).
- **2. The fields to send** is one list for every page and form. Under each field it says which checked forms have it ("On: Form 1, Popup"), or "Not on any checked page". The starting list (name, phone, email, message) is only an example: the first fields added replace it. Press **Save fields**.
- **3. Add this one line to every landing page.**

In detail:

1. **List the form's fields.** For each field of the form already on the landing page, enter its `name="…"` (right-click the field → Inspect; page builders use names like `form_fields[name]` or `your-email`) and choose what it is: Name, First name, Last name, Phone, Email, Interested in, Message, Lead source, or "Other answer" (kept on the lead under the field's own name). Add or remove rows any time and press **Save fields**. The list needs a phone or email field.
2. **Add one line to the page**, once, before `</body>` or as a Google Tag Manager Custom HTML tag:

   ```html
   <script src="https://brande-staging.com/lead-intake/TOKEN/snippet.js" async></script>
   ```

When a visitor submits the form, the script reads the listed fields and sends a copy to the dashboard in the background (`navigator.sendBeacon`, so it survives the page moving on to a thank-you page), with the visitor's UTM tags, gclid / fbclid (remembered for 90 days), the landing page and the referrer. The form itself is not touched: its own emails, validation and thank-you page work as before.

- The script loads the field list from Lead Tracker each time (cached for a minute), so changing the list never means editing the landing page.
- Forms on the page without any of the listed fields (search, newsletter) are ignored. With more than one lead form, set "More than one form on the page?" to a CSS selector such as `#contact-form`.
- **Several landing pages, several forms on a page** (say a popup and a footer form with different field names): put every form's fields in the one list; several names can be the same thing (`form_fields[name]` → Name and `your-name` → Name). Each form is read on its own, so each sends only its own fields. Leave "More than one form on the page?" empty, or list every lead form (`#popup-form, #footer-form`).
- **Which form sent the lead** is kept on it as **Form** (`form_name`): where the form sits (Popup, Footer, Header) and its own name (`data-lead-form="…"` on the form, else the form's `name` (Elementor's form name), a hidden `form_name` field, `aria-label` or `id`), e.g. "Popup: Get a quote" or "Footer". Forms that would read the same are numbered in page order ("New Form 1", "New Form 2"); a form with nothing to go on is "Form 3". To choose the name yourself, add `data-lead-form="Footer form"` to the `<form>`. A webhook or plain form can send `form_name` (or `_form`). It shows in the lead's Visitor details and the Landing page tooltip on the sheet, as a Form filter on the sheet, as "By Form" in Reports, and as a Form column in exports. Leads from before this change have none ("Not known").
- It listens for the form's `submit` event before the page builder's own handlers, so it works with Elementor, WordPress forms, Webflow and plain HTML forms. A "form" that is only a button running custom JavaScript, with no `<form>` element, has no submit event: call `LeadDashboard.submit({...})` from that code instead.
- The same submission twice within 10 seconds (double click) is sent once; Lead Tracker also drops repeats within 30 minutes (`LEAD_DASHBOARD_DEDUPE_MINUTES`).
- With no field list saved, the same script falls back to the older behaviour described under "Other ways".

**Check a landing page** (same tab, above the field list) reads a page and shows:
- whether the script is on it, or a script with another dashboard's key;
- each form with its field names;
- whether the saved list fits each form. If none of the saved fields are on a form, nothing from that form reaches the dashboard.
- what leads from each form will be marked as ("Leads marked as Popup: Get a quote"), worked out the same way as the lead script.

It also suggests a list. Spam traps, tokens, tracking and hidden fields are left out, and a hidden "full" phone number with the country code (as intl-tel-input pages fill in on submit) wins over the visible one. **Use these fields** / **Add these to the field list** fills the editor (rows for other landing pages stay); then press **Save fields**.

Limits:
- Only public websites are fetched: no private or local addresses, ports 80 and 443 only, each redirect checked.
- At most 20 checks a minute per person.
- Forms built by JavaScript after the page loads, and scripts added through Google Tag Manager, are not in the HTML and cannot be seen.

### Or: a new form that sends with AJAX

Paste the ready-made form and script (`resources/lead-dashboard/ajax-form.html`, shown with the right URL on the Connect tab) where the form should appear.
When the visitor presses Send, the browser posts the fields as JSON with `fetch` to the intake URL in the background; the page does not reload or redirect.
The form then shows "Thank you" (or the error message Lead Tracker returns, e.g. "Enter an email address or phone number.") in place and clears itself.

It also sends the visitor's `utm_*`, `gclid` and `fbclid` (remembered for 90 days in the browser), the page URL as `landing_page_url`, and an external `referrer`, and pushes `{event: 'lead_form_submit'}` to `dataLayer` for Google Ads / GTM conversions.
Keep the hidden `_hp` field: it catches bots.

To keep an existing form and only change how it sends, call the intake URL from your own code:

```js
fetch('https://brande-staging.com/lead-intake/TOKEN', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
  body: JSON.stringify({ name, phone, email, service, message, utm_source, utm_campaign, gclid, landing_page_url: location.href })
}).then(r => r.json()).then(d => d.ok ? showThanks() : showError(d.message));
```

How the intake answers browsers (CORS, `app/Http/Middleware/LeadIntakeCors.php`):

- The preflight (`OPTIONS`, sent because of `Content-Type: application/json`) is answered `204` with `Access-Control-Allow-Origin`, `-Methods: POST, OPTIONS`, `-Headers: Content-Type, Accept, X-Requested-With`, cached for a day.
- Allowed origin: `*` (any website), or, when the dashboard only accepts its landing page domains (Settings), only those domains and their subdomains, echoed back with `Vary: Origin`. Other origins get no CORS headers, and their posts get `403`.
- Every answer carries the headers, including `404`, `422` and `429` (the middleware runs outside the rate limiter), so the page can always read the JSON. No cookies are sent or needed.

### Other ways (collapsed under "Other ways to connect")

#### Snippet without a field list

Paste before `</body>`, or add it in Google Tag Manager as a Custom HTML tag:

```html
<script src="https://brande-staging.com/lead-intake/TOKEN/snippet.js" data-forms="all" async></script>
```

- Sends every form on the page (`data-forms="all"`), or only forms matching a CSS selector (`data-forms="form.lead-form"`), or, without `data-forms`, only forms with a `data-lead-dashboard` attribute.
- Captures the same attribution as the AJAX form (plus `msclkid`, `ttclid`, `gbraid`, `wbraid`, `li_fat_id`) and adds the hidden `_hp` field to each form.
- Default mode: stops the normal submit, posts to the dashboard, then shows a thank-you message in place of the form (`data-success-message="…"`) or redirects (`data-redirect="/thank-you"`). Pushes `{event: 'lead_dashboard_submit'}` to `dataLayer`.
- Forms that already submit somewhere (Elementor, Webflow, Contact Form 7 emails): add `data-mode="passive"` to the script tag or the form. The form keeps working as before and a copy is sent to the dashboard.
- Custom JavaScript pages: `LeadDashboard.submit({ name, email, phone, service, message }).then(r => …)`.

#### Plain HTML form (page reloads)

```html
<form action="https://brande-staging.com/lead-intake/TOKEN" method="POST">
  <input name="name" required>
  <input name="phone" type="tel" required>
  <input name="email" type="email">
  <input name="service">
  <textarea name="message"></textarea>
  <input type="text" name="_hp" style="display:none" tabindex="-1" autocomplete="off">
  <input type="hidden" name="redirect_to" value="https://offer.client.com/thank-you">
  <button>Send</button>
</form>
```

`redirect_to` must be on one of the dashboard's landing page domains (no open redirects); otherwise, or without it, the visitor sees a hosted thank-you page.
UTM tags are only captured if the form includes them as fields.

#### Webhook (Zapier, Make, Unbounce, WordPress plugins, server code)

`POST` form fields or JSON to `https://…/lead-intake/TOKEN` with `Accept: application/json`:

```bash
curl -X POST 'https://brande-staging.com/lead-intake/TOKEN' \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"name":"Jane Doe","phone":"+971501234567","email":"jane@example.com","service":"Implants","utm_source":"google","utm_campaign":"summer","gclid":"abc","landing_page_url":"https://offer.client.com/"}'
```

### JSON answers (AJAX, snippet and webhooks)

`201 {"ok":true,"message":…,"duplicate":false}` new lead (bots that fill `_hp` get the same answer and are dropped) · `200 {"ok":true,"duplicate":true}` double submit · `422 {"ok":false,"message":…,"errors":…}` no email/phone or invalid · `403` not from a landing page domain (when restricted) · `404` unknown key or disabled dashboard · `429` rate limit.

### Field names

Field names are matched case-insensitively, with `-` and spaces treated as `_`:

| Lead column (sheet) | Accepted names |
| --- | --- |
| Name | `name`, `full_name`, `your-name`, `first_name` + `last_name`, … |
| Phone | `phone`, `phone_number`, `mobile`, `tel`, `whatsapp`, `your-phone`, … |
| Email ID | `email`, `email_address`, `your-email`, … |
| Interested in (Service Type) | `service`, `service_type`, `interested_in`, `product`, `treatment`, … (checkbox groups are joined) |
| Any Other Comments | `message`, `comments`, `enquiry`, `notes`, `your-message`, … |
| Lead Source | `lead_source` (default **Form Enquiry**) |
| Attribution | `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `gclid`, `fbclid`, `landing_page_url`, `referrer` |
| Lead Source Channel | `leadsource` (also `url_lead_source`, `lead_source_url`) |

Any other field is kept and shown on the lead under "Other form answers". An email **or** a phone number is required.

### Protection

- Rate limit: `LEAD_DASHBOARD_RATE_LIMIT` posts per minute per IP per dashboard (default 20).
- Honeypot: `_hp`, `hp_website` or `website_url` filled → answered as success, not saved.
- Double submits: the same name + email + phone + service + message within `LEAD_DASHBOARD_DEDUPE_MINUTES` (default 30) is saved once.
- Optional (Manage → Settings): only accept posts whose `Origin` / `Referer` (or `landing_page_url`) is on a landing page domain or its subdomains.
- No session or cookies: the intake route is excluded from CSRF (`bootstrap/app.php`); CORS as described under the AJAX form.

## For the client

- **Overview:** named after the sheet's columns: Total leads, Leads Quality (MQL) Qualified / Non Qualified, SQL Qualified, Converted Yes (and conversion rate), Followup Required Yes and follow-up dates due; leads over time across the full width (Leads, MQL, SQL and Converted lines); the Leads Quality (MQL), SQL and Converted (Yes No) answers in that order; a funnel (leads → MQL → SQL → converted, bars from the left), breakdowns by Lead Source Channel ("No leadsource tag" for leads sent from a link without `?leadsource=`, added by hand, imported or test leads), channel, Lead Source, Assigned To (Sales Person), campaign and landing page. No list of newest leads or follow-ups due, no Interested in (Service Type) breakdown and no "See these leads" button (the Leads page and Reports have them). The client's owner logins are not in the sales lists (Assigned To, the Sales person filters); a lead already given to an owner still shows their name.
- **Leads:** the Leads Tracking Sheet itself, with no separate lead page. The sheet's columns in its order and with its headings (without Interested in (Service Type), which stays in the add-lead form, filters, Reports and exports), then a read-only Channel. Every cell is edited in place and saved when it changes. Dropdowns hold exactly the sheet's options: Lead Source (Form Enquiry, Whatsapp, Phone Call, Email, Online Chat Widget), Leads Quality (MQL) and SQL (Qualified, Non Qualified), Converted (Yes No) and Followup Required (Yes, No, In Progress, Future Prospect). A value the sheet does not allow is refused and the cell goes back. New landing page leads are at the top, tagged NEW until someone updates them. Also: search, Follow-up due, Not assigned, filters by every dropdown column, the date range, channel, campaign and landing page; tick rows to set a dropdown column, assign or delete together; **Add lead**, **Import**, **Export**. Date and Name stay put while scrolling sideways. Old links to a lead (`/leads/{id}`, older emails and alerts) open the sheet showing just that lead.
- **History:** every cell change is kept (who changed what, old → new) on the Activity page.
- **Activity:** everything on the dashboard, newest first.
- **Account:** name, alert email, change password.

A pipeline status is kept behind the sheet (it is not shown to the client) and follows its columns:
- Converted = Yes → Won; Converted = No → Lost (no more follow-up reminders); In Progress or Future Prospect reopen it.
- SQL = Qualified moves a new or contacted lead to Qualified.
- A follow-up or a sales comment moves a new lead to Contacted.
A follow-up date with no status yet appears under "Follow-ups due" from that day.

### New-lead alerts

- In the dashboard: the bell checks every 10 seconds; a new lead pops up and the overview / list refresh without a reload.
- Email: only when a real mailer is set in `.env` (`MAIL_MAILER` not `log` / `array`; for SMTP, `MAIL_HOST` set). Sent to each login with an email and "Email me" on, and to the dashboard's extra alert emails. Sent synchronously after the response (no queue worker needed).

### Team and roles

The login the agency creates with the dashboard is the client's **Owner**. Owners (and Heads of Sales) add the rest of their team on the dashboard's **Team** page: name, username, password (suggested), email and role. Each person signs in at the same dashboard link.

| Role | Sees | Can |
| --- | --- | --- |
| Owner | all leads | everything, including the team |
| Head of Sales | all leads | assign leads, manage the team (not Owners), import and delete leads |
| Qualifier | all leads | qualify leads and assign them to sales managers |
| Sales Manager | only leads assigned to them | update their leads on the sheet (not Assigned To), their own tasks |

- A sales manager's overview numbers, lists, exports, activity feed and sidebar counts cover only their own leads; another lead's URL is a 404 for them. Leads they add by hand are theirs.
- **Assigning**: on a lead ("Assigned to"), from the list (tick leads → "Assign to…"), or when adding a lead. The sheet's "Assigned To (Sales Person)" column shows the owner's name. The new owner is told in the dashboard (bell, pop-up) and by email when mail is set up.
- **New-lead alerts** go to Owners, Heads of Sales and Qualifiers; sales managers are alerted when a lead is assigned to them.
- Removing someone makes their leads unassigned; the dashboard always keeps at least one active Owner. The agency's team can also add logins with any role (Manage → Client logins).

### Working leads and tasks

Leads are worked on the sheet: Status or Comments from Sales, Followup Required, the 1st and 2nd Followup Date and their Status. A follow-up date with no Status yet shows under **Follow-up due** from that day.

The **Tasks** page holds the team's to-dos (call, WhatsApp, email, meeting or to-do, with a due date, priority and notes). Owners, heads of sales and qualifiers can give a task to anyone in the team, who is told about it; sales managers add tasks for themselves. It lists my tasks (or, for managers, everyone's) as overdue, today, upcoming or done, and the overview shows "My tasks".

### Channel: where a lead came from

Every landing page lead gets a **channel**, worked out when it arrives (`App\Services\LeadDashboard\LeadChannel`) and shown in the sheet's Channel column, in the overview ("By channel"), as a filter and in exports:

1. **Ad click IDs**, added by the platforms themselves: `gclid` / `gbraid` / `wbraid` → Google Ads (needs Google Ads auto-tagging on, the default), `msclkid` → Microsoft Ads, `ttclid` → TikTok Ads, `li_fat_id` → LinkedIn Ads. `fbclid` → "Facebook / Instagram": Facebook adds it to every click, ads and posts alike, so tag Meta ads with `utm_medium=paid_social` to see "Meta Ads".
2. **UTM tags**: a paid `utm_medium` (cpc, ppc, paid, paid_social, display…) → "{platform} Ads" by `utm_source`; email / social / organic / referral mediums → Email, Organic social, Organic search, Referral; other tags → Other campaign.
3. **Referrer**: a search engine → Organic search, a social site → Organic social, webmail → Email, any other site → Referral.
4. **Nothing** → Direct: typed in, a bookmark, a WhatsApp or app link (these send no referrer), a server-to-server webhook, or an ad whose link has no tracking.

Leads added by hand or imported without tags show "Added by hand" / "Imported". The sheet's own "Lead Source" column (Form Enquiry, Whatsapp…) is unchanged and shown under the channel.

### Phone numbers and forms sent twice

If the field on the list for Phone is empty when the form is sent, the snippet takes the number typed in the form's phone box (`input type="tel"`), with the country code its country picker shows (intl-tel-input). Pages like convertly.ae fill their "full number" field only when the number passes their own check, so a visitor whose number the page refused still arrives with what they typed. When the same enquiry (same email or phone, same message) is sent again within 30 minutes, it updates the first lead instead of adding another: the newer details win while nobody has updated the lead, and after that only its blanks are filled in.

### Lead Source (URL) and Lead Source Channel

Next to the sheet's own Lead Source (which stays Form Enquiry for landing page leads):

- **Lead Source (URL)**: the landing page the lead was sent from (`landing_page_url`). Not a column on the sheet; it is the "Lead Source (URL)" filter (contains…), Reports' "By Lead Source (URL)", the lead's Visitor details and exports.
- **Lead Source Channel**: the link's `?leadsource=` tag (`url_lead_source`), e.g. `ChatGPT-Ads-CRM-Dev` from `https://humyn.ae/lp/crm-development/?leadsource=ChatGPT-Ads-CRM-Dev`. The snippet keeps the tag with the other ad tags (90 days, so a visitor who comes back later without it still counts) and sends it as `leadsource`; the spelling of the tag in the link does not matter (`leadsource`, `LeadSource`, `lead_source`). With an older copy of the script, a plain form or a webhook, it is read from the lead's landing page link. It can be typed for other leads. Also in search, the filters, the overview and Reports ("By Lead Source Channel"), exports and imports. "Send test lead" sets it from the first landing page link's tag, else `CRM-Test`.

Imports: a "Lead Source (URL)" column holding web addresses fills Lead Source (URL); holding anything else (older sheets, where that column held the tag) fills Lead Source Channel. A "Lead Source Channel" column fills Lead Source Channel. (Before 25 Nov 2026, "Lead Source (URL)" was the name of the tag column; the data did not move, only the names.)

### Visitor details: the pages they opened

The lead script remembers the pages with the script that the visitor opened (the last 15, for 90 days) and sends them with the lead (`LeadVisitor`). On the lead's **Visitor details**, "Pages they opened" lists them in the order they were opened, with a summary ("6 page views of 2 pages, over 2 days"):

- The same page opened again straight after (a reload, or `/index.html` and `/` of the same page) is one line: "3 times · 19 Nov, 8:54 am – 10:39 am".
- A page opened again later, after other pages, gets its own line marked **Opened again · 2nd time** (counting every time it was opened). The last line is where the form was sent.
- Addresses are compared without `www.`, the query, `index.html` / `index.php` or a trailing slash. The script itself records `/index.html` as `/`.
- "Pages opened" and the sheet's Visitor column ("Desktop · 2 pages") count different pages, not views.

### Date range and filters on the sheet

All Leads, New Leads and Follow-ups Due show a **Date range** (Any date, Today, Yesterday, Last 7 / 14 / 30 / 90 days, This month, Last month, This year, All time, or Custom dates with From / To) and the main filters (Lead Source (URL), Leads Quality (MQL), SQL, Converted, Assigned To) at all times; **More filters** adds Lead Source, Followup Required, Channel, Campaign and Landing page. Under them, a line adds up the leads on screen (how many, MQL and SQL Qualified, Converted, not updated yet), with a link to the Reports for the same dates. Clear filters keeps the view picked in the menu.

### Reports

**Reports** in the menu (`/lead-dashboard/{slug}/reports`, `App\Services\LeadDashboard\LeadReport`): the last 7 days to start with, any range from the same picker, compared with the same number of days before. One filter row scopes everything: dates, Lead Source (URL), Channel, Sales person. On the page:

- **What stands out:** sentences worked out from the numbers (change on the previous period, the source that converts best, a big source whose leads are rarely qualified, leads not updated or not assigned, response time, follow-ups due, the best converting sales person, the busiest day and hours), each linking to those leads.
- **Headline numbers** with the change on the previous period: Leads, MQL Qualified, SQL Qualified, Converted, Conversion rate, and the median time from a landing page lead arriving to its first update.
- **Leads over time** (per day, week or month by the length of the range; Leads, MQL Qualified, Converted and the previous period), with hover details and a table view.
- **From lead to customer:** Leads → MQL → SQL → Converted.
- **Where the leads stand:** how the leads split over Leads Quality (MQL), SQL and Converted (Yes No).
- **By** Lead Source Channel, Channel, Lead Source, Interested in, Campaign, Lead Source (URL) and Form: leads, MQL, SQL, Converted and conversion rate for each.
- **Sales team** (owners, heads of sales and qualifiers): leads, worked, MQL, SQL, Converted, conversion rate, first update time and follow-ups due per person.
- **When landing page leads arrive:** day of the week × hour.
- **Follow-ups:** required, 1st and 2nd done, due with no status, required with no date, not updated, not assigned.

Sales managers see the report for their own leads only. Charts are drawn on the page (no chart library); every figure is also in a table or list.

### Lead quality

Leads Quality (MQL) and SQL both use the sheet's Qualified / Non Qualified. A sales-qualified lead is SQL = Qualified. (The CRM used to save "Sales Qualified" and SQL Yes / No; its own migration `2026_11_16_130000` converts them, so run the CRM's migrations before exporting its leads, see EXTRACTION.md.) On import, SQL "Yes" / "No" from older sheets are read the same way.

### Import and export

Import accepts the Leads Tracking Sheet (.xlsx) or CSV. Columns are matched by heading, so order does not matter; dropdown values match the sheet (Form Enquiry / Whatsapp / Phone Call / Email / Online Chat Widget; Qualified / Non Qualified; Yes / No / In Progress / Future Prospect). Excel date numbers and day-first text dates (`15/02/2025`) are read; phone numbers Excel turned into `5.29999999E8` are restored. Rows with no name, phone or email (the template's pre-filled rows) are skipped. Importing the same file again does not create duplicates. Max 5,000 rows per file.

Export (.xlsx or CSV, with the list's current filters) has the sheet's 17 columns in the sheet's order and headings, then pipeline status, deal value, UTM tags, click IDs, landing page, referrer and received time. An export can be imported back.

### On a phone

Under 1024px wide the sidebar gives way to a bar of tabs along the bottom (`resources/views/components/app-tabbar.blade.php`): Overview, Leads, Tasks and Reports for a client, with Activity, Team, Account and Log out under **More**, which slides up as a sheet (drag it down, tap outside or press Escape to close). The team gets Dashboards, Users and Activity, with the rest under More. Styles are under "Phone app shell" in `resources/css/app.css`.

Under 768px:

- **Leads** is a list in place of the tracking sheet. A tap opens the lead in a sheet with the tracking sheet's fields; each saves when it changes, through the same `saveCell` call as a cell. Call, WhatsApp and Email buttons use the lead's phone and email. Add lead floats above the tabs. Ticking leads for bulk changes stays on the sheet (tablets and computers).
- Filter rows (`.lp-filters`) and the quick views become strips of chips that scroll sideways; From and To show only with Custom dates.
- A table with class `app-cards` shows each row as a card: the first cell is its title, the last its actions, and the cells between carry their column name in `data-label`. The team's dashboard and user lists use it; other team tables still scroll sideways.

**Add to Home Screen** (Share → Add to Home Screen on an iPhone, the browser menu → Install app on Android) puts the USEO icon on the phone and opens Lead Tracker without the browser's bars. Each client dashboard has its own manifest (`/lead-dashboard/{slug}/app.webmanifest`, `App\Http\Controllers\AppManifestController`), so a client's app opens their dashboard; the team's is `/app.webmanifest`. The pages keep clear of the notch and the home bar (`viewport-fit=cover`, `layouts/partials/app-meta.blade.php`). There is no service worker: the app needs a connection, like the site.

## Code

| Part | Where |
| --- | --- |
| Tables | `database/migrations/2026_12_01_000000_create_lead_dashboard_tables.php` (`lead_dashboards`, `lead_dashboard_users`, `lead_dashboard_leads`, `lead_dashboard_activities`, `lead_dashboard_tasks`, `lead_dashboard_members`, `lead_dashboard_audits`); `0001_01_01_000000` (organizations, team users); roles in `2026_12_01_000100` |
| Models | `app/Models/LeadDashboard*.php` |
| Login guards | `config/auth.php`: `web` for the agency's team (`App\Models\User`, roles from spatie/laravel-permission) and `lead_dashboard` for clients' logins (`App\Models\LeadDashboardUser`). A client login is never a team account |
| Routes | `routes/web.php` (team pages, intake, client pages), `routes/auth.php` (team sign-in, sign-out, password reset), middleware and CSRF exception in `bootstrap/app.php`, intake rate limit in `app/Providers/AppServiceProvider.php` |
| Middleware | `app/Http/Middleware/LeadDashboardAuthenticate.php` (`lead.auth`) |
| Intake, snippet, export | `app/Http/Controllers/LeadDashboard/`, `app/Http/Middleware/LeadIntakeCors.php`, `resources/lead-dashboard/ajax-form.html`, `resources/lead-dashboard/snippet.js` |
| Logic | `app/Services/LeadDashboard/` (intake, import, export, filters, stats, history, notifier, xlsx reader/writer) |
| Client pages | `resources/views/livewire/lead-portal/`, layout `resources/views/layouts/lead-portal.blade.php` (HUMYN theme from `public/css/crm-themes.css`; the sidebar is a drawer on phones). Sign-in uses `layouts/guest` |
| Team pages | `resources/views/livewire/lead-dashboards/` (list, one dashboard, users, activity, account), layout `resources/views/layouts/admin.blade.php`; sign-in and password reset in `resources/views/livewire/pages/auth/` |
| Install | `app/Console/Commands/InstallLeadTracker.php` (`php artisan lead-tracker:install`) |
| Config | `config/lead_dashboards.php` |
| Tests | `tests/Feature/` (`php artisan test`) |

Every client page and Livewire action works out the dashboard from the signed-in login, never from the URL or the browser, and loads leads only through that dashboard.
