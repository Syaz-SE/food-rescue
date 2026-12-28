<?php

namespace App\Services;

use App\Models\User;
use App\Models\Volunteer;
use App\Notifications\VolunteerReviewNotification;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class VolunteerRegistrationService
{
    public const DISK = 'volunteer_documents';
    public const DOCUMENTS = ['identity_front', 'identity_back', 'driving_license'];
    public const PROFILE_FIELDS = [
        'full_name',
        'phone_number',
        'address',
        'latitude',
        'longitude',
        'vehicle_type',
        'vehicle_capacity',
        'has_refrigeration',
        'license_number',
    ];

    public function __construct(private readonly PrivateRegistrationDocuments $privateDocuments)
    {
    }

    public function submit(User $applicant, array $data): Volunteer
    {
        $newPaths = [];
        try {
            return DB::transaction(function () use ($applicant, $data, &$newPaths) {
                $user = User::where('role', 'volunteer')->lockForUpdate()->findOrFail($applicant->id);
                abort_if($user->is_deleted, 403);
                abort_if($user->password !== $applicant->password, 401);

                $profile = $user->volunteer()->firstOrNew();
                abort_if(
                    !$profile->canSubmit() || (int) $data['version'] !== ($profile->workflow_version ?? 0),
                    409,
                    'This registration has changed or cannot be updated.'
                );

                $requiredDocs = $this->requiredDocumentKeys($data);
                $allDocKeys = self::DOCUMENTS;
                $uploads = Arr::only($data, $allDocKeys);
                $available = $this->privateDocuments->available(self::DISK, $profile, $requiredDocs);
                $errors = [];
                foreach ($available as $document => $exists) {
                    if (!$exists && !isset($uploads[$document])) {
                        $errors[$document] = __('validation.required', ['attribute' => str_replace('_', ' ', $document)]);
                    }
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }

                if ($profile->exists && $profile->review_status !== Volunteer::INCOMPLETE) {
                    DB::table('volunteer_registration_revisions')->insert([
                        'volunteer_id' => $profile->getKey(),
                        'workflow_version' => $profile->workflow_version,
                        'snapshot' => Crypt::encryptString(json_encode($profile->getRawOriginal(), JSON_THROW_ON_ERROR)),
                        'archived_at' => now(),
                    ]);
                }

                $fields = array_fill_keys(self::PROFILE_FIELDS, null);
                $profile->forceFill(array_replace($fields, Arr::only($data, [...self::PROFILE_FIELDS, 'national_id'])));
                $this->privateDocuments->store(self::DISK, $profile, (string) $user->id, $uploads, $newPaths);
                $profile->forceFill([
                    'availability_status' => $profile->availability_status ?? 'available',
                    'review_status' => Volunteer::PENDING,
                    'status_reason' => null,
                    'workflow_version' => ($profile->workflow_version ?? 0) + 1,
                    'submitted_at' => now(),
                    'reviewed_at' => null,
                    'reviewed_by' => null,
                ])->save();

                $user->update([
                    'full_name' => $profile->full_name ?: $user->full_name,
                    'address' => $profile->address ?: $user->address,
                ]);
                $user->tokens()->delete();

                return $profile;
            });
        } catch (ValidationException|ModelNotFoundException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->privateDocuments->removeFailedUploads(self::DISK, $newPaths);
            Log::warning('Could not save volunteer registration.', ['exception_type' => $exception::class]);
            throw new HttpResponseException(response()->json(['message' => 'The application could not be saved.'], 503));
        }
    }

    public function review(int $id, int $version, bool $approve, ?string $reason, User $admin): Volunteer
    {
        [$user, $profile] = DB::transaction(function () use ($id, $version, $approve, $reason, $admin) {
            $user = User::where('role', 'volunteer')->lockForUpdate()->findOrFail($id);
            abort_if($user->is_deleted, 409, 'This account is suspended.');
            $profile = $user->volunteer()->firstOrFail();
            abort_unless(
                $profile->review_status === Volunteer::PENDING && $profile->workflow_version === $version,
                409,
                'Only the current pending application can be reviewed.'
            );

            $required = $this->requiredDocumentKeys(['vehicle_type' => $profile->vehicle_type]);
            if ($approve && in_array(false, $this->privateDocuments->available(self::DISK, $profile, $required), true)) {
                throw ValidationException::withMessages(['documents' => 'All required documents must be available.']);
            }

            $profile->forceFill([
                'review_status' => $approve ? Volunteer::APPROVED : Volunteer::REJECTED,
                'status_reason' => $approve ? null : $reason,
                'workflow_version' => $version + 1,
                'reviewed_at' => now(),
                'reviewed_by' => $admin->id,
            ])->save();

            $user->tokens()->delete();

            return [$user->fresh(), $profile];
        });

        app(NotificationDispatcher::class)->send(
            $user,
            new VolunteerReviewNotification($approve, $approve ? null : $reason),
            allowInactive: true,
        );

        return $profile;
    }

    public function documents(Volunteer $profile): array
    {
        return $this->privateDocuments->available(self::DISK, $profile, self::DOCUMENTS);
    }

    public function download(?Volunteer $profile, string $document)
    {
        abort_unless($profile && in_array($document, self::DOCUMENTS, true), 404);

        return $this->privateDocuments->download(self::DISK, $profile, $document);
    }

    private function requiredDocumentKeys(array $data): array
    {
        $docs = ['identity_front', 'identity_back'];
        if (!empty($data['vehicle_type']) && !in_array(strtolower((string) $data['vehicle_type']), ['none', 'on_foot', 'bicycle'], true)) {
            $docs[] = 'driving_license';
        }

        return $docs;
    }
}
