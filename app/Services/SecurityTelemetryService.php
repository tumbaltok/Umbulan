<?php

namespace App\Services;

use App\Models\SecurityEvent;
use App\Models\User\User;
use App\Notifications\PengajuanNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SecurityTelemetryService
{
    private const SEVERITY_LEVELS = ['info', 'low', 'medium', 'high', 'critical'];

    /**
     * Mencatat event keamanan terstruktur ke log SIEM JSON dan tabel database security_events,
     * serta menjalankan playbook SOAR dasar untuk alert otomatis pada anomali tinggi/kritis.
     */
    public function record(string $eventType, string $severity, string $summary, array $options = []): ?SecurityEvent
    {
        $normalizedSeverity = in_array(strtolower($severity), self::SEVERITY_LEVELS, true)
            ? strtolower($severity)
            : 'info';

        $request = $options['request'] ?? (app()->bound('request') ? request() : null);
        $userId = $options['user_id'] ?? Auth::id();
        $ipAddress = $options['ip_address'] ?? ($request instanceof Request ? $request->ip() : null);
        $userAgent = $options['user_agent'] ?? ($request instanceof Request ? $request->userAgent() : null);
        $method = $options['method'] ?? ($request instanceof Request ? $request->method() : null);
        $path = $options['path'] ?? ($request instanceof Request ? substr('/' . ltrim($request->path(), '/'), 0, 255) : null);
        $statusCode = $options['status_code'] ?? null;
        $requestId = $options['request_id']
            ?? ($request instanceof Request ? ($request->attributes->get('security_request_id') ?? $request->header('X-Request-Id')) : null)
            ?? (string) Str::uuid();
        $soarAction = $options['soar_action'] ?? null;

        $sanitizedContext = $this->sanitizeContext($options['context'] ?? []);

        $siemPayload = [
            'timestamp' => now('UTC')->toIso8601String(),
            'event_type' => $eventType,
            'severity' => $normalizedSeverity,
            'user_id' => $userId,
            'target_type' => $options['target_type'] ?? null,
            'target_id' => $options['target_id'] ?? null,
            'ip_address' => $ipAddress,
            'method' => $method,
            'path' => $path,
            'status_code' => $statusCode,
            'request_id' => $requestId,
            'soar_action' => $soarAction,
            'context' => $sanitizedContext,
        ];

        $this->writeSiemLog($normalizedSeverity, "[SIEM:{$eventType}] {$summary}", $siemPayload);

        $eventModel = null;
        try {
            if (Schema::hasTable('security_events')) {
                $eventModel = SecurityEvent::create([
                    'event_type' => substr($eventType, 0, 100),
                    'severity' => $normalizedSeverity,
                    'user_id' => $userId,
                    'target_type' => $options['target_type'] ?? null,
                    'target_id' => $options['target_id'] ?? null,
                    'ip_address' => $ipAddress ? substr((string) $ipAddress, 0, 45) : null,
                    'user_agent' => $userAgent ? substr((string) $userAgent, 0, 500) : null,
                    'method' => $method ? substr((string) $method, 0, 10) : null,
                    'path' => $path ? substr((string) $path, 0, 255) : null,
                    'status_code' => $statusCode,
                    'request_id' => $requestId,
                    'summary' => mb_substr($summary, 0, 500),
                    'context' => $sanitizedContext,
                    'soar_action' => $soarAction ? substr((string) $soarAction, 0, 100) : null,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('[SecurityTelemetryService] Gagal menyimpan security_events: ' . $e->getMessage());
        }

        if ($options['notify_admins'] ?? in_array($normalizedSeverity, ['high', 'critical'], true)) {
            $this->dispatchSoarAdminAlert($eventType, $normalizedSeverity, $summary, $ipAddress, $userId);
        }

        return $eventModel;
    }

    /**
     * Mencabut seluruh token Sanctum aktif milik pengguna (mis. pasca reset/ganti password atau mutasi privilege).
     */
    public function revokeAllUserTokens(User $user, string $reason, ?int $actorId = null): int
    {
        $revokedCount = $user->tokens()->count();
        if ($revokedCount > 0) {
            $user->tokens()->delete();
        }

        $this->record('tokens_revoked', 'medium', "Seluruh token API ({$revokedCount}) milik User ID {$user->id} dicabut ({$reason}).", [
            'user_id' => $actorId ?? $user->id,
            'target_type' => User::class,
            'target_id' => $user->id,
            'soar_action' => 'tokens_revoked',
            'context' => ['reason' => $reason, 'revoked_count' => $revokedCount],
            'notify_admins' => false,
        ]);

        return $revokedCount;
    }

    /**
     * Menyamarkan alamat email untuk mencegah kebocoran PII mentah ke log SIEM.
     */
    public function maskEmail(?string $email): ?string
    {
        if (empty($email)) {
            return null;
        }

        $parts = explode('@', trim($email), 2);
        if (count($parts) !== 2) {
            return '***';
        }

        [$local, $domain] = $parts;
        $prefix = mb_substr($local, 0, min(2, mb_strlen($local)));

        return "{$prefix}***@{$domain}";
    }

    protected function sanitizeContext(array $context): array
    {
        $sanitized = [];
        foreach ($context as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (in_array($lowerKey, ['password', 'password_confirmation', 'current_password', 'token', 'secret', 'otp'], true)) {
                $sanitized[$key] = '[REDACTED]';
            } elseif (str_contains($lowerKey, 'email') && is_string($value)) {
                $sanitized[$key] = $this->maskEmail($value);
            } elseif (is_array($value)) {
                $sanitized[$key] = $this->sanitizeContext($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    protected function writeSiemLog(string $severity, string $message, array $payload): void
    {
        try {
            $logger = Log::channel('security_siem');
            match ($severity) {
                'critical' => $logger->critical($message, $payload),
                'high' => $logger->error($message, $payload),
                'medium' => $logger->warning($message, $payload),
                default => $logger->info($message, $payload),
            };
        } catch (\Throwable) {
            Log::warning($message, $payload);
        }
    }

    protected function dispatchSoarAdminAlert(
        string $eventType,
        string $severity,
        string $summary,
        ?string $ipAddress,
        ?int $userId
    ): void {
        try {
            $throttleKey = 'soar_alert:' . md5($eventType . '|' . ($ipAddress ?? 'cli') . '|' . ($userId ?? 'guest'));
            if (!Cache::add($throttleKey, true, now()->addMinutes(5))) {
                return;
            }

            if (!Schema::hasTable('notifications') || !Schema::hasTable('users')) {
                return;
            }

            $admins = User::where('level', 1)->get(['id', 'name', 'email']);
            if ($admins->isEmpty()) {
                return;
            }

            $title = '[SOAR ALERT - ' . strtoupper($severity) . '] ' . $eventType;
            Notification::send($admins, new PengajuanNotification($title, $summary, [
                'category' => 'security_alert',
                'event_type' => $eventType,
                'severity' => $severity,
                'ip_address' => $ipAddress,
                'screen' => 'security_monitoring',
            ]));
        } catch (\Throwable $e) {
            Log::warning('[SOAR Alert] Gagal mengirim notifikasi admin: ' . $e->getMessage());
        }
    }
}
