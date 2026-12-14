(function () {
    'use strict';

    if (window.__metaPwaInitialized) {
        return;
    }
    window.__metaPwaInitialized = true;

    let deferredInstallPrompt = null;
    let swRegistration = null;
    let refreshingOnControllerChange = false;
    let offlineHideTimer = null;

    function isStandaloneMode() {
        return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    }

    function syncThemeColorMeta() {
        const meta = document.getElementById('pwaThemeColorMeta');
        if (!meta) return;
        const isDark = document.documentElement.classList.contains('dark');
        meta.setAttribute('content', isDark ? '#0f172a' : '#0284c7');
    }

    function syncInstallButtons() {
        const buttons = document.querySelectorAll('[data-pwa-install-btn]');
        const canInstall = Boolean(deferredInstallPrompt) && !isStandaloneMode();

        buttons.forEach((btn) => {
            if (canInstall) {
                btn.classList.remove('hidden');
                btn.classList.add('inline-flex');
            } else {
                btn.classList.add('hidden');
                btn.classList.remove('inline-flex');
            }

            if (!btn.dataset.pwaBound) {
                btn.dataset.pwaBound = '1';
                btn.addEventListener('click', handleInstallClick);
            }
        });
    }

    async function handleInstallClick() {
        if (!deferredInstallPrompt) return;
        const promptEvent = deferredInstallPrompt;
        deferredInstallPrompt = null;
        syncInstallButtons();

        try {
            await promptEvent.prompt();
            await promptEvent.userChoice;
        } catch (_) {
            // Abaikan jika browser membatalkan dialog instalasi
        }
    }

    function ensureBannerHost() {
        let host = document.getElementById('pwaBannerHost');
        if (!host && document.body) {
            host = document.createElement('div');
            host.id = 'pwaBannerHost';
            host.setAttribute('aria-live', 'polite');
            host.style.cssText = 'position:fixed;bottom:1rem;right:1rem;z-index:9999;display:flex;flex-direction:column;gap:0.5rem;max-width:22rem;pointer-events:none;';
            document.body.appendChild(host);
        }
        return host;
    }

    function showConnectionPill(online) {
        const host = ensureBannerHost();
        if (!host) return;

        if (offlineHideTimer) {
            clearTimeout(offlineHideTimer);
            offlineHideTimer = null;
        }

        let pill = document.getElementById('pwaConnectionPill');
        if (!pill) {
            pill = document.createElement('div');
            pill.id = 'pwaConnectionPill';
            pill.style.cssText = 'pointer-events:auto;border-radius:0.875rem;padding:0.65rem 0.9rem;font-size:0.8rem;font-weight:700;display:flex;align-items:center;gap:0.5rem;box-shadow:0 10px 25px -8px rgba(15,23,42,0.35);transition:opacity 0.2s ease;';
            host.appendChild(pill);
        }

        if (!online) {
            pill.style.background = '#78350f';
            pill.style.color = '#fef3c7';
            pill.style.border = '1px solid #f59e0b';
            pill.innerHTML = '<span style="width:8px;height:8px;border-radius:50%;background:#fbbf24;flex-shrink:0;"></span><span>Mode Offline — Koneksi jaringan terputus</span>';
        } else {
            pill.style.background = '#064e3b';
            pill.style.color = '#d1fae5';
            pill.style.border = '1px solid #10b981';
            pill.innerHTML = '<span style="width:8px;height:8px;border-radius:50%;background:#34d399;flex-shrink:0;"></span><span>Terhubung kembali ke portal</span>';
            offlineHideTimer = setTimeout(() => {
                if (pill && pill.parentNode) {
                    pill.parentNode.removeChild(pill);
                }
            }, 3000);
        }
    }

    function showUpdateToast(waitingWorker) {
        const host = ensureBannerHost();
        if (!host || !waitingWorker) return;

        if (document.getElementById('pwaUpdateToast')) {
            return;
        }

        const toast = document.createElement('div');
        toast.id = 'pwaUpdateToast';
        toast.style.cssText = 'pointer-events:auto;background:#0f172a;color:#f8fafc;border:1px solid #0284c7;border-radius:0.875rem;padding:0.75rem 0.95rem;font-size:0.8rem;box-shadow:0 12px 30px -10px rgba(2,132,199,0.45);display:flex;align-items:center;justify-content:space-between;gap:0.75rem;';

        const textWrap = document.createElement('div');
        textWrap.innerHTML = '<div style="font-weight:700;">Pembaruan Portal Tersedia</div><div style="font-size:0.72rem;color:#cbd5e1;">Muat ulang untuk memakai versi terbaru.</div>';

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = 'Perbarui';
        btn.style.cssText = 'background:#0284c7;color:#fff;border:0;border-radius:0.6rem;padding:0.4rem 0.75rem;font-size:0.75rem;font-weight:700;cursor:pointer;flex-shrink:0;';
        btn.addEventListener('click', () => {
            btn.disabled = true;
            btn.textContent = 'Memuat...';
            waitingWorker.postMessage({ type: 'SKIP_WAITING' });
        });

        toast.appendChild(textWrap);
        toast.appendChild(btn);
        host.appendChild(toast);
    }

    function bindRegistrationUpdates(registration) {
        swRegistration = registration;

        if (registration.waiting && navigator.serviceWorker.controller) {
            showUpdateToast(registration.waiting);
        }

        registration.addEventListener('updatefound', () => {
            const installing = registration.installing;
            if (!installing) return;

            installing.addEventListener('statechange', () => {
                if (installing.state === 'installed' && navigator.serviceWorker.controller) {
                    showUpdateToast(installing);
                }
            });
        });
    }

    function registerServiceWorker() {
        if (!('serviceWorker' in navigator)) return;

        window.addEventListener('load', () => {
            navigator.serviceWorker
                .register('/sw.js', { scope: '/', updateViaCache: 'none' })
                .then((registration) => {
                    bindRegistrationUpdates(registration);
                })
                .catch(() => {
                    // Jangan ganggu alur aplikasi bila environment memblokir SW
                });
        });

        navigator.serviceWorker.addEventListener('controllerchange', () => {
            if (refreshingOnControllerChange) return;
            refreshingOnControllerChange = true;
            window.location.reload();
        });
    }

    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        deferredInstallPrompt = event;
        syncInstallButtons();
    });

    window.addEventListener('appinstalled', () => {
        deferredInstallPrompt = null;
        syncInstallButtons();
    });

    window.addEventListener('offline', () => showConnectionPill(false));
    window.addEventListener('online', () => showConnectionPill(true));

    document.addEventListener('DOMContentLoaded', () => {
        syncThemeColorMeta();
        syncInstallButtons();
        if (!navigator.onLine) {
            showConnectionPill(false);
        }
    });

    document.addEventListener('turbo:load', () => {
        syncThemeColorMeta();
        syncInstallButtons();
        if (swRegistration) {
            swRegistration.update().catch(() => {});
        }
    });

    const themeObserver = new MutationObserver(() => syncThemeColorMeta());
    themeObserver.observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['class'],
    });

    registerServiceWorker();
})();
