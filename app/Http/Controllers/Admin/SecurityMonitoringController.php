<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SecurityEvent;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SecurityMonitoringController extends Controller
{
    /**
     * Menampilkan dashboard Monitoring Keamanan SIEM/SOAR dan jejak Audit Trail.
     */
    public function index(Request $request)
    {
        $severity = $request->input('severity');
        $eventType = $request->input('event_type');
        $status = $request->input('status', 'all');
        $search = trim((string) $request->input('q', ''));
        $tab = $request->input('tab', 'events');

        $eventQuery = SecurityEvent::with(['user:id,name,email,level', 'resolver:id,name'])
            ->orderByDesc('created_at');

        if ($severity && in_array($severity, ['info', 'low', 'medium', 'high', 'critical'], true)) {
            $eventQuery->where('severity', $severity);
        }

        if ($eventType) {
            $eventQuery->where('event_type', $eventType);
        }

        if ($status === 'unresolved') {
            $eventQuery->whereNull('resolved_at');
        } elseif ($status === 'resolved') {
            $eventQuery->whereNotNull('resolved_at');
        }

        if ($search !== '') {
            $eventQuery->where(function ($q) use ($search) {
                $q->where('summary', 'like', "%{$search}%")
                    ->orWhere('ip_address', 'like', "%{$search}%")
                    ->orWhere('event_type', 'like', "%{$search}%")
                    ->orWhere('path', 'like', "%{$search}%");
            });
        }

        $events = $eventQuery->paginate(20)->withQueryString();

        $auditLogs = AuditLog::with('user:id,name,email,level')
            ->orderByDesc('created_at')
            ->paginate(20, ['*'], 'audit_page')
            ->withQueryString();

        $since24h = Carbon::now()->subHours(24);
        $since7d = Carbon::now()->subDays(7);

        $stats = [
            'events_24h' => SecurityEvent::where('created_at', '>=', $since24h)->count(),
            'high_unresolved' => SecurityEvent::whereIn('severity', ['high', 'critical'])->whereNull('resolved_at')->count(),
            'blocked_403_7d' => SecurityEvent::where('status_code', 403)->where('created_at', '>=', $since7d)->count(),
            'audit_logs_7d' => AuditLog::where('created_at', '>=', $since7d)->count(),
        ];

        $eventTypes = SecurityEvent::select('event_type')
            ->distinct()
            ->orderBy('event_type')
            ->pluck('event_type');

        return view('admin.security.index', compact(
            'events',
            'auditLogs',
            'stats',
            'eventTypes',
            'severity',
            'eventType',
            'status',
            'search',
            'tab'
        ));
    }

    /**
     * Menandai event insiden keamanan sebagai sudah ditangani (resolved) oleh Administrator.
     */
    public function resolve(Request $request, int $id): RedirectResponse
    {
        $user = Auth::user();
        if (!$user || !$user->isLevel1()) {
            abort(403, 'Hanya Administrator Level 1 yang dapat menyelesaikan status insiden keamanan.');
        }

        $event = SecurityEvent::findOrFail($id);
        $event->update([
            'resolved_at' => now(),
            'resolved_by' => $user->id,
        ]);

        return redirect()->back()->with('success', "Insiden #{$event->id} ({$event->event_type}) ditandai selesai ditangani.");
    }
}
