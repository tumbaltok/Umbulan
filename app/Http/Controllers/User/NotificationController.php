<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Car\PengajuanCar;
use App\Models\Cuti\PengajuanCuti;
use App\Models\Mpr\PengajuanMpr;
use App\Models\User\PushSubscription;
use App\Services\ApprovalRoutingService;
use App\Services\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class NotificationController extends Controller
{
    public function feed(Request $request, ApprovalRoutingService $routingService): JsonResponse
    {
        $user = Auth::user();
        $notifications = $user->notifications()
            ->latest()
            ->limit(10)
            ->get()
            ->map(function ($notif) {
                $data = is_array($notif->data) ? $notif->data : [];
                $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];

                return [
                    'id' => (string) $notif->id,
                    'title' => (string) ($data['title'] ?? 'Notifikasi Portal'),
                    'body' => (string) ($data['body'] ?? ''),
                    'url' => WebPushService::resolveTargetUrl($meta),
                    'module' => (string) ($meta['module'] ?? ''),
                    'status' => (string) ($meta['status'] ?? ''),
                    'tahap' => $meta['tahap'] ?? null,
                    'is_read' => $notif->read_at !== null,
                    'created_at_human' => $notif->created_at?->diffForHumans() ?? 'Baru saja',
                    'created_ts' => $notif->created_at?->timestamp ?? time(),
                ];
            })
            ->values();

        $pendingCounts = ['cuti' => 0, 'car' => 0, 'mpr' => 0];
        if ((int) ($user->level ?? 3) <= 2) {
            $pendingCounts = [
                'cuti' => $routingService->applyPendingApprovalScope(PengajuanCuti::query(), $user, 'cuti')->count(),
                'car' => $routingService->applyPendingApprovalScope(PengajuanCar::query(), $user, 'car')->count(),
                'mpr' => $routingService->applyPendingApprovalScope(PengajuanMpr::query(), $user, 'mpr')->count(),
            ];
        }

        return response()->json([
            'unread_count' => $user->unreadNotifications()->count(),
            'pending_counts' => $pendingCounts,
            'items' => $notifications,
        ]);
    }

    public function markRead(Request $request, string $id): JsonResponse|RedirectResponse
    {
        $user = Auth::user();
        $notification = $user->notifications()->where('id', $id)->first();
        if ($notification && $notification->read_at === null) {
            $notification->markAsRead();
        }

        if ($request->expectsJson() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'unread_count' => $user->unreadNotifications()->count(),
            ]);
        }

        $meta = is_array($notification?->data['meta'] ?? null) ? $notification->data['meta'] : [];

        return redirect(WebPushService::resolveTargetUrl($meta));
    }

    public function markAllRead(Request $request): JsonResponse|RedirectResponse
    {
        $user = Auth::user();
        $user->unreadNotifications->markAsRead();

        if ($request->expectsJson() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'unread_count' => 0,
            ]);
        }

        return redirect()->back()->with('success', 'Semua notifikasi telah ditandai dibaca.');
    }

    public function vapidPublicKey(WebPushService $webPushService): JsonResponse
    {
        $keys = $webPushService->getVapidKeys();

        return response()->json([
            'publicKey' => $keys['publicKey'],
        ]);
    }

    public function subscribe(Request $request, WebPushService $webPushService): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'url', 'max:2048'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'contentEncoding' => ['nullable', 'string', 'in:aes128gcm'],
            'is_standalone' => ['nullable', 'boolean'],
        ]);

        $endpoint = (string) $validated['endpoint'];
        if (!$webPushService->isAllowedEndpoint($endpoint)) {
            return response()->json([
                'success' => false,
                'message' => 'Endpoint Web Push tidak valid atau diblokir.',
            ], 422);
        }

        $pubRaw = $webPushService->base64UrlDecode((string) $validated['keys']['p256dh']);
        $authRaw = $webPushService->base64UrlDecode((string) $validated['keys']['auth']);
        if (strlen($pubRaw) !== 65 || ord($pubRaw[0]) !== 0x04 || strlen($authRaw) !== 16) {
            return response()->json([
                'success' => false,
                'message' => 'Kunci enkripsi perangkat Web Push tidak valid.',
            ], 422);
        }

        $user = Auth::user();
        $subscription = PushSubscription::updateOrCreate(
            ['endpoint_hash' => hash('sha256', $endpoint)],
            [
                'user_id' => $user->id,
                'endpoint' => $endpoint,
                'public_key' => (string) $validated['keys']['p256dh'],
                'auth_token' => (string) $validated['keys']['auth'],
                'content_encoding' => (string) ($validated['contentEncoding'] ?? 'aes128gcm'),
                'user_agent' => substr((string) $request->userAgent(), 0, 512) ?: null,
                'is_standalone' => (bool) ($validated['is_standalone'] ?? false),
                'last_used_at' => now(),
            ]
        );

        return response()->json([
            'success' => true,
            'id' => $subscription->id,
        ]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:2048'],
        ]);

        PushSubscription::where('user_id', Auth::id())
            ->where('endpoint_hash', hash('sha256', (string) $validated['endpoint']))
            ->delete();

        return response()->json(['success' => true]);
    }
}
