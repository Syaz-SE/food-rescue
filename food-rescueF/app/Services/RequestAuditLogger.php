<?php

namespace App\Services;

use App\Models\FoodRequest;
use App\Models\RequestStatusHistory;
use App\Models\User;

class RequestAuditLogger
{
    public static function record(
        FoodRequest $request,
        string $eventType,
        ?string $fromStatus,
        string $toStatus,
        ?User $actor = null,
        ?string $notes = null,
        array $metadata = [],
        ?string $actorRoleOverride = null,
    ): RequestStatusHistory {
        return RequestStatusHistory::create([
            'request_id' => $request->id,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_id' => $actor?->id,
            'actor_role' => $actorRoleOverride ?? ($actor?->role ?? 'system'),
            'notes' => $notes,
            'metadata' => empty($metadata) ? null : $metadata,
            'created_at' => now(),
        ]);
    }
}
