<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\User;
use App\Notifications\BeneficiaryReviewNotification;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class BeneficiaryRegistrationService
{
    public const DISK = 'beneficiary_documents';
    public const DOCUMENTS = ['identity_front', 'identity_back', 'registration_document', 'official_letter'];
    public const PROFILE_FIELDS = [
        'beneficiary_type', 'full_name', 'phone_number', 'address', 'latitude', 'longitude', 'family_members_count',
        'org_name', 'license_number', 'contact_person', 'email', 'people_served',
    ];

    public function __construct(private readonly PrivateRegistrationDocuments $privateDocuments)
    {
    }

    public function submit(User $applicant, array $data): Beneficiary
    {
        $newPaths = [];
        try {
            return DB::transaction(function () use ($applicant, $data, &$newPaths) {
                $user = User::where('role', 'beneficiary')->lockForUpdate()->findOrFail($applicant->id);
                abort_if($user->is_deleted, 403);
                abort_if($user->password !== $applicant->password, 401);

                $profile = $user->beneficiary()->firstOrNew();
                abort_if(!$profile->canSubmit() || (int) $data['version'] !== ($profile->workflow_version ?? 0),
                    409, 'This registration has changed or cannot be updated.');
                abort_if($profile->beneficiary_type && $profile->beneficiary_type !== $data['beneficiary_type'],
                    422, 'The existing beneficiary type cannot be changed through registration.');

                $required = $this->requiredDocumentKeys($data['beneficiary_type']);
                $allAllowed = $this->documentKeys($data['beneficiary_type']);
                $uploads = Arr::only($data, $allAllowed);
                $available = $this->privateDocuments->available(self::DISK, $profile, $required);
                $errors = [];
                foreach ($available as $document => $exists) {
                    if (!$exists && !isset($uploads[$document])) {
                        $errors[$document] = __('validation.required', ['attribute' => str_replace('_', ' ', $document)]);
                    }
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }

                if ($profile->exists && $profile->review_status !== Beneficiary::INCOMPLETE) {
                    DB::table('beneficiary_registration_revisions')->insert([
                        'beneficiary_id' => $profile->getKey(),
                        'workflow_version' => $profile->workflow_version,
                        'snapshot' => Crypt::encryptString(json_encode($profile->getRawOriginal(), JSON_THROW_ON_ERROR)),
                        'archived_at' => now(),
                    ]);
                }

                $fields = array_fill_keys(self::PROFILE_FIELDS, null);
                $profile->forceFill(array_replace($fields, Arr::only($data, [...self::PROFILE_FIELDS, 'national_id'])));
                $this->privateDocuments->store(self::DISK, $profile, (string) $user->id, $uploads, $newPaths);
                $profile->forceFill([
                    'review_status' => Beneficiary::PENDING,
                    'is_verified' => false,
                    'status_reason' => null,
                    'workflow_version' => ($profile->workflow_version ?? 0) + 1,
                    'submitted_at' => now(),
                    'reviewed_at' => null,
                    'reviewed_by' => null,
                ])->save();

                $updates = ['address' => $profile->address ?: $user->address];
                if ($profile->beneficiary_type === Beneficiary::INDIVIDUAL && $profile->full_name) {
                    $updates['full_name'] = $profile->full_name;
                }
                $user->update($updates);
                $user->tokens()->delete();

                return $profile;
            });
        } catch (ValidationException|ModelNotFoundException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->privateDocuments->removeFailedUploads(self::DISK, $newPaths);
            Log::warning('Could not save beneficiary registration.', ['exception_type' => $exception::class]);
            throw new HttpResponseException(response()->json(['message' => 'The application could not be saved.'], 503));
        }
    }

    public function review(int $id, int $version, bool $approve, ?string $reason, User $admin, ?string $priorityLevel = null): Beneficiary
    {
        [$user, $profile] = DB::transaction(function () use ($id, $version, $approve, $reason, $admin, $priorityLevel) {
            $user = User::where('role', 'beneficiary')->lockForUpdate()->findOrFail($id);
            abort_if($user->is_deleted, 409, 'This account is suspended.');
            $profile = $user->beneficiary()->firstOrFail();
            abort_unless($profile->review_status === Beneficiary::PENDING && $profile->workflow_version === $version,
                409, 'Only the current pending application can be reviewed.');

            $required = $this->requiredDocumentKeys($profile->beneficiary_type);
            if ($approve && in_array(false, $this->privateDocuments->available(self::DISK, $profile, $required), true)) {
                throw ValidationException::withMessages(['documents' => 'All required documents must be available.']);
            }

            $fill = [
                'review_status' => $approve ? Beneficiary::APPROVED : Beneficiary::REJECTED,
                'is_verified' => $approve,
                'status_reason' => $approve ? null : $reason,
                'workflow_version' => $version + 1,
                'reviewed_at' => now(),
                'reviewed_by' => $admin->id,
            ];
            if ($priorityLevel !== null) {
                $fill['priority_level'] = $priorityLevel;
            }
            $profile->forceFill($fill)->save();

            $user->tokens()->delete();

            return [$user->fresh(), $profile];
        });

        app(NotificationDispatcher::class)->send(
            $user,
            new BeneficiaryReviewNotification($approve, $approve ? null : $reason),
            allowInactive: true,
        );

        return $profile;
    }

    public function documents(Beneficiary $profile): array
    {
        return $this->privateDocuments->available(self::DISK, $profile, $this->documentKeys($profile->beneficiary_type));
    }

    public function download(?Beneficiary $profile, string $document)
    {
        abort_unless($profile && in_array($document, $this->documentKeys($profile->beneficiary_type), true), 404);

        return $this->privateDocuments->download(self::DISK, $profile, $document);
    }

    private function requiredDocumentKeys(string|null $type): array
    {
        return in_array($type, Beneficiary::INSTITUTIONS, true)
            ? ['identity_front', 'identity_back', 'registration_document']
            : ['identity_front', 'identity_back'];
    }

    private function documentKeys(string|null $type): array
    {
        return in_array($type, Beneficiary::INSTITUTIONS, true) ? self::DOCUMENTS : ['identity_front', 'identity_back'];
    }
}
