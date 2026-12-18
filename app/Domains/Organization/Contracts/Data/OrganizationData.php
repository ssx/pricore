<?php

namespace App\Domains\Organization\Contracts\Data;

use App\Domains\Security\Contracts\Enums\SecurityNotificationChannel;
use App\Models\Organization;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class OrganizationData extends Data
{
    public function __construct(
        public string $uuid,
        public string $name,
        public string $slug,
        public string $ownerUuid,
        public string $composerRepositoryUrl,
        public ?OrganizationPermissionsData $permissions = null,
        public ?bool $onTrial = null,
        public ?bool $trialExpired = null,
        public bool $securityAuditsEnabled = true,
        public bool $securityNotificationsEnabled = true,
        public ?SecurityNotificationChannel $securityNotificationChannel = null,
        public bool $securitySlackWebhookConfigured = false,
    ) {}

    public static function fromModel(Organization $organization): self
    {
        return new self(
            uuid: $organization->uuid,
            name: $organization->name,
            slug: $organization->slug,
            ownerUuid: $organization->owner_uuid,
            composerRepositoryUrl: url("/{$organization->slug}"),
            securityAuditsEnabled: $organization->security_audits_enabled,
            securityNotificationsEnabled: $organization->security_notifications_enabled,
            securityNotificationChannel: $organization->security_notification_channel,
            securitySlackWebhookConfigured: $organization->security_slack_webhook_url !== null,
        );
    }
}
