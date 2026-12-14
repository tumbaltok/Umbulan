<?php

namespace App\Providers;

use App\Models\Car\PengajuanCar;
use App\Models\Cuti\PengajuanCuti;
use App\Models\Mpr\PengajuanMpr;
use App\Services\ApprovalRoutingService;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mime\Email;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        View::composer(['layouts.app', 'partials.sidebar', 'dashboard.dashboardindex'], function ($view) {
            if (Auth::check()) {
                $atasan = Auth::user();
                $routingService = app(ApprovalRoutingService::class);

                $jumlahCuti = $routingService->applyPendingApprovalScope(PengajuanCuti::query(), $atasan, 'cuti')->count();
                $jumlahCar  = $routingService->applyPendingApprovalScope(PengajuanCar::query(), $atasan, 'car')->count();
                $jumlahMpr  = $routingService->applyPendingApprovalScope(PengajuanMpr::query(), $atasan, 'mpr')->count();

                $view->with([
                    'jumlahCuti' => $jumlahCuti,
                    'jumlahCar'  => $jumlahCar,
                    'jumlahMpr'  => $jumlahMpr,
                ]);
            }
        });

        VerifyEmail::toMailUsing(function (object $notifiable, string $verificationUrl): MailMessage {
            return (new MailMessage)
                ->subject('Verifikasi Alamat Email - PT META Adhya Tirta Umbulan')
                ->view('emails.verify-email', [
                    'user' => $notifiable,
                    'verificationUrl' => $verificationUrl,
                    'expireMinutes' => (int) config('auth.verification.expire', 60),
                ]);
        });

        // Sematkan gambar lokal (/images/*) sebagai inline CID attachment hanya saat
        // tidak berada di production atau URL masih lokal/non-HTTPS agar logo selalu
        // tampil saat development (.test/localhost) tanpa membebani email di production.
        Event::listen(MessageSending::class, function (MessageSending $event) {
            $message = $event->message;
            if (! $message instanceof Email) {
                return;
            }

            $html = $message->getHtmlBody();
            if (! is_string($html) || $html === '') {
                return;
            }

            $embedded = [];
            $updatedHtml = preg_replace_callback(
                '/(<img\b[^>]*\bsrc=)(["\'])(https?:\/\/[^"\']*\/images\/([A-Za-z0-9._-]+)(?:\?[^"\']*)?)\2/i',
                function (array $matches) use ($message, &$embedded) {
                    $imageUrl = $matches[3];
                    if (! $this->shouldEmbedEmailImage($imageUrl)) {
                        return $matches[0];
                    }

                    $filename = $matches[4];
                    $fullPath = public_path('images/' . $filename);
                    if (! is_file($fullPath)) {
                        return $matches[0];
                    }

                    $cidName = 'inline-' . $filename;
                    if (! isset($embedded[$cidName])) {
                        $mime = function_exists('mime_content_type') ? (mime_content_type($fullPath) ?: null) : null;
                        $message->embedFromPath($fullPath, $cidName, $mime);
                        $embedded[$cidName] = true;
                    }

                    return $matches[1] . $matches[2] . 'cid:' . $cidName . $matches[2];
                },
                $html
            );

            if (is_string($updatedHtml) && $updatedHtml !== $html && ! empty($embedded)) {
                $message->html($updatedHtml);
            }
        });
    }

    /**
     * Tentukan apakah gambar email perlu disematkan sebagai inline CID.
     * Di production dengan URL HTTPS publik, gambar dimuat via URL langsung.
     */
    private function shouldEmbedEmailImage(string $imageUrl): bool
    {
        if (! app()->isProduction()) {
            return true;
        }

        $parts = parse_url($imageUrl);
        if (! is_array($parts)) {
            return true;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'https') {
            return true;
        }

        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if ($host === '' || $host === 'localhost') {
            return true;
        }

        foreach (['.test', '.local', '.localhost', '.internal'] as $localSuffix) {
            if (str_ends_with($host, $localSuffix)) {
                return true;
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        return false;
    }
}

