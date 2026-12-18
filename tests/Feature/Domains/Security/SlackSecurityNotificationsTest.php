<?php

use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Security\Actions\MatchAdvisoriesForPackageAction;
use App\Domains\Security\Contracts\Enums\SecurityNotificationChannel;
use App\Domains\Security\Jobs\ScanPackageVersionsJob;
use App\Domains\Security\Notifications\NewVulnerabilitiesNotification;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

const TEST_WEBHOOK = 'https://hooks.slack.com/services/T000/B000/XXXX';

function organizationWithAdmin(array $attributes = []): array
{
    $organization = Organization::factory()->create($attributes);
    $admin = User::factory()->create();
    $organization->members()->attach($admin->uuid, ['role' => 'owner', 'uuid' => (string) Str::uuid()]);

    return [$organization, $admin];
}

function runScanWithNewMatches(Organization $organization): void
{
    $package = Package::factory()->withoutRepository()->forOrganization($organization)->create();

    test()->mock(MatchAdvisoriesForPackageAction::class)->shouldReceive('handle')->andReturn(1);
    test()->mock(RecordActivityTask::class)->shouldReceive('handle');

    ScanPackageVersionsJob::dispatchSync($package);
}

it('resolves the notification channel', function (?string $explicit, ?string $webhook, SecurityNotificationChannel $expected) {
    $organization = Organization::factory()->make([
        'security_notification_channel' => $explicit,
        'security_slack_webhook_url' => $webhook,
    ]);

    expect($organization->securityNotificationChannel())->toBe($expected);
})->with([
    'auto without webhook uses email' => [null, null, SecurityNotificationChannel::Mail],
    'auto with webhook switches to slack' => [null, TEST_WEBHOOK, SecurityNotificationChannel::Slack],
    'explicit email keeps email' => ['mail', TEST_WEBHOOK, SecurityNotificationChannel::Mail],
    'explicit both' => ['both', TEST_WEBHOOK, SecurityNotificationChannel::Both],
    'slack without webhook falls back to email' => ['slack', null, SecurityNotificationChannel::Mail],
]);

it('stores the webhook url encrypted', function () {
    $organization = Organization::factory()->create(['security_slack_webhook_url' => TEST_WEBHOOK]);

    $raw = DB::table('organizations')->where('uuid', $organization->uuid)->value('security_slack_webhook_url');

    expect($raw)->not->toBe(TEST_WEBHOOK)
        ->and($organization->fresh()->security_slack_webhook_url)->toBe(TEST_WEBHOOK);
});

it('posts to slack instead of emailing once a webhook is configured', function () {
    Notification::fake();
    [$organization, $admin] = organizationWithAdmin(['security_slack_webhook_url' => TEST_WEBHOOK]);

    runScanWithNewMatches($organization);

    Notification::assertSentOnDemand(
        NewVulnerabilitiesNotification::class,
        fn ($notification, array $channels, AnonymousNotifiable $notifiable) => $channels === ['slack']
            && $notifiable->routeNotificationFor('slack') === TEST_WEBHOOK,
    );
    Notification::assertNotSentTo($admin, NewVulnerabilitiesNotification::class);
});

it('emails admins when no webhook is configured', function () {
    Notification::fake();
    [$organization, $admin] = organizationWithAdmin();

    runScanWithNewMatches($organization);

    Notification::assertSentTo($admin, NewVulnerabilitiesNotification::class, fn ($n, array $channels) => $channels === ['mail']);
    Notification::assertSentOnDemandTimes(NewVulnerabilitiesNotification::class, 0);
});

it('sends to both email and slack when chosen', function () {
    Notification::fake();
    [$organization, $admin] = organizationWithAdmin([
        'security_slack_webhook_url' => TEST_WEBHOOK,
        'security_notification_channel' => SecurityNotificationChannel::Both,
    ]);

    runScanWithNewMatches($organization);

    Notification::assertSentTo($admin, NewVulnerabilitiesNotification::class);
    Notification::assertSentOnDemandTimes(NewVulnerabilitiesNotification::class, 1);
});

it('builds a block kit slack message', function () {
    $organization = Organization::factory()->make(['name' => 'Acme', 'slug' => 'acme']);
    $notification = new NewVulnerabilitiesNotification(
        organization: $organization,
        totalCount: 3,
        severityCounts: ['critical' => 1, 'high' => 2, 'medium' => 0, 'low' => 0],
        topAdvisoryTitles: ['RCE in foo/bar'],
    );

    $payload = $notification->toSlack(new AnonymousNotifiable)->toArray();
    $text = json_encode($payload['blocks'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    expect($payload['text'])->toBe('3 new security vulnerabilities have been detected in Acme.')
        ->and($payload['blocks'][0]['type'])->toBe('header')
        ->and($text)->toContain('*1* Critical · *2* High')
        ->and($text)->not->toContain('Medium')
        ->and($text)->toContain('RCE in foo/bar')
        ->and($text)->toContain('/organizations/acme/security|View Security Overview');
});

it('saves slack settings without returning the webhook url', function () {
    $this->withoutVite();
    [$organization, $admin] = organizationWithAdmin();

    actingAs($admin)
        ->patch("/organizations/{$organization->slug}/settings/security", [
            'security_audits_enabled' => true,
            'security_notifications_enabled' => true,
            'security_slack_webhook_url' => TEST_WEBHOOK,
            'security_notification_channel' => 'both',
        ])
        ->assertSessionHasNoErrors();

    $organization->refresh();
    expect($organization->security_slack_webhook_url)->toBe(TEST_WEBHOOK)
        ->and($organization->security_notification_channel)->toBe(SecurityNotificationChannel::Both);

    actingAs($admin)
        ->get("/organizations/{$organization->slug}/settings/security")
        ->assertOk()
        ->assertDontSee(TEST_WEBHOOK, false)
        ->assertInertia(fn ($page) => $page
            ->where('organization.securitySlackWebhookConfigured', true)
            ->where('organization.securityNotificationChannel', 'both'));
});

it('keeps the webhook when toggles are saved without it', function () {
    [$organization, $admin] = organizationWithAdmin(['security_slack_webhook_url' => TEST_WEBHOOK]);

    actingAs($admin)
        ->patch("/organizations/{$organization->slug}/settings/security", [
            'security_audits_enabled' => true,
            'security_notifications_enabled' => false,
        ])
        ->assertSessionHasNoErrors();

    expect($organization->fresh()->security_slack_webhook_url)->toBe(TEST_WEBHOOK);
});

it('rejects webhook urls that are not slack', function (string $url) {
    [$organization, $admin] = organizationWithAdmin();

    actingAs($admin)
        ->patch("/organizations/{$organization->slug}/settings/security", [
            'security_audits_enabled' => true,
            'security_notifications_enabled' => true,
            'security_slack_webhook_url' => $url,
        ])
        ->assertSessionHasErrors('security_slack_webhook_url');
})->with([
    'internal host' => 'http://169.254.169.254/latest/meta-data',
    'other https host' => 'https://example.com/hooks.slack.com/',
    'lookalike host' => 'https://hooks.slack.com.evil.test/x',
]);
