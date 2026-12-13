<?php

// credential-scope 08 (07's route-first sweep): `GET api/user` returned the caller's record with no decision, so a
// scoped token read it whatever it carried. It now reads through the user policy's `view` on the caller, so the
// permission cascade's fail-closed gate asks a scoped token for `user.view` or `user.{id}.view` (fleet ADR 0006 rule 1),
// as `GET api/v1/me` does. The policy admits any signed-in caller to their own record, so a session and a `*` token are
// unchanged.

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

uses(Tests\TestCase::class, RefreshDatabase::class);

function cs08bApiUserBearer($test, User $user, array $abilities)
{
    Auth::forgetGuards();

    return $test->withoutToken()->withToken($user->createToken('cs08b', $abilities)->plainTextToken);
}

it('answers a * bearer its own record, as before', function () {
    $user = User::factory()->create();

    cs08bApiUserBearer($this, $user, ['*'])->getJson('/api/user')->assertOk()->assertJsonPath('id', $user->id);
});

it('asks the user policy\'s view decision on the caller before answering', function () {
    $user = User::factory()->create();
    $asked = [];
    // a Gate::before that refuses exactly `view` on the caller: the route must consult that decision
    Gate::before(function ($actor, string $ability, array $arguments = []) use (&$asked, $user) {
        $subject = $arguments[0] ?? null;
        if ($ability === 'view' && $subject instanceof User && $subject->is($user)) {
            $asked[] = $ability;

            return false;
        }

        return null;
    });

    cs08bApiUserBearer($this, $user, ['*'])->getJson('/api/user')->assertForbidden();
    expect($asked)->toBe(['view']);
});

// credential-scope 06 (U3): the bearers above are written by hand (`createToken`). These are the tokens a user mints,
// through the issuer as a `personal-access-token` (fleet ADR 0006 rule 3), with scope enforcement on for this test only:
// the issuer refuses every issuance while it is off, and the starter's own default stays off until 06 flips it. Both are
// minted before any request: the issuer caps a mint at the acting request's bearer, so a mint after a request would be
// capped by that request's token rather than made as the user's own.
function cs06IssuedApiUserToken(User $user, array $abilities): string
{
    $issued = app(Splicewire\Beam\Accounts\Tokens\MachineTokenIssuer::class)->issue(
        Splicewire\Beam\Accounts\Tokens\Kinds\PersonalAccessTokenKind::NAME,
        new Splicewire\Beam\Accounts\Tokens\TokenIssuance(actor: $user, name: 'cs06-u3', abilities: $abilities),
    );

    expect($issued->token->getAttribute('kind'))->toBe(Splicewire\Beam\Accounts\Tokens\Kinds\PersonalAccessTokenKind::NAME)
        ->and($issued->token->getAttribute('abilities'))->toBe($abilities);

    return $issued->plainTextToken;
}

it('admits an issuer-minted personal token carrying the user view name and refuses a fresh one without it', function () {
    // the binding a host gets with `beam.accounts.api.scope_enforcement` on, set before the issuer is asked
    config(['beam.accounts.api.scope_enforcement' => true]);
    app()->singleton(Rushing\PermissionCascade\Contracts\CredentialScopeResolver::class, Splicewire\Beam\Accounts\Authorization\TokenAbilitiesScopeResolver::class);
    $user = User::factory()->create();
    $view = Rushing\PermissionCascade\Facades\PermissionNamer::assemble(User::class, 'view');
    // a narrower name the kind offers (it must sit inside the user's widest set, or the kind refuses `token_abilities`)
    $update = Rushing\PermissionCascade\Facades\PermissionNamer::assemble(User::class, 'update');

    expect($view)->toBe('user.view')
        ->and($update)->not->toBe($view)
        ->and(app(Rushing\PermissionCascade\Authorization\CredentialScopeGate::class)->offerableNames())->toContain($view, $update);

    $carries = cs06IssuedApiUserToken($user, [$view]);
    $lacks = cs06IssuedApiUserToken($user, [$update]);

    $this->withToken($carries)->getJson('/api/user')->assertOk()->assertJsonPath('id', $user->id);
    Auth::forgetGuards();
    $this->withoutToken()->withToken($lacks)->getJson('/api/user')
        ->assertForbidden()->assertJsonPath('code', 'credential_scope_name_not_carried');
});
