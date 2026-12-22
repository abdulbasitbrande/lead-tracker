<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardLead;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Services\LeadDashboard\LeadVisitor;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * "Pages they opened" on a lead (docs/lead-dashboards.md): in order, one line per page opened, the same page opened
 * straight after again (or as /index.html) on one line with each time, a page opened again later marked as such.
 */
class LeadDashboardVisitorJourneyTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeat_visits_are_marked_and_index_html_is_the_same_page(): void
    {
        $this->withoutDefer();
        Volt::mount([resource_path('views/livewire')]);
        $org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
        $dashboard = LeadDashboard::create(['org_id' => $org->id, 'name' => 'Convertly', 'landing_pages' => ['https://convertly.ae/lp/seo-agency-in-dubai/']]);
        $login = LeadDashboardUser::create(['lead_dashboard_id' => $dashboard->id, 'name' => 'Owner', 'username' => 'convertly', 'password' => 'secret-pass-1']);

        // Like the visitor in the screenshot: Google Ads page, then the SEO page three times (once as index.html),
        // back to Google Ads, and the form sent on the SEO page
        $at = fn (string $time) => Carbon::parse($time, 'Asia/Dubai')->toIso8601String();
        $ads = 'https://convertly.ae/lp/google-ads-agency-in-dubai/';
        $seo = 'https://convertly.ae/lp/seo-agency-in-dubai/';
        $lead = LeadDashboardLead::create(['lead_dashboard_id' => $dashboard->id, 'lead_date' => today(), 'origin' => 'form', 'name' => 'Rana', 'phone' => '+971501112233',
            'landing_page_url' => $seo, 'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15',
            'extra' => ['visit' => ['visits' => 3, 'pages' => [
                ['url' => $ads, 'title' => 'Google Ads | Convertly', 'at' => $at('2026-11-18 10:43')],
                ['url' => $seo, 'title' => 'SEO | Convertly', 'at' => $at('2026-11-19 08:54')],
                ['url' => $seo . 'index.html', 'title' => 'SEO | Convertly', 'at' => $at('2026-11-19 09:05')],
                ['url' => 'https://www.convertly.ae/lp/seo-agency-in-dubai', 'title' => 'SEO | Convertly', 'at' => $at('2026-11-19 10:39')],
                ['url' => $ads, 'title' => 'Google Ads | Convertly', 'at' => $at('2026-11-19 15:00')],
                ['url' => $seo, 'title' => 'SEO | Convertly', 'at' => $at('2026-11-19 15:20')],
            ]]]]);

        $v = LeadVisitor::describe($lead);
        $this->assertSame([[$ads, 1, 1], [$seo, 1, 3], [$ads, 2, 1], [$seo, 4, 1]], $v['pages']->map(fn ($p) => [$p['url'], $p['nth'], count($p['times'])])->all());
        $this->assertSame([6, 2, 2], [$v['views'], $v['unique_pages'], $v['days']]);
        $this->assertSame('Desktop · 2 pages', LeadVisitor::summary($lead));
        $this->assertSame('https://convertly.ae/lp/seo/?x=1', LeadVisitor::withoutIndexFile('https://convertly.ae/lp/seo/index.html?x=1'));

        $this->actingAs($login, 'lead_dashboard');
        Volt::test('lead-portal.leads.index', ['slug' => $dashboard->slug])->call('showVisitor', $lead->id)
            ->assertSee('6 page views of 2 pages, over 2 days.')->assertSee('A page opened again shows again.')
            ->assertSeeInOrder(['Google Ads | Convertly', 'SEO | Convertly', '3 times', '19 Nov, 8:54 am', '10:39 am', 'Google Ads | Convertly', 'Opened again', '2nd time', 'SEO | Convertly', 'Opened again', '4th time', 'Form sent here'])
            ->assertDontSee('index.html');

        // The script keeps /index.html as the page's own address
        $this->get($dashboard->snippetUrl())->assertOk()->assertSee("location.pathname.replace(/\\/index\\.(html?|php)$/i, '/')", false);
    }
}
