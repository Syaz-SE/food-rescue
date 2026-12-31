<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class NotificationDispatcher
{
    /**
     * Atomically claim an idempotent notification event key.
     * Returns true ONLY on the first call for a given key; subsequent or concurrent calls return false.
     */
    public function claimEvent(
        string $eventKey,
        string $eventType,
        ?string $subjectType = null,
        ?int $subjectId = null,
        array $meta = [],
    ): bool {
        if (!Schema::hasTable('notification_events')) {
            return true;
        }

        $now = now();
        $inserted = DB::table('notification_events')->insertOrIgnore([
            'event_key' => mb_substr($eventKey, 0, 191),
            'event_type' => mb_substr($eventType, 0, 80),
            'subject_type' => $subjectType ? mb_substr($subjectType, 0, 80) : null,
            'subject_id' => $subjectId,
            'meta' => empty($meta) ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
            'notified_at' => $now,
            'created_at' => $now,
        ]);

        return $inserted > 0;
    }

    public function hasEvent(string $eventKey): bool
    {
        if (!Schema::hasTable('notification_events')) {
            return false;
        }

        return DB::table('notification_events')->where('event_key', mb_substr($eventKey, 0, 191))->exists();
    }

    /**
     * Send a notification to one or more users with optional idempotency key and sync-broadcast resilience.
     *
     * @param  User|iterable<User>|null  $notifiables
     */
    public function send(
        User|iterable|null $notifiables,
        Notification $notification,
        ?string $dedupeKey = null,
        string $eventType = 'notification',
        ?string $subjectType = null,
        ?int $subjectId = null,
        array $meta = [],
        bool $allowInactive = false,
    ): int {
        $recipients = $this->normalizeRecipients($notifiables, $allowInactive);
        if ($recipients->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($recipients, $notification, $dedupeKey, $eventType, $subjectType, $subjectId, $meta) {
            if ($dedupeKey !== null && !$this->claimEvent($dedupeKey, $eventType, $subjectType, $subjectId, $meta)) {
                return 0;
            }

            foreach ($recipients as $user) {
                // Persist first, atomically with the event key. A delayed worker must not
                // make an unread notification disappear from the API.
                $message = clone $notification;
                $message->id = (string) Str::uuid();
                $user->notifyNow($message, ['database']);
                if (!in_array('broadcast', $message->via($user), true)) {
                    continue;
                }

                DB::afterCommit(function () use ($user, $message) {
                    try {
                        // Laravel queues BroadcastNotificationCreated on the configured queue.
                        $user->notifyNow($message, ['broadcast']);
                    } catch (\Throwable $exception) {
                        Log::warning('Notification persisted but broadcast dispatch failed.', [
                            'notification' => $message::class,
                            'user_id' => $user->id,
                            'exception_type' => $exception::class,
                        ]);
                    }
                });
            }

            return $recipients->count();
        });
    }

    /**
     * Send an operational alert to all active administrators.
     */
    public function sendToAdmins(
        Notification $notification,
        ?string $dedupeKey = null,
        string $eventType = 'admin_alert',
        ?string $subjectType = null,
        ?int $subjectId = null,
        array $meta = [],
    ): int {
        $admins = User::query()
            ->where('role', 'admin')
            ->where('is_deleted', false)
            ->get();

        return $this->send($admins, $notification, $dedupeKey, $eventType, $subjectType, $subjectId, $meta);
    }

    /**
     * @param  User|iterable<User>|null  $notifiables
     * @return Collection<int, User>
     */
    private function normalizeRecipients(User|iterable|null $notifiables, bool $allowInactive): Collection
    {
        if ($notifiables === null) {
            return collect();
        }

        $items = $notifiables instanceof User ? collect([$notifiables]) : collect($notifiables);

        return $items
            ->filter(fn ($user) => $user instanceof User)
            ->filter(fn (User $user) => $allowInactive || (!$user->is_deleted && !$user->trashed()))
            ->unique('id')
            ->values();
    }
}
