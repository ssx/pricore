<?php

use App\Domains\Repository\Actions\CreateGitCloneAction;
use App\Domains\Repository\Actions\CreateRepositoryAction;
use App\Domains\Repository\Contracts\Enums\GitProvider;
use App\Domains\Repository\Exceptions\GitProviderException;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Domains\Repository\Services\GitProviders\GenericGitProvider;
use App\Domains\Repository\Services\GitProviders\GitProviderFactory;
use App\Models\Organization;
use App\Models\OrganizationSshKey;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserGitCredential;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

uses()->group('repositories');

beforeEach(function () {
    Process::fake(['*' => Process::result(output: "0000000000000000000000000000000000000001\trefs/heads/main\n")]);
});

function genericGitHttpsRepository(string $url = 'https://git.example.com/acme/widgets.git'): Repository
{
    $credential = UserGitCredential::factory()->create([
        'provider' => GitProvider::Git,
        'credentials' => ['username' => 'token', 'password' => 's3cret/token'],
    ]);

    return Repository::factory()->create([
        'provider' => GitProvider::Git,
        'repo_identifier' => $url,
        'git_credential_uuid' => $credential->uuid,
        'credential_user_uuid' => null,
    ]);
}

it('stores the username and password encrypted', function () {
    $repository = genericGitHttpsRepository();

    $stored = DB::table('user_git_credentials')->where('uuid', $repository->git_credential_uuid)->value('credentials');

    expect($stored)->not->toContain('s3cret');
});

it('authenticates an https generic Git repository with its credential', function () {
    expect(GitProviderFactory::getCredentials(genericGitHttpsRepository()))
        ->toBe(['username' => 'token', 'password' => 's3cret/token']);
});

it('keeps the SSH key for a generic Git repository over SSH', function () {
    $repository = genericGitHttpsRepository('git@git.example.com:acme/widgets.git');
    $sshKey = OrganizationSshKey::factory()->create(['organization_uuid' => $repository->organization_uuid]);
    $repository->update(['ssh_key_uuid' => $sshKey->uuid]);

    expect(GitProviderFactory::getCredentials($repository))
        ->toBe(['ssh_key' => $sshKey->private_key]);
});

it('runs git against the authenticated URL', function () {
    GitProviderFactory::make(genericGitHttpsRepository())->getBranches();

    Process::assertRan(fn (PendingProcess $process) => in_array(
        'https://token:s3cret%2Ftoken@git.example.com/acme/widgets.git',
        (array) $process->command,
        true,
    ));
});

it('clones from the authenticated URL', function () {
    app(CreateGitCloneAction::class)->handle(genericGitHttpsRepository());

    Process::assertRan(fn (PendingProcess $process) => in_array('clone', (array) $process->command, true)
        && in_array('https://token:s3cret%2Ftoken@git.example.com/acme/widgets.git', (array) $process->command, true));
});

it('leaves the credential out of git errors', function () {
    Process::fake(['*' => Process::result(
        errorOutput: "fatal: unable to access 'https://token:s3cret%2Ftoken@git.example.com/acme/widgets.git/': The requested URL returned error: 403",
        exitCode: 128,
    )]);

    $provider = GitProviderFactory::make(genericGitHttpsRepository());

    try {
        $provider->ensureRepositoryAccess();
        $this->fail('Expected a GitProviderException');
    } catch (GitProviderException $e) {
        expect($e->getMessage())
            ->toContain('https://***@git.example.com/acme/widgets.git')
            ->not->toContain('s3cret')
            ->not->toContain('token:');
    }
});

it('links a chosen credential to a new generic Git repository', function () {
    Queue::fake([SyncRepositoryJob::class]);
    $user = User::factory()->create();
    $credential = UserGitCredential::factory()->for($user)->create([
        'provider' => GitProvider::Git,
        'credentials' => ['username' => 'token', 'password' => 's3cret'],
    ]);

    $repository = app(CreateRepositoryAction::class)->handle(
        Organization::factory()->create(),
        GitProvider::Git,
        'https://git.example.com/acme/widgets.git',
        $user,
        gitCredentialUuid: $credential->uuid,
    );

    expect($repository->git_credential_uuid)->toBe($credential->uuid)
        ->and($repository->repo_identifier)->toBe('https://git.example.com/acme/widgets.git')
        ->and(GitProviderFactory::make($repository))->toBeInstanceOf(GenericGitProvider::class);
});

it('links no credential to a generic Git repository unless one is chosen', function () {
    Queue::fake([SyncRepositoryJob::class]);
    $user = User::factory()->create();
    UserGitCredential::factory()->for($user)->create(['provider' => GitProvider::Git]);

    $repository = app(CreateRepositoryAction::class)->handle(
        Organization::factory()->create(),
        GitProvider::Git,
        'https://git.example.com/acme/widgets.git',
        $user,
    );

    expect($repository->git_credential_uuid)->toBeNull();
});
