<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Private Broadcast Channels
|--------------------------------------------------------------------------
| Each authenticated user may subscribe ONLY to their own private notification
| channel. Inactive, suspended, or soft-deleted accounts are denied access.
*/
Broadcast::channel('App.Models.User.{id}', function (User $user, int $id): bool {
    return (int) $user->id === (int) $id && !$user->is_deleted && !$user->trashed();
});
