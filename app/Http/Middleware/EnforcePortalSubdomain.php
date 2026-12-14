<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforcePortalSubdomain
{
    /**
     * Memastikan seluruh akses web ERP dilayani melalui subdomain portal (karyawan.umbulan.site).
     * Mengalihkan host non-portal ke subdomain portal, sambil tetap aman di localhost, aset PWA, dan health-check.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $mode = strtolower((string) config('app.portal_subdomain_mode', 'auto'));
        if ($mode === 'off') {
            return $next($request);
        }

        // Abaikan aset PWA inti dan health-check agar selalu dapat diakses lintas host / saat fallback offline
        if ($request->is('up', 'manifest.webmanifest', 'sw.js', 'offline.html')) {
            return $next($request);
        }

        $portalDomain = strtolower(trim((string) config('app.portal_domain', 'karyawan.umbulan.site')));
        if ($portalDomain === '') {
            return $next($request);
        }

        $host = strtolower($request->getHost());
        $isPortalHost = ($host === $portalDomain) || str_starts_with($host, 'karyawan.');
        if ($isPortalHost) {
            return $next($request);
        }

        $apexDomain = $this->extractApexDomain($portalDomain);
        $isApexHost = $apexDomain !== null
            && ($host === $apexDomain || $host === 'www.' . $apexDomain);

        $isLocalDevHost = in_array($host, ['localhost', '127.0.0.1', '::1'], true);

        if ($isApexHost || ($mode === 'strict' && !$isLocalDevHost)) {
            $scheme = $request->getScheme();
            $port = $request->getPort();
            $portSuffix = (($scheme === 'http' && $port !== 80) || ($scheme === 'https' && $port !== 443))
                ? ':' . $port
                : '';

            $targetUrl = "{$scheme}://{$portalDomain}{$portSuffix}" . $request->getRequestUri();

            return redirect()->away(
                $targetUrl,
                ($request->isMethod('GET') || $request->isMethod('HEAD')) ? 302 : 307
            );
        }

        return $next($request);
    }

    private function extractApexDomain(string $portalDomain): ?string
    {
        if (substr_count($portalDomain, '.') < 2) {
            return null;
        }

        $dotPos = strpos($portalDomain, '.');

        return $dotPos !== false ? substr($portalDomain, $dotPos + 1) : null;
    }
}
