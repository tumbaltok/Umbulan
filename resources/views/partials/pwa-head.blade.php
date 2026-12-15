{{-- Konfigurasi Web App Manifest, Ikon PWA & Service Worker --}}
<meta name="theme-color" content="#0284c7" id="pwaThemeColorMeta">
<meta name="application-name" content="META Umbulan">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="META Umbulan">
@auth
<meta name="umbulan-auth" content="1">
@endauth
<link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
<link rel="icon" type="image/png" sizes="192x192" href="{{ asset('icons/icon-192x192.png') }}">
<link rel="apple-touch-icon" sizes="180x180" href="{{ asset('icons/apple-touch-icon.png') }}">
<script src="{{ asset('pwa-register.js') }}" defer></script>
