<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent at once (not queued): the link inside it is already counting down.
 */
final class ExportReady extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $exportId,
        public readonly string $report,
        public readonly string $url,
        public readonly CarbonImmutable $linkExpiresAt,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your Vendra report export is ready')
            ->line(sprintf('The %s export you requested is ready.', str_replace('_', ' ', $this->report)))
            ->action('Download the CSV', $this->url)
            ->line(sprintf('This link works until %s UTC. After that, get a fresh one with GET /api/v1/reports/exports/%s.', $this->linkExpiresAt->utc()->format('Y-m-d H:i'), $this->exportId));
    }
}
