<?php

namespace Tests\Feature;

use App\Models\LeadDashboard;
use App\Models\LeadDashboardAudit;
use App\Models\LeadDashboardUser;
use App\Models\Organization;
use App\Models\User;
use App\Support\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * What the CRM had around the lead dashboards and Lead Tracker now has too: a team member's photo and deleting their
 * own account (Account page), the agency's name, logo, icon and privacy policy link (Branding page), the route that
 * serves those pictures, and the file routes that are switched off because nothing uses them.
 */
class LeadTrackerProfileAndBrandingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $member;

    private LeadDashboard $dashboard;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Volt::mount([resource_path('views/livewire')]);
        config(['branding.agency' => 'Lead Tracker Agency', 'branding.logo' => null, 'branding.privacy_url' => null]);

        $this->org = Organization::create(['name' => 'Brande', 'slug' => 'brande']);
        $this->admin = $this->person('Maya Manager', 'Lead Dashboard Manager');
        $this->member = $this->person('Rami Member', 'Lead Dashboard Member');
        $this->dashboard = LeadDashboard::create(['org_id' => $this->org->id, 'name' => 'Al Noor Clinic', 'created_by' => $this->member->id]);
        $this->dashboard->members()->attach($this->member->id);
        LeadDashboardUser::create(['lead_dashboard_id' => $this->dashboard->id, 'name' => 'Dr Noor', 'username' => 'alnoor', 'role' => 'owner', 'password' => 'secret-pass-1']);
    }

    private function person(string $name, string $role, ?Organization $org = null): User
    {
        $user = User::create(['name' => $name, 'email' => strtolower(strtok($name, ' ')) . '@brande.test', 'password' => 'secret-pass', 'org_id' => ($org ?? $this->org)->id]);
        $user->assignRole($role);

        return $user;
    }

    // ---------------------------------------------------------------- files

    public function test_the_unused_file_routes_are_off(): void
    {
        $this->assertFalse(Route::has('storage.local'), 'no storage/{path} route for the private disk');
        $this->assertFalse(config('filesystems.disks.local.serve'));

        Storage::disk('local')->put('imports/leads.csv', 'name,phone');
        try {
            $this->get('/storage/imports/leads.csv')->assertNotFound();
            $this->put('/storage/imports/leads.csv', ['x' => 1])->assertNotFound();
        } finally {
            Storage::disk('local')->delete('imports/leads.csv');
        }
    }

    public function test_only_uploaded_pictures_are_served(): void
    {
        $disk = Storage::disk('public');
        $disk->put('avatars/photo.png', UploadedFile::fake()->image('photo.png', 40, 40)->getContent());
        $disk->put('branding/logo.jpg', UploadedFile::fake()->image('logo.jpg', 40, 40)->getContent());
        $disk->put('branding/notes.txt', 'not a picture');
        $disk->put('branding/page.html', '<script>alert(1)</script>');
        $disk->put('branding/drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $disk->put('exports/leads.png', 'elsewhere');

        // No sign-in needed: the sign-in pages show the logo
        $this->get('/media/avatars/photo.png')->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/media/branding/logo.jpg')->assertOk();

        foreach (['branding/notes.txt', 'branding/page.html', 'branding/drawing.svg', 'exports/leads.png', 'avatars/missing.png', 'avatars/sub/photo.png', 'avatars/..%2F..%2F.env', 'branding/../../.env'] as $path) {
            $this->get('/media/' . $path)->assertNotFound();
        }

        $this->assertNull(Branding::mediaUrl('avatars/missing.png'));
        $this->assertNull(Branding::mediaUrl('https://elsewhere.example/a.png'));
        $this->assertNull(Branding::mediaUrl('../.env'));
        $this->assertSame(route('media', ['path' => 'avatars/photo.png']), Branding::mediaUrl('avatars/photo.png'));
    }

    // ---------------------------------------------------------------- branding

    public function test_an_admin_sets_the_name_logo_icon_and_privacy_link_clients_see(): void
    {
        $signIn = route('lead-portal.login', $this->dashboard->slug);
        $this->get($signIn)->assertOk()->assertSee('Lead Tracker Agency')->assertSee('favicon.ico');
        $this->get(route('password.request'))->assertOk()->assertDontSee('Privacy Policy');

        $this->actingAs($this->admin);
        $this->get(route('lead-dashboards.branding'))->assertOk()->assertSee('Agency name')->assertSee('Privacy policy link');
        $this->get(route('lead-dashboards.index'))->assertSee(route('lead-dashboards.branding'), false);

        Volt::test('lead-dashboards.branding')
            ->set('brandName', '  Brande Digital  ')->set('privacyUrl', 'https://brande.example/privacy')
            ->set('logo', UploadedFile::fake()->image('logo.png', 240, 80))
            ->set('favicon', UploadedFile::fake()->image('icon.png', 32, 32))
            ->call('save')->assertHasNoErrors()->assertDispatched('toast');

        $org = $this->org->fresh();
        $this->assertSame(['Brande Digital', 'https://brande.example/privacy'], [$org->brand_name, $org->privacy_url]);
        $this->assertStringStartsWith('branding/', $org->logo_path);
        $this->assertStringStartsWith('branding/', $org->favicon_path);
        Storage::disk('public')->assertExists([$org->logo_path, $org->favicon_path]);
        $this->assertTrue(LeadDashboardAudit::where('user_id', $this->admin->id)->where('description', 'like', 'Changed the branding%')->exists());

        // The team's pages carry the icon
        $this->get(route('lead-dashboards.index'))->assertSee(route('media', ['path' => $org->favicon_path]), false);

        // Clients see it on their sign-in page, signed out
        auth('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->get($signIn)->assertOk()->assertSee('Brande Digital')->assertDontSee('Lead Tracker Agency')
            ->assertSee(route('media', ['path' => $org->logo_path]), false)
            ->assertSee(route('media', ['path' => $org->favicon_path]), false);
        $this->get(route('media', ['path' => $org->logo_path]))->assertOk();

        // The privacy policy link is under the password reset forms, as in the CRM; the team sign-in never had it
        $this->get(route('password.request'))->assertOk()->assertSee('Privacy Policy')->assertSee('https://brande.example/privacy', false);
        $this->get(route('password.reset', ['token' => 'abc', 'email' => 'maya@brande.test']))->assertOk()->assertSee('https://brande.example/privacy', false);
        $this->get(route('lead-dashboards.login'))->assertOk()->assertDontSee('Privacy Policy');
    }

    public function test_branding_refuses_what_is_not_a_picture_or_a_link_and_replaces_and_removes_files(): void
    {
        $this->actingAs($this->admin);
        $page = fn () => Volt::test('lead-dashboards.branding');

        $page()->set('privacyUrl', 'javascript:alert(1)')->call('save')->assertHasErrors('privacyUrl');
        $page()->set('privacyUrl', 'brande.example/privacy')->call('save')->assertHasErrors('privacyUrl');
        $page()->set('logo', UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))->call('save')->assertHasErrors('logo');
        $page()->set('logo', UploadedFile::fake()->create('logo.pdf', 20, 'application/pdf'))->call('save')->assertHasErrors('logo');
        $page()->set('logo', UploadedFile::fake()->image('big.png')->size(1500))->call('save')->assertHasErrors('logo');
        $page()->set('favicon', UploadedFile::fake()->create('icon.exe', 20, 'application/x-msdownload'))->call('save')->assertHasErrors('favicon');
        $this->assertNull($this->org->fresh()->logo_path);
        $this->assertSame([], Storage::disk('public')->allFiles('branding'));

        $page()->set('logo', UploadedFile::fake()->image('first.png', 100, 40))->call('save')->assertHasNoErrors();
        $first = $this->org->fresh()->logo_path;
        $page()->set('logo', UploadedFile::fake()->image('second.jpg', 100, 40))->set('favicon', UploadedFile::fake()->create('favicon.ico', 4, 'image/x-icon'))->call('save')->assertHasNoErrors();
        $second = $this->org->fresh()->logo_path;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
        $this->assertStringEndsWith('.ico', $this->org->fresh()->favicon_path);

        // Saving again without choosing a file keeps the logo
        $page()->set('brandName', 'Brande')->call('save')->assertHasNoErrors();
        $this->assertSame($second, $this->org->fresh()->logo_path);

        $page()->call('remove', 'logo');
        $this->assertNull($this->org->fresh()->logo_path);
        Storage::disk('public')->assertMissing($second);
        $this->assertNotNull($this->org->fresh()->favicon_path, 'only the logo');
        $page()->call('remove', 'favicon');
        $this->assertSame([], Storage::disk('public')->allFiles('branding'));
        $page()->call('remove', 'password')->assertNotFound();

        // An empty name goes back to the one from .env
        $page()->set('brandName', '')->set('privacyUrl', '')->call('save')->assertHasNoErrors();
        $this->assertSame([null, null], [$this->org->fresh()->brand_name, $this->org->fresh()->privacy_url]);
        Branding::forget();
        $this->assertSame('Lead Tracker Agency', Branding::title());
    }

    public function test_branding_is_for_admins_and_stays_with_its_organization(): void
    {
        $this->get(route('lead-dashboards.branding'))->assertRedirect(route('lead-dashboards.login'));

        $this->actingAs($this->member);
        $this->get(route('lead-dashboards.branding'))->assertForbidden();
        $this->get(route('lead-dashboards.index'))->assertOk()->assertDontSee(route('lead-dashboards.branding'), false);
        Volt::test('lead-dashboards.branding')->assertForbidden();

        auth('web')->logout();
        $this->app['auth']->forgetGuards();

        // Another organization's clients see their own agency's name
        $other = Organization::create(['name' => 'Other Agency', 'slug' => 'other', 'brand_name' => 'Other Agency Media']);
        $theirs = LeadDashboard::create(['org_id' => $other->id, 'name' => 'Their Client']);
        $this->org->update(['brand_name' => 'Brande Digital']);
        $this->get(route('lead-portal.login', $theirs->slug))->assertOk()->assertSee('Other Agency Media')->assertDontSee('Brande Digital');
        $this->get(route('lead-portal.login', $this->dashboard->slug))->assertOk()->assertSee('Brande Digital')->assertDontSee('Other Agency Media');

        $otherAdmin = $this->person('Omar Other', 'Lead Dashboard Manager', $other);
        $this->actingAs($otherAdmin);
        Volt::test('lead-dashboards.branding')->assertSet('brandName', 'Other Agency Media')->set('brandName', 'Other Renamed')->call('save');
        $this->assertSame(['Other Renamed', 'Brande Digital'], [$other->fresh()->brand_name, $this->org->fresh()->brand_name]);
    }

    public function test_the_privacy_link_can_come_from_env(): void
    {
        config(['branding.privacy_url' => 'https://agency.example/privacy']);
        $this->get(route('password.request'))->assertOk()->assertSee('https://agency.example/privacy', false);

        // What an admin saved wins; a value that is not a web link shows nothing
        $this->org->update(['privacy_url' => 'https://brande.example/privacy']);
        $this->get(route('password.request'))->assertSee('https://brande.example/privacy', false)->assertDontSee('agency.example', false);
        $this->org->update(['privacy_url' => null]);
        config(['branding.privacy_url' => 'javascript:alert(1)']);
        $this->get(route('password.request'))->assertOk()->assertDontSee('Privacy Policy');
    }

    // ---------------------------------------------------------------- the Account page

    public function test_a_team_member_adds_replaces_and_removes_their_photo(): void
    {
        $this->actingAs($this->member);
        $this->get(route('profile'))->assertOk()->assertSee('Photo')->assertSee('Delete account');

        Volt::test('lead-dashboards.account')->set('photo', UploadedFile::fake()->image('me.jpg', 300, 300))->call('saveProfile')->assertHasNoErrors();
        $first = $this->member->fresh()->avatar;
        $this->assertStringStartsWith('avatars/', $first);
        Storage::disk('public')->assertExists($first);
        // In the header of every team page
        $this->get(route('lead-dashboards.index'))->assertOk()->assertSee(route('media', ['path' => $first]), false);
        $this->get(route('media', ['path' => $first]))->assertOk();

        Volt::test('lead-dashboards.account')->set('photo', UploadedFile::fake()->image('me2.png', 300, 300))->call('saveProfile')->assertHasNoErrors();
        $second = $this->member->fresh()->avatar;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);

        // Saving the name alone keeps the photo
        Volt::test('lead-dashboards.account')->set('name', 'Rami M')->call('saveProfile')->assertHasNoErrors();
        $this->assertSame(['Rami M', $second], [$this->member->fresh()->name, $this->member->fresh()->avatar]);

        // Not a picture, a drawing that can carry a script, or too big
        Volt::test('lead-dashboards.account')->set('photo', UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf'))->call('saveProfile')->assertHasErrors('photo');
        Volt::test('lead-dashboards.account')->set('photo', UploadedFile::fake()->createWithContent('me.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'))->call('saveProfile')->assertHasErrors('photo');
        Volt::test('lead-dashboards.account')->set('photo', UploadedFile::fake()->image('huge.jpg')->size(1100))->call('saveProfile')->assertHasErrors('photo');
        $this->assertSame($second, $this->member->fresh()->avatar);

        Volt::test('lead-dashboards.account')->call('removePhoto')->assertDispatched('toast');
        $this->assertNull($this->member->fresh()->avatar);
        $this->assertSame([], Storage::disk('public')->allFiles('avatars'));
        $this->get(route('lead-dashboards.index'))->assertOk()->assertDontSee('/media/avatars', false);
    }

    public function test_a_team_member_deletes_their_own_account_with_their_password(): void
    {
        Storage::disk('public')->put('avatars/rami.png', 'x');
        $this->member->forceFill(['avatar' => 'avatars/rami.png'])->save();
        $this->actingAs($this->member);

        Volt::test('lead-dashboards.account')->set('showDelete', true)->call('deleteAccount')->assertHasErrors('deletePassword');
        Volt::test('lead-dashboards.account')->set('deletePassword', 'wrong-pass')->call('deleteAccount')->assertHasErrors('deletePassword')->assertNoRedirect();
        $this->assertNotNull($this->member->fresh());

        Volt::test('lead-dashboards.account')->set('deletePassword', 'secret-pass')->call('deleteAccount')->assertHasNoErrors()->assertRedirect(route('lead-dashboards.login'));

        $this->assertNull(User::find($this->member->id));
        $this->assertFalse(auth('web')->check());
        Storage::disk('public')->assertMissing('avatars/rami.png');
        $this->assertSame(0, \DB::table('model_has_roles')->where('model_id', $this->member->id)->where('model_type', User::class)->count());
        $this->assertSame(0, \DB::table('lead_dashboard_members')->where('user_id', $this->member->id)->count());

        // The client dashboard stays, and the log keeps who it was
        $this->assertNotNull($this->dashboard->fresh());
        $this->assertNull($this->dashboard->fresh()->created_by);
        $this->assertSame(1, $this->dashboard->users()->count());
        $entry = LeadDashboardAudit::where('description', 'like', 'Deleted their own account%')->sole();
        $this->assertSame([null, 'Rami Member'], [$entry->user_id, $entry->user_name]);

        // They cannot sign in again
        $this->app['auth']->forgetGuards();
        $this->post(route('lead-dashboards.login.post'), ['email' => 'rami@brande.test', 'password' => 'secret-pass'])->assertSessionHasErrors();
        $this->assertGuest('web');
    }

    public function test_the_only_admin_cannot_delete_their_account(): void
    {
        $this->actingAs($this->admin);
        $this->get(route('profile'))->assertOk()->assertSee('You are the only admin')->assertDontSee('Delete my account');
        Volt::test('lead-dashboards.account')->set('deletePassword', 'secret-pass')->call('deleteAccount')->assertHasErrors('deletePassword')->assertNoRedirect();
        $this->assertNotNull($this->admin->fresh());

        // With a second admin (here the CRM's Head of Client Service) they can
        $this->person('Hana Head', 'Head of Client Service');
        $this->get(route('profile'))->assertOk()->assertSee('Delete my account')->assertDontSee('You are the only admin');
        Volt::test('lead-dashboards.account')->set('deletePassword', 'secret-pass')->call('deleteAccount')->assertRedirect(route('lead-dashboards.login'));
        $this->assertNull(User::find($this->admin->id));

        // An admin of another organization does not count as "someone else"
        $other = Organization::create(['name' => 'Other Agency', 'slug' => 'other']);
        $lone = $this->person('Lena Lone', 'Lead Dashboard Manager', $other);
        $this->app['auth']->forgetGuards();
        $this->actingAs($lone);
        Volt::test('lead-dashboards.account')->set('deletePassword', 'secret-pass')->call('deleteAccount')->assertHasErrors('deletePassword');
        $this->assertNotNull($lone->fresh());
    }
}
