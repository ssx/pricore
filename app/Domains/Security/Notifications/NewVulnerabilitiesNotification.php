<?php

namespace App\Domains\Security\Notifications;

use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Illuminate\Notifications\Slack\SlackMessage;

class NewVulnerabilitiesNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{critical: int, high: int, medium: int, low: int}  $severityCounts
     * @param  array<int, string>  $topAdvisoryTitles
     */
    public function __construct(
        public Organization $organization,
        public int $totalCount,
        public array $severityCounts,
        public array $topAdvisoryTitles,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // Slack is sent once to the organization's webhook via an on-demand route; members get mail.
        return $notifiable instanceof AnonymousNotifiable ? ['slack'] : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject("New security vulnerabilities detected in {$this->organization->name}")
            ->greeting("Security Alert for {$this->organization->name}")
            ->line("{$this->totalCount} new security ".($this->totalCount === 1 ? 'vulnerability has' : 'vulnerabilities have').' been detected in your packages.');

        if ($this->severityCounts['critical'] > 0) {
            $message->line("**{$this->severityCounts['critical']} Critical** — immediate attention recommended.");
        }

        if ($this->severityCounts['high'] > 0) {
            $message->line("**{$this->severityCounts['high']} High** severity issues found.");
        }

        if (! empty($this->topAdvisoryTitles)) {
            $message->line('');
            $message->line('**Top advisories:**');

            foreach ($this->topAdvisoryTitles as $title) {
                $message->line("- {$title}");
            }
        }

        $message->action(
            'View Security Overview',
            url("/organizations/{$this->organization->slug}/security"),
        );

        return $message;
    }

    public function toSlack(object $notifiable): SlackMessage
    {
        $summary = "{$this->totalCount} new security ".($this->totalCount === 1 ? 'vulnerability has' : 'vulnerabilities have')." been detected in {$this->organization->name}.";

        $severities = collect(['critical' => 'Critical', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'])
            ->filter(fn (string $label, string $key) => $this->severityCounts[$key] > 0)
            ->map(fn (string $label, string $key) => "*{$this->severityCounts[$key]}* {$label}")
            ->implode(' · ');

        $url = url("/organizations/{$this->organization->slug}/security");

        return (new SlackMessage)
            ->text($summary)
            ->headerBlock("Security alert for {$this->organization->name}")
            ->sectionBlock(function (SectionBlock $block) use ($summary, $severities) {
                $block->text($severities === '' ? $summary : "{$summary}\n{$severities}")->markdown();
            })
            ->when($this->topAdvisoryTitles !== [], function (SlackMessage $message) {
                $message->sectionBlock(function (SectionBlock $block) {
                    $titles = collect($this->topAdvisoryTitles)->map(fn (string $title) => "• {$title}")->implode("\n");
                    $block->text("*Top advisories:*\n{$titles}")->markdown();
                });
            })
            ->sectionBlock(function (SectionBlock $block) use ($url) {
                $block->text("<{$url}|View Security Overview>")->markdown();
            });
    }
}
