<?php

use App\Domains\Mirror\Jobs\SyncMirrorVersionJob;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Models\AccessToken;
use App\Models\Mirror;
use App\Models\Organization;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('local');

    $this->organization = Organization::factory()->create(['slug' => 'acme']);
    $this->mirror = Mirror::factory()->withLazyDist()->create([
        'organization_uuid' => $this->organization->uuid,
        'url' => 'https://registry.example.com',
        'sync_status' => RepositorySyncStatus::Pending,
    ]);

    $this->reference = str_repeat('a', 40);

    $reference = $this->reference;

    // Mirasvit's registry publishes tar archives
    Http::fake(function (Request $request) use ($reference) {
        if (str_contains($request->url(), 'packages.json')) {
            return Http::response([
                'packages' => [
                    'vendor/pkg' => [
                        '1.0.0' => [
                            'name' => 'vendor/pkg',
                            'version' => '1.0.0',
                            'dist' => [
                                'type' => 'tar',
                                'reference' => $reference,
                                'url' => 'https://registry.example.com/dist/vendor/pkg/1.0.0.tar',
                            ],
                        ],
                    ],
                ],
            ]);
        }

        return Http::response('tar-contents');
    });

    $plainToken = Str::random(64);
    AccessToken::factory()->withPlainToken($plainToken)->neverExpires()->forOrganization($this->organization)->create();
    $this->composerHeaders = ['Authorization' => "Bearer {$plainToken}"];
});

it('advertises a mirrored tar archive as a tar', function () {
    SyncMirrorVersionJob::dispatchSync($this->mirror, 'vendor/pkg', '1.0.0');

    $response = $this->withHeaders($this->composerHeaders)
        ->getJson('/acme/p2/vendor/pkg.json')
        ->assertOk();

    expect($response->json('packages')['vendor/pkg'][0]['dist'])->toMatchArray([
        'type' => 'tar',
        'url' => url("/acme/dists/vendor/pkg/1.0.0/{$this->reference}.tar"),
        'reference' => $this->reference,
    ]);
});

it('serves the mirrored tar archive at its tar URL', function () {
    SyncMirrorVersionJob::dispatchSync($this->mirror, 'vendor/pkg', '1.0.0');

    $this->withHeaders($this->composerHeaders)
        ->get("/acme/dists/vendor/pkg/1.0.0/{$this->reference}.tar")
        ->assertOk()
        ->assertStreamedContent('tar-contents');
});
