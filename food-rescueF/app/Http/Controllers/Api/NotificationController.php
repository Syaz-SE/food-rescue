<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'filter' => ['nullable', Rule::in(['all', 'unread', 'read'])],
            'category' => ['nullable', 'string', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
        ]);

        $user = $request->user();
        $filter = $filters['filter'] ?? 'all';
        $perPage = (int) ($filters['per_page'] ?? 20);

        try {
            $query = $user->notifications()->latest()->orderByDesc('id');

            if ($filter === 'unread') {
                $query->whereNull('read_at');
            } elseif ($filter === 'read') {
                $query->whereNotNull('read_at');
            }

            if (!empty($filters['category'])) {
                $category = $filters['category'];
                $query->where('data', 'like', '%"category":"'.str_replace(['%', '_'], ['\%', '\_'], $category).'"%');
            }

            $paginator = $query->paginate($perPage);
            $notifications = $paginator->getCollection()
                ->map(fn (DatabaseNotification $n) => $this->format($n))
                ->values();

            $unreadCount = $user->unreadNotifications()->count();

            return response()->json([
                'unread_count' => $unreadCount,
                'notifications' => $notifications,
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'filter' => $filter,
            ], headers: ['Cache-Control' => 'private, no-store']);
        } catch (QueryException $e) {
            if (!Schema::hasTable('notifications')) {
                return response()->json([
                    'unread_count' => 0,
                    'notifications' => [],
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'filter' => $filter,
                ], headers: ['Cache-Control' => 'private, no-store']);
            }
            throw $e;
        }
    }

    public function show(Request $request, string $id)
    {
        $notification = $request->user()->notifications()->where('id', $id)->firstOrFail();

        return response()->json(
            $this->format($notification),
            headers: ['Cache-Control' => 'private, no-store']
        );
    }

    public function markRead(Request $request, string $id)
    {
        $notification = $request->user()->notifications()->where('id', $id)->firstOrFail();
        if ($notification->read_at === null) {
            $notification->markAsRead();
        }

        return response()->json([
            'ok' => true,
            'id' => $notification->id,
            'read_at' => optional($notification->read_at)->toIso8601String(),
            'unread_count' => $request->user()->unreadNotifications()->count(),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function markAllRead(Request $request)
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json([
            'ok' => true,
            'unread_count' => 0,
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function format(DatabaseNotification $n): array
    {
        $data = is_array($n->data) ? $n->data : [];

        return [
            'id' => $n->id,
            'type' => $data['type'] ?? $n->type,
            'category' => $data['category'] ?? 'general',
            'title_ar' => $data['title_ar'] ?? null,
            'title_en' => $data['title_en'] ?? null,
            'message_ar' => $data['message_ar'] ?? null,
            'message_en' => $data['message_en'] ?? null,
            'action_url' => $data['action_url'] ?? null,
            'data' => $data,
            'read_at' => optional($n->read_at)->toIso8601String(),
            'created_at' => optional($n->created_at)->toIso8601String(),
        ];
    }
}
