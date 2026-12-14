<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml" lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
    <meta name="color-scheme" content="light" />
    <meta name="supported-color-schemes" content="light" />
    <title>Verifikasi Alamat Email - {{ config('app.name') }}</title>
    <style>
        @media only screen and (max-width: 600px) {
            .email-shell {
                padding: 18px 10px !important;
            }
            .email-card {
                width: 100% !important;
                border-radius: 16px !important;
            }
            .hero-header {
                padding: 26px 20px 22px 20px !important;
            }
            .content-cell {
                padding: 26px 20px !important;
            }
            .card-footer-cell {
                padding: 18px 20px !important;
            }
        }
        @media only screen and (max-width: 500px) {
            .verify-button {
                width: 100% !important;
                text-align: center !important;
            }
        }
    </style>
</head>
<body style="margin: 0; padding: 0; width: 100%; background-color: #f1f5f9; color: #334155; font-family: 'Plus Jakarta Sans', 'Segoe UI', -apple-system, BlinkMacSystemFont, Roboto, Helvetica, Arial, sans-serif; line-height: 1.6; -webkit-text-size-adjust: none;">
    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="width: 100%; margin: 0; padding: 0; background-color: #f1f5f9;">
        <tr>
            <td class="email-shell" align="center" style="padding: 36px 16px;">
                <table class="email-card" align="center" width="560" cellpadding="0" cellspacing="0" role="presentation" style="max-width: 560px; width: 100%; margin: 0 auto; background-color: #ffffff; border-radius: 20px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 14px 32px -10px rgba(2, 132, 199, 0.14), 0 4px 12px -4px rgba(15, 23, 42, 0.06);">
                    {{-- Hero Header dengan Logo IconFav --}}
                    <tr>
                        <td class="hero-header" align="center" style="background-color: #0369a1; background: linear-gradient(135deg, #0284c7 0%, #0369a1 52%, #082f49 100%); padding: 32px 28px 28px 28px; text-align: center;">
                            <table width="100%" cellpadding="0" cellspacing="0" role="presentation">
                                <tr>
                                    <td align="center">
                                        <table cellpadding="0" cellspacing="0" role="presentation" style="margin: 0 auto 14px auto;">
                                            <tr>
                                                <td align="center" style="width: 72px; height: 72px; background-color: #ffffff; border-radius: 9999px; padding: 8px; border: 3px solid rgba(186, 230, 253, 0.45); box-shadow: 0 10px 24px -6px rgba(8, 47, 73, 0.55);">
                                                    <a href="{{ config('app.url') }}" target="_blank" rel="noopener" style="display: block; text-decoration: none;">
                                                        <img src="{{ asset('images/iconfav.png') }}" alt="Logo PT META Adhya Tirta Umbulan" width="56" height="56" style="display: block; width: 56px; height: 56px; object-fit: contain; border-radius: 9999px; border: 0;" />
                                                    </a>
                                                </td>
                                            </tr>
                                        </table>
                                        <div style="font-size: 17px; font-weight: 800; color: #ffffff; letter-spacing: 0.02em; line-height: 1.3; margin: 0;">
                                            <a href="{{ config('app.url') }}" target="_blank" rel="noopener" style="color: #ffffff; text-decoration: none;">PT META ADHYA TIRTA UMBULAN</a>
                                        </div>
                                        <div style="font-size: 11px; font-weight: 700; color: #bae6fd; letter-spacing: 0.1em; text-transform: uppercase; margin-top: 6px;">
                                            Portal Layanan Terpadu Karyawan
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Isi Konten Utama --}}
                    <tr>
                        <td class="content-cell" style="background-color: #ffffff; padding: 32px 32px 28px 32px; text-align: left;">
                            <div style="display: inline-block; background-color: #e0f2fe; border: 1px solid #bae6fd; border-radius: 9999px; color: #0369a1; font-size: 11px; font-weight: 700; letter-spacing: 0.08em; margin-bottom: 14px; padding: 5px 12px; text-transform: uppercase;">
                                Konfirmasi Keamanan Akun
                            </div>

                            <h1 style="margin: 0 0 12px 0; font-size: 20px; font-weight: 800; letter-spacing: -0.02em; color: #0f172a; line-height: 1.35;">
                                Halo, {{ $user->name ?? 'Rekan Kerja' }}!
                            </h1>

                            <p style="margin: 0 0 14px 0; font-size: 14px; line-height: 1.65; color: #475569;">
                                Terima kasih telah mendaftarkan akun pada Portal Kepegawaian PT META Adhya Tirta Umbulan. Silakan klik tombol di bawah ini untuk memverifikasi alamat email dan mengaktifkan akses akun Anda:
                            </p>

                            {{-- Tombol Verifikasi --}}
                            <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 26px auto; text-align: center;">
                                <tr>
                                    <td align="center">
                                        <a href="{{ $verificationUrl }}" class="verify-button" target="_blank" rel="noopener" style="box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; border-radius: 14px; color: #ffffff; display: inline-block; font-size: 14px; font-weight: 700; letter-spacing: 0.01em; text-decoration: none; padding: 14px 32px; background-color: #0284c7; background: linear-gradient(135deg, #0284c7 0%, #0ea5e9 100%); border: 1px solid #0284c7; box-shadow: 0 8px 18px -4px rgba(2, 132, 199, 0.38);">
                                            Verifikasi Alamat Email
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            {{-- Catatan Keamanan & Masa Berlaku --}}
                            <div style="background-color: #f0f9ff; border-left: 4px solid #0284c7; border-radius: 10px; color: #0c4a6e; font-size: 12px; line-height: 1.6; margin: 22px 0; padding: 14px 16px;">
                                Tautan verifikasi ini berlaku selama <strong>{{ $expireMinutes }} menit</strong>. Jika Anda tidak membuat akun ini, tidak ada tindakan lebih lanjut yang diperlukan dan Anda dapat mengabaikan email ini.
                            </div>

                            {{-- Penutup --}}
                            <div style="border-top: 1px solid #f1f5f9; color: #334155; font-size: 13px; line-height: 1.6; margin-top: 18px; padding-top: 16px;">
                                Hormat Kami,<br />
                                <strong>Tim Portal Kepegawaian PT META Adhya Tirta Umbulan</strong>
                            </div>

                            {{-- Tautan Alternatif (Subcopy) --}}
                            <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin-top: 22px; width: 100%; border-collapse: separate;">
                                <tr>
                                    <td style="background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px 16px;">
                                        <p style="margin: 0 0 6px 0; font-size: 12px; line-height: 1.55; color: #64748b;">
                                            Jika tombol <strong>"Verifikasi Alamat Email"</strong> tidak berfungsi, salin dan tempel tautan di bawah ini ke peramban web Anda:
                                        </p>
                                        <p style="margin: 0; font-size: 12px; line-height: 1.55; word-break: break-all;">
                                            <a href="{{ $verificationUrl }}" target="_blank" rel="noopener" style="color: #0284c7; font-weight: 600; text-decoration: underline;">{{ $verificationUrl }}</a>
                                        </p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Footer Email --}}
                    <tr>
                        <td class="card-footer-cell" style="background-color: #f8fafc; border-top: 1px solid #e2e8f0; padding: 20px 28px; text-align: center;">
                            <p style="margin: 0 0 4px 0; color: #94a3b8; font-size: 11px; line-height: 1.65; text-align: center;">
                                &copy; {{ date('Y') }} <strong>PT META Adhya Tirta Umbulan</strong>. Seluruh Hak Cipta Dilindungi.
                            </p>
                            <p style="margin: 0; color: #94a3b8; font-size: 11px; line-height: 1.65; text-align: center;">
                                Sistem Otomasi Kepegawaian ERP &bull; Email ini dikirim secara otomatis, mohon tidak membalas email ini.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
