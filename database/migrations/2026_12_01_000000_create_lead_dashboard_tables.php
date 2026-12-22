<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client Lead Dashboards (docs/lead-dashboards.md): a lead-tracking dashboard the agency creates for a client, fed by
 * the client's landing pages. It replaces the "Leads Tracking Sheet" Excel template.
 *
 * One migration with the schema the CRM reached after its eleven lead dashboard migrations (2026_11_12 to 2026_11_25),
 * column for column, so rows exported from the CRM load without changes (docs/EXTRACTION.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_dashboards', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('org_id')->nullable()->index();
            // The CRM client this dashboard belonged to. Kept for imported rows; nothing here reads it.
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('name');
            $table->string('slug')->unique();
            // Secret in the landing page intake URL
            $table->string('intake_token', 64)->unique();
            $table->json('landing_pages')->nullable();
            // Which fields of the landing page's own form the script sends: [{"field": "your-name", "as": "name"}, …]
            $table->json('field_map')->nullable();
            // Optional CSS selector: only these forms on the page
            $table->string('form_selector')->nullable();
            // Only accept leads whose Origin/Referer is one of the landing page domains
            $table->boolean('restrict_to_landing_pages')->default(false);
            // Extra people emailed about each new lead (the client's sales team)
            $table->json('notify_emails')->nullable();
            $table->string('currency', 3)->default('AED');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_lead_at')->nullable();
            $table->timestamps();
        });

        // A client's logins to one dashboard. Usernames are unique within a dashboard (each has its own sign-in page).
        Schema::create('lead_dashboard_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_dashboard_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('username')->index();
            $table->string('email')->nullable();
            // owner, head_of_sales, qualifier, sales_manager
            $table->string('role', 32)->default('owner');
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('email_new_leads')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamps();

            $table->unique(['lead_dashboard_id', 'username']);
        });

        Schema::create('lead_dashboard_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_dashboard_id')->constrained()->cascadeOnDelete();

            // The sheet's columns, in order
            $table->date('lead_date')->nullable();                  // Date
            $table->string('name')->nullable();                     // Name
            $table->string('phone', 64)->nullable();                // Phone
            $table->string('email')->nullable();                    // Email ID
            $table->string('lead_source', 64)->nullable();          // Lead Source
            $table->string('url_lead_source', 100)->nullable();     // Lead Source Channel: the link's ?leadsource= tag
            $table->string('service_interest')->nullable();         // Interested in (Service Type)
            $table->text('comments')->nullable();                   // Any Other Comments
            $table->string('assigned_to')->nullable();              // Assigned To (Sales Person)
            // The team member who owns the lead (sales managers only see their own)
            $table->foreignId('owner_id')->nullable()->constrained('lead_dashboard_users')->nullOnDelete();
            $table->string('quality', 32)->nullable();              // Leads Quality (MQL)
            $table->string('sql_status', 32)->nullable();           // SQL
            $table->text('sales_comments')->nullable();             // Status or Comments from Sales
            $table->string('converted', 32)->nullable();            // Converted (Yes No)
            $table->string('followup_required', 32)->nullable();    // Followup Required
            $table->date('followup1_date')->nullable();             // 1st Followup Date
            $table->string('followup1_status')->nullable();         // Status
            $table->date('followup2_date')->nullable();             // 2nd Followup Date
            $table->string('followup2_status')->nullable();         // Status

            // Tracking-system fields
            $table->string('status', 32)->default('new')->index();  // new, contacted, qualified, won, lost
            $table->decimal('deal_value', 14, 2)->nullable();
            $table->string('origin', 16)->default('form');          // form, import, manual
            $table->string('channel', 40)->nullable();              // Google Ads, Organic search, Direct…

            // Attribution
            $table->string('utm_source')->nullable();
            $table->string('utm_medium')->nullable();
            $table->string('utm_campaign')->nullable();
            $table->string('utm_term')->nullable();
            $table->string('utm_content')->nullable();
            $table->string('gclid')->nullable();
            $table->string('fbclid')->nullable();
            $table->string('landing_page_url', 500)->nullable();
            $table->string('form_name', 120)->nullable();           // Which form on the page sent it
            $table->string('referrer', 500)->nullable();
            $table->json('extra')->nullable();                      // Other form fields, click IDs, visitor journey
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('dedupe_hash', 64)->nullable();
            $table->timestamp('first_viewed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Explicit short names: MySQL allows 64 characters
            $table->index(['lead_dashboard_id', 'lead_date'], 'ld_leads_date_index');
            $table->index(['lead_dashboard_id', 'dedupe_hash'], 'ld_leads_dedupe_index');
            $table->index(['lead_dashboard_id', 'channel'], 'ld_leads_channel_index');
            $table->index(['lead_dashboard_id', 'url_lead_source'], 'ld_leads_url_source_index');
            $table->index(['lead_dashboard_id', 'form_name'], 'ld_leads_form_index');
            $table->index(['lead_dashboard_id', 'owner_id'], 'ld_leads_owner_index');
        });

        // History of a dashboard: lead received, fields changed (old → new), notes, imports
        Schema::create('lead_dashboard_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_dashboard_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('lead_dashboard_leads')->cascadeOnDelete();
            $table->string('actor_type', 16)->default('system');   // client, staff, system
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('type', 32);                             // created, updated, note, imported, deleted
            $table->text('description')->nullable();
            $table->json('changes')->nullable();
            $table->timestamps();

            $table->index(['lead_id', 'created_at'], 'ld_activities_lead_index');
            $table->index(['lead_dashboard_id', 'created_at'], 'ld_activities_dashboard_index');
        });

        // The client team's to-dos (call, WhatsApp, email, meeting, to-do), usually on a lead
        Schema::create('lead_dashboard_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_dashboard_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('lead_dashboard_leads')->cascadeOnDelete();
            $table->string('title');
            $table->string('type', 20)->default('call');        // todo, call, email, whatsapp, meeting
            $table->string('priority', 10)->default('medium');  // low, medium, high
            $table->text('notes')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->foreignId('assigned_user_id')->nullable()->constrained('lead_dashboard_users')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('lead_dashboard_users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by_user_id')->nullable()->constrained('lead_dashboard_users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lead_dashboard_id', 'assigned_user_id', 'completed_at'], 'ld_tasks_assignee_index');
            $table->index(['lead_dashboard_id', 'completed_at', 'due_at'], 'ld_tasks_due_index');
        });

        // Which client dashboards each Member (an RM) looks after; Admins see every dashboard
        Schema::create('lead_dashboard_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_dashboard_id')->constrained('lead_dashboards')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['lead_dashboard_id', 'user_id']);
            $table->index('user_id');
        });

        // Everything the team does (Lead Dashboards → Activity). Kept when a dashboard or a person is deleted.
        Schema::create('lead_dashboard_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('org_id')->nullable()->index();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name')->nullable();
            $table->string('user_role', 16)->nullable();       // admin, member
            $table->foreignId('lead_dashboard_id')->nullable()->constrained('lead_dashboards')->nullOnDelete();
            $table->string('dashboard_name')->nullable();
            $table->string('action', 40);                       // signed_in, opened, created, updated, deleted, exported, users…
            $table->text('description')->nullable();
            $table->boolean('in_client_dashboard')->default(false);
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['org_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_dashboard_audits');
        Schema::dropIfExists('lead_dashboard_members');
        Schema::dropIfExists('lead_dashboard_tasks');
        Schema::dropIfExists('lead_dashboard_activities');
        Schema::dropIfExists('lead_dashboard_leads');
        Schema::dropIfExists('lead_dashboard_users');
        Schema::dropIfExists('lead_dashboards');
    }
};
