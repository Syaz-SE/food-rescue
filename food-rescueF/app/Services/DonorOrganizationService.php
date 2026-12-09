<?php

namespace App\Services;

use App\Models\DonorOrganization;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class DonorOrganizationService
{
    public const DISK = 'donor_documents';

    public const DOCUMENTS = ['registration_document', 'identity_front', 'identity_back'];

    public function __construct(private readonly PrivateRegistrationDocuments $privateDocuments)
    {
    }

    public function save(User $user, array $data, bool $applicant): DonorOrganization
    {
        $disk = Storage::disk(self::DISK);
        $newPaths = [];

        try {
            // Lock the owner so simultaneous first submissions cannot create two organizations.
            return DB::transaction(function () use ($user, $data, $disk, $applicant, &$newPaths) {
                $owner = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                abort_if($owner->is_deleted || $owner->role !== 'restaurant', 403);
                $organization = $owner->donorOrganization()->firstOrNew();
                if ($applicant) {
                    abort_if($owner->password !== $user->password || $owner->email !== $user->email, 401);
                    abort_if($organization->review_status === DonorOrganization::APPROVED, 403);
                } else {
                    abort_unless($organization->canDonate(), 403, 'An approved and active donor account is required.');
                }
                $expectedVersion = isset($data['version']) ? (int) $data['version'] : null;
                abort_if($expectedVersion !== null && $expectedVersion !== ($organization->workflow_version ?? 0),
                    409, 'This registration has changed. Reload it and try again.');
                abort_if($organization->exists && !$organization->canSubmit(),
                    409, 'This registration cannot be updated in its current state.');
                $missing = [];

                foreach (self::DOCUMENTS as $document) {
                    $path = $organization->getAttribute($document.'_path');
                    if (!isset($data[$document]) && (!$path || !$disk->exists($path))) {
                        $missing[$document] = __('validation.required', ['attribute' => str_replace('_', ' ', $document)]);
                    }
                }
                if ($missing) {
                    throw ValidationException::withMessages($missing);
                }

                $organization->fill(Arr::only($data, $organization->getFillable()));
                $documents = Arr::only($data, self::DOCUMENTS);
                if ($organization->canDonate() && !$organization->isDirty() && !$documents) {
                    return $organization;
                }

                if ($organization->exists) {
                    $this->archive($organization);
                }

                $this->privateDocuments->store(self::DISK, $organization, (string) $owner->id, $documents, $newPaths);

                $organization->review_status = DonorOrganization::PENDING;
                $organization->is_active = false;
                $organization->status_reason = null;
                $organization->workflow_version = ($organization->workflow_version ?? 0) + 1;
                $organization->submitted_at = now();
                $organization->reviewed_at = null;
                $organization->reviewed_by = null;
                $organization->save();
                $owner->tokens()->delete();

                return $organization;
            });
        } catch (ValidationException|ModelNotFoundException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->privateDocuments->removeFailedUploads(self::DISK, $newPaths);
            // Exception messages from the database and filesystem may contain private information.
            Log::warning('Could not save donor organization details.', ['exception_type' => $exception::class]);
            throw new HttpResponseException(response()->json([
                'message' => 'Could not save the organization information. Please try again.',
            ], 503));
        }
    }

    public function archive(DonorOrganization $organization): void
    {
        DB::table('donor_organization_revisions')->insert([
            'donor_organization_id' => $organization->getKey(),
            'workflow_version' => $organization->workflow_version,
            'snapshot' => Crypt::encryptString(json_encode($organization->getRawOriginal(), JSON_THROW_ON_ERROR)),
            'archived_at' => now(),
        ]);
    }

    public function details(?DonorOrganization $organization): ?array
    {
        if (!$organization) {
            return null;
        }

        $details = $organization->only($organization->getFillable());
        foreach (DonorOrganization::LEGACY_FIELDS as $legacy => $field) {
            $details[$legacy] = $details[$field];
        }

        return $details + [
            'donor_id' => $organization->getKey(),
            'is_verified' => $organization->is_verified,
            'documents' => $this->documents($organization),
        ];
    }

    public function documents(DonorOrganization $organization): array
    {
        return $this->privateDocuments->available(self::DISK, $organization, self::DOCUMENTS);
    }

    public function download(?DonorOrganization $organization, string $document)
    {
        abort_unless(in_array($document, self::DOCUMENTS, true), 404);

        return $this->privateDocuments->download(self::DISK, $organization, $document);
    }
}
