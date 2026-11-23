<?php

use App\Models\SitemapRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Rushing\PermissionCascade\Contracts\AccessGrant;
use Splicewire\Beam\Accounts\Enums\Role;
use Splicewire\Beam\Accounts\Models\Membership;
use Splicewire\Beam\Accounts\Models\Team;
use Splicewire\Beam\Accounts\Sharing\AccessGrants;
use Splicewire\Beam\Ux\Models\BeamUxEntry;
use Tests\Fixtures\HostContext\HostContextFlows;
use Tests\Fixtures\HostContext\HostContextProvider;
use Tests\TestCase;

use function Splicewire\Beam\Testing\flow;

/*
 * frame-foundation 92, box 3's browser half: a host's own record-grain context, drawn. One resource binds its widget
 * in `card` and draws it; the other is unbound there and draws its `list-item` widget along the host's edge.
 * The screenshot's baseline record is the ticket's stated open box.
 */

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    // The page's entry is built apart from the app's (tests/Browser/host-context/vite.config.ts). A suite that has not
    // built it skips here and says why; the run that builds it draws the page.
    if (! is_file(public_path('build-host-context/manifest.json'))) {
        $this->markTestSkipped('build the host-context entry first: vite build --config tests/Browser/host-context/vite.config.ts');
    }

    app()->register(HostContextProvider::class);
});

it('draws a host context widget, and the fallback where it is unbound', function (string $role) {
    $flow = flow(HostContextFlows::KEY, role: $role);

    $user = User::factory()->create();
    $team = Team::create(['user_id' => $user->id, 'name' => 'Operators', 'personal_team' => false]);
    Membership::create(['team_id' => $team->id, 'user_id' => $user->id, 'role' => Role::Owner->value]);
    app(AccessGrants::class)->share(BeamUxEntry::rootFor('operator'), $team, AccessGrant::ABILITY_MANAGE);

    // Both resources read the starter's sitemap rows, so one row draws once in each.
    SitemapRecord::create(['schema_ref' => 'host-context', 'payload' => ['label' => 'Ada', 'href' => '/ada']]);

    $this->actingAs($user->fresh());

    visit('/')
        ->navigate(route(HostContextProvider::ROUTE))
        ->assertSee('host-card drawn')
        ->assertSee('host-list-item drawn')
        ->assertNoConsoleLogs()
        ->screenshot(filename: $flow->name());
})->with(HostContextFlows::flow(HostContextFlows::KEY)->roles)->group('browser');
