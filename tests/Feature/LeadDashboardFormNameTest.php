<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Services\LeadDashboard\LeadDateRange;
use App\Services\LeadDashboard\LeadReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Which form on a landing page sent a lead (docs/lead-dashboards.md): the lead script sends it as _form ("Popup: Get a
 * quote", "Footer"…), the lead keeps it, and the sheet, its filter, the reports and the exports show it.
 */
class LeadDashboardFormNameTest extends TestCase
{
    use RefreshDatabase;

    private LeadDashboard $dashboard;

    private LeadDashboardUser $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutDefer();
        Http::preventStrayRequests();
        Volt::mount([resource_path('views/livewire')]);

        $org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
        $this->dashboard = LeadDashboard::create(['org_id' => $org->id, 'name' => 'Convertly', 'landing_pages' => ['https://offer.convertly.test']]);
        $this->owner = LeadDashboardUser::create(['lead_dashboard_id' => $this->dashboard->id, 'name' => 'Owner', 'username' => 'convertly', 'password' => 'secret-pass-1']);
    }

    private function intake(array $data)
    {
        return $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])
            ->post(route('lead-intake.store', $this->dashboard->intake_token), $data);
    }

    public function test_the_lead_keeps_which_form_sent_it(): void
    {
        $this->intake(['name' => 'Popup Person', 'phone' => '+971501112233', '_form' => "  Popup:   Get a quote "])->assertCreated();
        $this->intake(['name' => 'Footer Person', 'email' => 'footer@example.test', '_form' => 'Footer'])->assertCreated();
        // A webhook or plain form can say it too; very long names are cut
        $this->intake(['name' => 'Hook Person', 'email' => 'hook@example.test', 'form_name' => str_repeat('x', 200)])->assertCreated();
        $this->intake(['name' => 'No Form', 'email' => 'none@example.test'])->assertCreated();

        $forms = LeadDashboardLead::orderBy('id')->pluck('form_name')->all();
        $this->assertSame(['Popup: Get a quote', 'Footer', str_repeat('x', 120), null], $forms);
        // Never kept a second time as an "other answer"
        $this->assertArrayNotHasKey('fields', LeadDashboardLead::where('name', 'Popup Person')->sole()->extra ?? []);
    }

    public function test_lead_source_url_comes_from_the_links_leadsource_tag(): void
    {
        // The script sends the visitor's link (and its ?leadsource=, kept for 90 days); either one fills the column
        $link = 'https://humyn.ae/lp/crm-development/?leadsource=ChatGPT-Ads-CRM-Dev&oppref=preview_mock';
        $this->intake(['name' => 'From the link', 'email' => 'link@example.test', 'landing_page_url' => $link])->assertCreated();
        $this->intake(['name' => 'Came back later', 'email' => 'later@example.test', 'leadsource' => 'ChatGPT-Ads-CRM-Dev', 'landing_page_url' => 'https://humyn.ae/lp/crm-development/'])->assertCreated();
        $this->assertSame(['From the link' => 'ChatGPT-Ads-CRM-Dev', 'Came back later' => 'ChatGPT-Ads-CRM-Dev'], LeadDashboardLead::pluck('url_lead_source', 'name')->all());
        $this->assertNull(LeadDashboardLead::where('name', 'From the link')->sole()->extra['fields']['oppref'] ?? null, 'other link tags are not form answers');

        // "Send test lead" fills it too: the first landing page's own tag, else Lead-Tracker-Test
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $admin = \App\Models\User::create(['name' => 'Olivia', 'email' => 'olivia@example.test', 'email_verified_at' => now(), 'password' => bcrypt('x'), 'org_id' => $this->dashboard->org_id]);
        $admin->assignRole('Admin');
        $this->actingAs($admin);
        $this->dashboard->update(['landing_pages' => [$link]]);
        Volt::test('lead-dashboards.show', ['leadDashboard' => $this->dashboard->id])->call('sendTestLead');
        $test = LeadDashboardLead::where('name', 'like', 'Test Lead%')->sole();
        $this->assertSame(['ChatGPT-Ads-CRM-Dev', 'Test lead from Lead Tracker'], [$test->url_lead_source, $test->form_name]);

        $this->dashboard->update(['landing_pages' => ['https://humyn.ae/lp/seo/']]);
        $this->travel(1)->hours();
        Volt::test('lead-dashboards.show', ['leadDashboard' => $this->dashboard->id])->call('sendTestLead');
        $this->assertSame('Lead-Tracker-Test', LeadDashboardLead::where('name', 'like', 'Test Lead%')->latest('id')->first()->url_lead_source);
    }

    public function test_imported_sheets_put_addresses_in_lead_source_url_and_tags_in_lead_source_channel(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'leads') . '.csv';
        file_put_contents($path, implode("\n", [
            'Date,Name,Phone,Lead Source (URL),Lead Source Channel',
            '01/11/2026,Web Lead,+971501110001,https://humyn.ae/lp/crm-development/?leadsource=ChatGPT-Ads-CRM-Dev,',
            '02/11/2026,Both Given,+971501110002,https://humyn.ae/lp/seo/,Google-Ads',
        ]));
        \App\Services\LeadDashboard\LeadImporter::import($this->dashboard, $path, 'new.csv');
        // An older sheet, where "Lead Source (URL)" held the tag
        file_put_contents($path, "Date,Name,Phone,Lead Source (URL)\n03/11/2026,Old Sheet,+971501110003,ChatGPT-Ads\n");
        \App\Services\LeadDashboard\LeadImporter::import($this->dashboard, $path, 'old.csv');
        @unlink($path);

        $rows = LeadDashboardLead::orderBy('id')->get(['name', 'landing_page_url', 'url_lead_source'])->map(fn ($l) => [$l->name, $l->landing_page_url, $l->url_lead_source])->all();
        $this->assertSame([
            ['Web Lead', 'https://humyn.ae/lp/crm-development/?leadsource=ChatGPT-Ads-CRM-Dev', 'ChatGPT-Ads-CRM-Dev'],
            ['Both Given', 'https://humyn.ae/lp/seo/', 'Google-Ads'],
            ['Old Sheet', null, 'ChatGPT-Ads'],
        ], $rows);
    }

    public function test_the_script_works_out_the_form_and_sends_it(): void
    {
        $this->get($this->dashboard->snippetUrl())->assertOk()
            ->assertSee('function formLabel(form)', false)
            ->assertSee("data._form = formLabel(form)", false)
            ->assertSee("fd.set('_form', formLabel(form))", false);
    }

    public function test_check_a_landing_page_shows_what_each_forms_leads_are_marked_as(): void
    {
        $this->dashboard->update(['field_map' => [
            ['field' => 'form_fields[name]', 'as' => 'name'], ['field' => 'form_fields[phone]', 'as' => 'phone'],
            ['field' => 'your-name', 'as' => 'name'], ['field' => 'your-phone', 'as' => 'phone'],
        ]]);
        $html = '<html><body><header><form role="search"><input name="q"></form></header>'
            . '<main><form name="New Form"><input name="your-name"><input name="your-phone"></form>'
            . '<form name="New Form"><input name="your-name"><input name="your-phone"><input name="extra"></form>'
            . '<form><input name="your-name"><input name="your-phone"><textarea name="note"></textarea></form></main>'
            . '<div class="elementor-popup-modal"><div><form name="Get a quote"><input name="form_fields[name]"><input name="form_fields[phone]"></form></div></div>'
            . '<footer><form data-lead-form="Footer form"><input name="your-name"><input name="your-phone"><input name="city"></form></footer>'
            . '<div class="site-footer"><form><input name="your-name"><input name="your-phone"><input name="area"></form></div></body></html>';

        $forms = \App\Services\LeadDashboard\LandingPageChecker::inspect($this->dashboard, $html)['forms'];
        // The search box is not a lead form, so the lead forms are numbered without it
        $this->assertSame(['Header', 'New Form 1', 'New Form 2', 'Form 3', 'Popup: Get a quote', 'Footer: Footer form', 'Footer'], array_column($forms, 'label'));
    }

    public function test_use_these_fields_adds_each_forms_fields_to_the_list(): void
    {
        // Like humyn.ae: a form in the page and one in a popup, sharing name / email / phone; nothing saved yet
        $html = '<html><body><section><div class="lead-form"><form novalidate><input name="full_name"><input name="email" type="email"><input name="phone" type="tel">'
            . '<input name="company"><select name="need"><option>CRM</option></select><textarea name="details"></textarea></form></div></section>'
            . '<div class="modal" role="dialog" aria-modal="true"><form novalidate><input name="full_name"><input name="email" type="email"><input name="phone" type="tel">'
            . '<select name="current_setup"><option>None</option></select></form></div></body></html>';
        \App\Services\LeadDashboard\LandingPageChecker::$resolver = fn () => ['93.184.216.34'];
        Http::fake(['https://lp.humyn.test/*' => Http::response($html, 200, ['Content-Type' => 'text/html'])]);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $admin = \App\Models\User::create(['name' => 'Olivia', 'email' => 'olivia@example.test', 'email_verified_at' => now(), 'password' => bcrypt('x'), 'org_id' => $this->dashboard->org_id]);
        $admin->assignRole('Admin');
        $this->actingAs($admin);

        $this->dashboard->update(['landing_pages' => ['https://lp.humyn.test/crm']]);
        $component = Volt::test('lead-dashboards.show', ['leadDashboard' => $this->dashboard->id])
            ->assertSee('https://lp.humyn.test/crm')->assertSee('Not checked')
            ->call('checkPage', 0);
        $this->assertSame(['Form 1', 'Popup'], array_column($component->get('checks')[0]['forms'], 'label'));
        $component->assertSee('2 forms</strong> found are not in the field list yet', false);

        // The page's form first: its fields replace the untouched example list. The popup shares name / email / phone,
        // so its leads come through, but its own question is not in the list yet
        $component->call('useCheckedFields', 0, 1)->assertSee('Added 6 fields to the list (in place of the example)')
            ->assertSee('Its leads come here, but 1 field is not in the list')
            ->assertSee('1 form</strong> has fields not in the list', false);

        // "Add the fields of every form" adds what is missing, each name once
        $component->call('useAllCheckedFields')->assertSee('Added 1 field to the list.');
        $this->assertSame(['full_name', 'email', 'phone', 'company', 'need', 'details', 'current_setup'], array_column($component->get('fields'), 'field'));
        $component->assertSee('Every form found is in the field list.')->assertSee('On: Form 1, Popup')->assertSee('On: Popup');
        $component->call('useCheckedFields', 0, 2)->assertSee('Those fields are already in the list.');

        $component->call('saveFields')->assertHasNoErrors();
        $this->assertCount(7, $this->dashboard->fresh()->field_map);
    }

    public function test_the_sheet_shows_and_filters_by_form_and_reports_count_them(): void
    {
        $make = fn (string $name, ?string $form) => LeadDashboardLead::create(['lead_dashboard_id' => $this->dashboard->id, 'lead_date' => today(), 'origin' => 'form', 'name' => $name, 'phone' => '+97150' . random_int(1000000, 9999999), 'form_name' => $form]);
        $popup = $make('Popup Person', 'Popup: Get a quote');
        $make('Popup Two', 'Popup: Get a quote');
        $make('Footer Person', 'Footer');
        $make('Typed In', null);

        $this->actingAs($this->owner, 'lead_dashboard');
        Volt::test('lead-portal.leads.index', ['slug' => $this->dashboard->slug])
            ->set('formname', 'Footer')
            ->assertSee('Footer Person')->assertDontSee('Popup Person')->assertDontSee('Typed In')
            ->set('formname', 'none')
            ->assertSee('Typed In')->assertDontSee('Footer Person')
            ->set('formname', '')
            ->call('showVisitor', $popup->id)
            ->assertSeeInOrder(['Visitor details', 'Form', 'Popup: Get a quote']);

        $report = LeadReport::build($this->dashboard->id, ...LeadDateRange::preset('7'));
        $this->assertSame(['Footer' => 1, 'Not known' => 1, 'Popup: Get a quote' => 2], $report['breakdowns']['form']->pluck('total', 'label')->sortKeys()->all());
        $this->get(route('lead-portal.reports', $this->dashboard->slug))->assertOk()->assertSee('By Form');

        // The spreadsheet export has a Form column
        $this->assertContains('Form', \App\Services\LeadDashboard\LeadExporter::headers());
    }
}
