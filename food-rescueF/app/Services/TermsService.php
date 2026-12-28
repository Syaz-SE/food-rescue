<?php

namespace App\Services;

use App\Models\TermsAcceptance;
use App\Models\TermsVersion;
use App\Models\User;
use App\Notifications\TermsUpdatedNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class TermsService
{
    public static function acceptanceRules(): array
    {
        return [
            'terms_accepted' => ['required', 'accepted'],
            'privacy_policy_accepted' => ['required', 'accepted'],
            'policy_version' => ['required', 'string', 'max:50'],
            'accepted_at' => ['prohibited'],
            'user_id' => ['prohibited'],
        ];
    }

    /**
     * Get the latest published TermsVersion record, or null if none exist.
     */
    public function getCurrentVersionRecord(): ?TermsVersion
    {
        try {
            return TermsVersion::published()
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->first();
        } catch (QueryException $e) {
            if (!Schema::hasTable('terms_versions')) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Current published Terms & Conditions version identifier.
     */
    public function currentVersion(): string
    {
        return $this->getCurrentVersionRecord()?->version
            ?? (string) config('terms.current_version', '1.0');
    }

    /**
     * Metadata for the currently active Terms & Conditions version.
     */
    public function currentMetadata(): array
    {
        $record = $this->getCurrentVersionRecord();

        return [
            'version' => $record?->version ?? (string) config('terms.current_version', '1.0'),
            'title' => $record?->title ?? (string) config('terms.title', 'سياسات وشروط استخدام منصة إكرام'),
            'summary' => $record?->summary,
            'documents' => $record?->documents ?? $this->defaultDocuments(),
            'requires_acceptance' => $record
                ? (bool) $record->requires_acceptance
                : (bool) config('terms.require_reacceptance', false),
            'published_at' => $record
                ? optional($record->published_at)->toIso8601String()
                : (string) config('terms.published_at'),
        ];
    }

    /**
     * Whether the current published version explicitly requires renewed acceptance
     * from users who have not accepted it yet.
     */
    public function requiresReacceptance(): bool
    {
        $record = $this->getCurrentVersionRecord();

        return $record
            ? (bool) $record->requires_acceptance
            : (bool) config('terms.require_reacceptance', false);
    }

    /**
     * Determine whether a user has accepted an older (or no) version compared
     * to the latest published version.
     */
    public function userHasOutdatedTerms(User $user): bool
    {
        if ($user->role === 'admin') {
            return false;
        }

        return !$user->termsAcceptances()->explicitForVersion($this->currentVersion())->exists();
    }

    /**
     * Determine whether a user must accept the latest Terms & Conditions
     * before using protected platform features.
     */
    public function userNeedsReacceptance(User $user): bool
    {
        return $this->requiresReacceptance() && $this->userHasOutdatedTerms($user);
    }

    /**
     * Record a user's acceptance on the server and preserve acceptance history.
     */
    public function recordAcceptance(User $user, string $version): TermsAcceptance
    {
        return DB::transaction(function () use ($user, $version) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($version !== $this->currentVersion()) {
                throw ValidationException::withMessages([
                    'policy_version' => 'The policies have changed. Review and accept the current version.',
                ]);
            }

            $prior = $user->termsAcceptances()->explicitForVersion($version)->first();
            if ($prior) {
                return $prior;
            }
            $now = now();

            $user->terms_accepted_at = $now;
            $user->terms_version = $version;
            $user->save();

            $acceptance = TermsAcceptance::create([
                'user_id' => $user->id,
                'terms_version' => $version,
                'terms_accepted' => true,
                'privacy_policy_accepted' => true,
                'accepted_at' => $now,
            ]);

            // Mark unread terms update notifications as read upon acceptance
            $user->unreadNotifications()
                ->where('type', TermsUpdatedNotification::class)
                ->update(['read_at' => $now]);

            return $acceptance;
        });
    }

    /**
     * Query active non-admin users who have not accepted the given (or current) version.
     */
    public function outdatedUsersQuery(?string $version = null): Builder
    {
        $targetVersion = $version ?? $this->currentVersion();

        return User::query()
            ->where('role', '!=', 'admin')
            ->where('is_deleted', false)
            ->whereDoesntHave('termsAcceptances', fn (Builder $query) => $query->explicitForVersion($targetVersion));
    }

    /**
     * Publish a new Terms & Conditions version and notify users on older versions.
     *
     * @return array{version: TermsVersion, notified_count: int}
     */
    public function publishNewVersion(
        string $version,
        bool $requiresAcceptance = false,
        ?string $summary = null,
        ?string $title = null,
        ?array $documents = null,
    ): array {
        if ($version === (string) config('terms.current_version', '1.0')) {
            throw ValidationException::withMessages(['version' => 'This policy version is already reserved.']);
        }

        $currentDocuments = $this->getCurrentVersionRecord()?->documents ?? $this->defaultDocuments();
        try {
            $termsVersion = TermsVersion::create([
                'version' => $version,
                'title' => $title ?? (string) config('terms.title', 'سياسات وشروط استخدام منصة إكرام'),
                'summary' => $summary,
                'requires_acceptance' => $requiresAcceptance || ($documents !== null && $documents != $currentDocuments),
                'published_at' => now(),
                'documents' => $documents ?? $currentDocuments,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['version' => 'This policy version has already been published.']);
        }

        $users = $this->outdatedUsersQuery($termsVersion->version)->get();
        if ($users->isNotEmpty()) {
            app(NotificationDispatcher::class)->send($users, new TermsUpdatedNotification($termsVersion));
        }

        return [
            'version' => $termsVersion,
            'notified_count' => $users->count(),
        ];
    }

    private function defaultDocuments(): array
    {
        return json_decode(file_get_contents(resource_path('policies/default.json')), true, 512, JSON_THROW_ON_ERROR);
    }
}
