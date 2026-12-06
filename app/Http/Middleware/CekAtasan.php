<?php

namespace App\Http\Middleware;

use App\Models\User\User;
use App\Services\SecurityTelemetryService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class CekAtasan
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }

        /** @var User $user */
        $user = Auth::user();

        $roles = $user->roles;

        // Jika tidak punya role di pivot maupun kolom role_id, tolak akses
        if ($roles->isEmpty() && ! $user->role) {
            app(SecurityTelemetryService::class)->record(
                'unauthorized_admin_access',
                'medium',
                "User ID {$user->id} ditolak mengakses area admin karena tidak memiliki role valid.",
                ['request' => $request, 'user_id' => $user->id, 'status_code' => 403, 'soar_action' => 'blocked_403']
            );
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => 'Akun Anda tidak memiliki role yang valid!'], 403);
            }
            return redirect()->route('dashboard')->with('error', 'Akun Anda tidak memiliki role yang valid!');
        }

        // Evaluasi Hak Akses 100% Berbasis users.level
        $level = (int) ($user->level ?? 3);

        // Level 1 = Full Akses Administrator (Bypass Semua Operasi)
        if ($level === 1) {
            return $next($request);
        }

        // Level > 2 (Level 3, dst) Ditolak dari Area Administrator
        if ($level > 2) {
            app(SecurityTelemetryService::class)->record(
                'unauthorized_admin_access',
                'high',
                "Percobaan akses tidak sah ke area administrator oleh User ID {$user->id} (Level {$level}).",
                ['request' => $request, 'user_id' => $user->id, 'status_code' => 403, 'soar_action' => 'blocked_403']
            );
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => 'Anda tidak memiliki hak akses ke area administrator!'], 403);
            }
            return redirect()->route('dashboard')->with('error', 'Anda tidak memiliki hak akses ke halaman administrator!');
        }

        // Level 2 = Monitoring / Read-Only (Kecuali untuk Rute Persetujuan)
        if ($level === 2 && in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'])) {
            $isApprovalRoute = $request->routeIs('admin.persetujuan.*') || $request->routeIs('api.approvals.*');

            if (! $isApprovalRoute) {
                app(SecurityTelemetryService::class)->record(
                    'unauthorized_write_attempt',
                    'medium',
                    "User Level 2 (ID {$user->id}) mencoba aksi tulis non-approval ({$request->method()}).",
                    ['request' => $request, 'user_id' => $user->id, 'status_code' => 403, 'soar_action' => 'blocked_403']
                );
                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json(['message' => 'Akun Anda hanya memiliki akses Monitoring (Read-Only)!'], 403);
                }

                return redirect()->back()->with('error', 'Aksi ditolak: Akun Anda hanya memiliki hak akses Read-Only (Monitoring)!');
            }
        }

        return $next($request);
    }
}
