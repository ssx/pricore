<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create(['owner_uuid' => $this->user->uuid]);
    joinOrganization($this->organization, $this->user, OrganizationRole::Owner);
});

it('changes the priority of a mirror', function () {
    $mirror = Mirror::factory()->onDemand()->create(['organization_uuid' => $this->organization->uuid]);

    $token = personalAccessToken($this->user, [TokenScope::WriteMirrors]);

    $this->withToken($token)
        ->patchJson("/api/v1/organizations/{$this->organization->slug}/mirrors/{$mirror->uuid}", [
            'priority' => 3,
        ])
        ->assertOk()
        ->assertJsonPath('priority', 3);

    expect($mirror->refresh()->priority)->toBe(3);
});

it('rejects a negative mirror priority', function () {
    $mirror = Mirror::factory()->onDemand()->create(['organization_uuid' => $this->organization->uuid]);

    $token = personalAccessToken($this->user, [TokenScope::WriteMirrors]);

    $this->withToken($token)
        ->patchJson("/api/v1/organizations/{$this->organization->slug}/mirrors/{$mirror->uuid}", [
            'priority' => -1,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('priority');
});
