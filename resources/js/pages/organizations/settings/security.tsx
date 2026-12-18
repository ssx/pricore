import { update } from '@/actions/App/Domains/Security/Http/Controllers/SecuritySettingsController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { withOrganizationSettingsLayout } from '@/layouts/organization-settings-layout';
import { router } from '@inertiajs/react';
import { useState } from 'react';

type OrganizationData =
    App.Domains.Organization.Contracts.Data.OrganizationData;
type SecurityNotificationChannel =
    App.Domains.Security.Contracts.Enums.SecurityNotificationChannel;

interface Props {
    organization: OrganizationData;
}

export default function Security({ organization }: Props) {
    const [webhookUrl, setWebhookUrl] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});

    const save = (
        fields: Record<string, string | null>,
        onSuccess?: () => void,
    ) => {
        router.patch(
            update.url(organization.slug),
            {
                security_audits_enabled: organization.securityAuditsEnabled,
                security_notifications_enabled:
                    organization.securityNotificationsEnabled,
                ...fields,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setErrors({});
                    onSuccess?.();
                },
                onError: setErrors,
            },
        );
    };

    const slackConfigured = organization.securitySlackWebhookConfigured;
    const notificationsDisabled =
        !organization.securityAuditsEnabled ||
        !organization.securityNotificationsEnabled;

    const handleToggle = (
        field: string,
        value: boolean,
        otherFields: Record<string, boolean>,
    ) => {
        router.patch(
            update.url(organization.slug),
            { [field]: value, ...otherFields },
            { preserveScroll: true },
        );
    };

    return (
        <div className="space-y-6">
            <div>
                <h3 className="text-lg font-medium">Security Settings</h3>
                <p className="text-muted-foreground">
                    Configure security auditing and notifications for your
                    organization
                </p>
            </div>

            <div className="space-y-4 rounded-lg border bg-card p-6">
                <div className="flex items-center justify-between gap-4">
                    <div className="space-y-0.5">
                        <Label htmlFor="security-audits">Security audits</Label>
                        <p className="text-sm text-muted-foreground">
                            Automatically scan packages for known
                            vulnerabilities after syncing
                        </p>
                    </div>
                    <Switch
                        id="security-audits"
                        checked={organization.securityAuditsEnabled}
                        onCheckedChange={(checked) =>
                            handleToggle('security_audits_enabled', checked, {
                                security_notifications_enabled:
                                    organization.securityNotificationsEnabled,
                            })
                        }
                    />
                </div>

                <div className="flex items-center justify-between gap-4 border-t pt-4">
                    <div className="space-y-0.5">
                        <Label htmlFor="security-notifications">
                            Security notifications
                        </Label>
                        <p className="text-sm text-muted-foreground">
                            Alert organization admins when new vulnerabilities
                            are detected
                        </p>
                    </div>
                    <Switch
                        id="security-notifications"
                        checked={organization.securityNotificationsEnabled}
                        disabled={!organization.securityAuditsEnabled}
                        onCheckedChange={(checked) =>
                            handleToggle(
                                'security_notifications_enabled',
                                checked,
                                {
                                    security_audits_enabled:
                                        organization.securityAuditsEnabled,
                                },
                            )
                        }
                    />
                </div>

                <div className="space-y-2 border-t pt-4">
                    <Label htmlFor="slack-webhook-url">
                        Slack incoming webhook
                    </Label>
                    <p className="text-sm text-muted-foreground">
                        {slackConfigured
                            ? 'Slack is connected. Paste a new URL to replace it.'
                            : 'Create an incoming webhook in a Slack app and paste its URL to post alerts to a channel.'}
                    </p>
                    <div className="flex gap-2">
                        <Input
                            id="slack-webhook-url"
                            type="url"
                            placeholder="https://hooks.slack.com/services/..."
                            value={webhookUrl}
                            onChange={(e) => setWebhookUrl(e.target.value)}
                        />
                        <Button
                            disabled={webhookUrl === ''}
                            onClick={() =>
                                save(
                                    { security_slack_webhook_url: webhookUrl },
                                    () => setWebhookUrl(''),
                                )
                            }
                        >
                            Save
                        </Button>
                        {slackConfigured && (
                            <Button
                                variant="outline"
                                onClick={() =>
                                    save({ security_slack_webhook_url: null })
                                }
                            >
                                Remove
                            </Button>
                        )}
                    </div>
                    <InputError message={errors.security_slack_webhook_url} />
                </div>

                <div className="flex items-center justify-between gap-4 border-t pt-4">
                    <div className="space-y-0.5">
                        <Label htmlFor="security-notification-channel">
                            Send notifications via
                        </Label>
                        <p className="text-sm text-muted-foreground">
                            Automatic uses Slack once a webhook is saved and
                            email until then
                        </p>
                    </div>
                    <Select
                        value={
                            organization.securityNotificationChannel ?? 'auto'
                        }
                        disabled={notificationsDisabled}
                        onValueChange={(value) =>
                            save({
                                security_notification_channel:
                                    value === 'auto'
                                        ? null
                                        : (value as SecurityNotificationChannel),
                            })
                        }
                    >
                        <SelectTrigger
                            id="security-notification-channel"
                            className="w-48"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="auto">
                                Automatic ({slackConfigured ? 'Slack' : 'Email'}
                                )
                            </SelectItem>
                            <SelectItem value="mail">Email</SelectItem>
                            <SelectItem
                                value="slack"
                                disabled={!slackConfigured}
                            >
                                Slack
                            </SelectItem>
                            <SelectItem
                                value="both"
                                disabled={!slackConfigured}
                            >
                                Email and Slack
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>
            </div>
        </div>
    );
}

Security.layout = withOrganizationSettingsLayout;
