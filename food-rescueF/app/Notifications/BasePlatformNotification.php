<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

abstract class BasePlatformNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    protected function configureNotificationQueue(): void
    {
        $this->onQueue((string) config('notifications.queue', 'notifications'));
    }

    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if (config('notifications.broadcast_enabled', true)) {
            $channels[] = 'broadcast';
        }

        return $channels;
    }

    /**
     * Subclasses provide the canonical database notification payload.
     *
     * @return array<string, mixed>
     */
    abstract protected function payload(object $notifiable): array;

    public function toDatabase(object $notifiable): array
    {
        return $this->normalizePayload($this->payload($notifiable));
    }

    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }

    /**
     * Build the private real-time broadcast payload. Subclasses may override
     * broadcastPayload() to redact sensitive fields from WebSocket frames.
     */
    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        $data = $this->normalizePayload($this->broadcastPayload($notifiable));

        return (new BroadcastMessage([
            'id' => $this->id,
            'type' => $data['type'] ?? static::class,
            'category' => $data['category'] ?? 'general',
            'title_ar' => $data['title_ar'] ?? null,
            'title_en' => $data['title_en'] ?? null,
            'message_ar' => $data['message_ar'] ?? null,
            'message_en' => $data['message_en'] ?? null,
            'action_url' => $data['action_url'] ?? null,
            'data' => $data,
            'read_at' => null,
            'created_at' => now()->toIso8601String(),
        ]))->onQueue((string) config('notifications.queue', 'notifications'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function broadcastPayload(object $notifiable): array
    {
        return $this->payload($notifiable);
    }

    public function broadcastType(): string
    {
        return 'platform.notification';
    }

    public function failed(Throwable $exception): void
    {
        Log::warning('Queued notification delivery failed.', [
            'notification' => static::class,
            'exception_type' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizePayload(array $data): array
    {
        return array_merge([
            'category' => 'general',
            'title_ar' => 'إشعار جديد',
            'title_en' => 'New Notification',
            'action_url' => '/notifications',
        ], $data);
    }
}
