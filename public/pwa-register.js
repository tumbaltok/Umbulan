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
    let pushSyncInFlight = null;

    function isStandaloneMode() {
        return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    }

    function isMobileViewport() {
        return window.matchMedia('(max-width: 767px)').matches;
    }

    function syncStandaloneClasses() {
        const standalone = isStandaloneMode();
        const mobile = isMobileViewport();
        document.documentElement.classList.toggle('pwa-standalone', standalone);
        document.documentElement.classList.toggle('pwa-standalone-mobile', standalone && mobile);

        const host = document.getElementById('pwaBannerHost');
        if (host) {
            host.style.bottom = (standalone && mobile) ? '5.25rem' : '1rem';
        }
    }

    function isAuthenticatedPortal() {
        return Boolean(document.querySelector('meta[name="umbulan-auth"]'));
    }

    function getCsrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        const rawData = window.atob(base64);
        const outputArray = new Uint8Array(rawData.length);
        for (let i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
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

    function syncPushUiState() {
        const supported = isAuthenticatedPortal() && ('serviceWorker' in navigator) && ('PushManager' in window) && ('Notification' in window);
        const perm = supported ? Notification.permission : 'unsupported';

        document.querySelectorAll('[data-push-enable-btn]').forEach((btn) => {
            if (!supported || perm === 'granted') {
                btn.classList.add('hidden');
                btn.classList.remove('inline-flex', 'flex');
            } else {
                btn.classList.remove('hidden');
                if (btn.dataset.pushBtnDisplay === 'flex') {
                    btn.classList.add('flex');
                } else {
                    btn.classList.add('inline-flex');
                }
            }

            if (!btn.dataset.pushBound) {
                btn.dataset.pushBound = '1';
                btn.addEventListener('click', () => {
                    window.enablePortalPushNotifications();
                });
            }
        });

        document.querySelectorAll('[data-push-status-badge]').forEach((el) => {
            if (!supported) {
                el.textContent = 'Tidak Didukung';
            } else if (perm === 'granted') {
                el.textContent = 'Aktif di Perangkat';
            } else if (perm === 'denied') {
                el.textContent = 'Diblokir Browser';
            } else {
                el.textContent = 'Belum Aktif';
            }
        });
    }

    function showPushOptInToast() {
        if (!isAuthenticatedPortal() || !isStandaloneMode()) return;
        if (!('Notification' in window) || !('PushManager' in window) || Notification.permission !== 'default') return;
        if (sessionStorage.getItem('umbulan_push_banner_dismissed') === '1') return;

        const host = ensureBannerHost();
        if (!host || document.getElementById('pwaPushOptInToast')) return;

        const card = document.createElement('div');
        card.id = 'pwaPushOptInToast';
        card.style.cssText = 'pointer-events:auto;background:#0f172a;color:#f8fafc;border:1px solid #0ea5e9;border-radius:1rem;padding:0.8rem 0.95rem;font-size:0.78rem;box-shadow:0 14px 30px -10px rgba(2,132,199,0.5);display:flex;align-items:center;justify-content:space-between;gap:0.75rem;';

        const info = document.createElement('div');
        info.innerHTML = '<div style="font-weight:800;">Aktifkan Notifikasi HP</div><div style="font-size:0.72rem;color:#cbd5e1;">Terima notif real-time pengajuan &amp; persetujuan Cuti, CAR, dan MPR.</div>';

        const actions = document.createElement('div');
        actions.style.cssText = 'display:flex;align-items:center;gap:0.4rem;flex-shrink:0;';

        const allowBtn = document.createElement('button');
        allowBtn.type = 'button';
        allowBtn.textContent = 'Aktifkan';
        allowBtn.style.cssText = 'background:#0284c7;color:#fff;border:0;border-radius:0.6rem;padding:0.42rem 0.75rem;font-size:0.74rem;font-weight:700;cursor:pointer;';
        allowBtn.addEventListener('click', async () => {
            allowBtn.disabled = true;
            await window.enablePortalPushNotifications();
            if (card.parentNode) card.parentNode.removeChild(card);
        });

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.textContent = 'Nanti';
        closeBtn.style.cssText = 'background:transparent;color:#94a3b8;border:1px solid #334155;border-radius:0.6rem;padding:0.42rem 0.6rem;font-size:0.72rem;font-weight:600;cursor:pointer;';
        closeBtn.addEventListener('click', () => {
            sessionStorage.setItem('umbulan_push_banner_dismissed', '1');
            if (card.parentNode) card.parentNode.removeChild(card);
        });

        actions.appendChild(allowBtn);
        actions.appendChild(closeBtn);
        card.appendChild(info);
        card.appendChild(actions);
        host.appendChild(card);
    }

    async function syncPushSubscription(requestPermission = false) {
        if (pushSyncInFlight) return pushSyncInFlight;

        pushSyncInFlight = (async () => {
            try {
                if (!isAuthenticatedPortal() || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
                    return { ok: false, reason: 'unsupported' };
                }

                let permission = Notification.permission;
                if (permission === 'default' && requestPermission) {
                    permission = await Notification.requestPermission();
                }

                syncPushUiState();

                if (permission !== 'granted') {
                    return { ok: false, reason: permission };
                }

                const reg = swRegistration || await navigator.serviceWorker.ready;
                if (!reg || !reg.pushManager) {
                    return { ok: false, reason: 'no-sw' };
                }

                let sub = await reg.pushManager.getSubscription();
                if (!sub) {
                    const keyRes = await fetch('/notifications/vapid-public-key', {
                        credentials: 'same-origin',
                        headers: { 'Accept': 'application/json' },
                    });
                    if (!keyRes.ok) {
                        return { ok: false, reason: 'vapid-error' };
                    }
                    const keyJson = await keyRes.json();
                    if (!keyJson || !keyJson.publicKey) {
                        return { ok: false, reason: 'empty-vapid' };
                    }

                    sub = await reg.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: urlBase64ToUint8Array(keyJson.publicKey),
                    });
                }

                const subJson = sub.toJSON();
                if (!subJson || !subJson.endpoint || !subJson.keys || !subJson.keys.p256dh || !subJson.keys.auth) {
                    return { ok: false, reason: 'invalid-sub' };
                }

                const saveRes = await fetch('/notifications/push-subscribe', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    body: JSON.stringify({
                        endpoint: subJson.endpoint,
                        keys: subJson.keys,
                        contentEncoding: 'aes128gcm',
                        is_standalone: isStandaloneMode(),
                    }),
                });

                return { ok: saveRes.ok };
            } catch (_) {
                return { ok: false, reason: 'exception' };
            } finally {
                pushSyncInFlight = null;
            }
        })();

        return pushSyncInFlight;
    }

    window.enablePortalPushNotifications = async function () {
        const res = await syncPushSubscription(true);
        syncPushUiState();
        const optToast = document.getElementById('pwaPushOptInToast');
        if (optToast && optToast.parentNode && Notification.permission !== 'default') {
            optToast.parentNode.removeChild(optToast);
        }
        return res;
    };

    function bindRegistrationUpdates(registration) {
        swRegistration = registration;

        if (isAuthenticatedPortal() && ('Notification' in window) && Notification.permission === 'granted') {
            syncPushSubscription(false);
        }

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

        navigator.serviceWorker.addEventListener('message', (event) => {
            if (event.data && event.data.type === 'UMBULAN_PUSH_RECEIVED') {
                window.dispatchEvent(new CustomEvent('umbulan:push-received', {
                    detail: event.data.payload || {},
                }));
            }
        });
    }

    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        deferredInstallPrompt = event;
        syncInstallButtons();
    });

    window.addEventListener('appinstalled', () => {
        deferredInstallPrompt = null;
        syncStandaloneClasses();
        syncInstallButtons();
    });

    window.addEventListener('offline', () => showConnectionPill(false));
    window.addEventListener('online', () => showConnectionPill(true));
    window.addEventListener('resize', syncStandaloneClasses);
    window.addEventListener('orientationchange', syncStandaloneClasses);

    if (window.matchMedia) {
        const standaloneMq = window.matchMedia('(display-mode: standalone)');
        if (standaloneMq.addEventListener) {
            standaloneMq.addEventListener('change', syncStandaloneClasses);
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        syncStandaloneClasses();
        syncThemeColorMeta();
        syncInstallButtons();
        syncPushUiState();
        if (!navigator.onLine) {
            showConnectionPill(false);
        }
        if (isAuthenticatedPortal() && ('Notification' in window) && Notification.permission === 'granted') {
            syncPushSubscription(false);
        } else {
            showPushOptInToast();
        }
    });

    document.addEventListener('turbo:load', () => {
        syncStandaloneClasses();
        syncThemeColorMeta();
        syncInstallButtons();
        syncPushUiState();
        if (swRegistration) {
            swRegistration.update().catch(() => {});
        }
        if (isAuthenticatedPortal() && ('Notification' in window) && Notification.permission === 'granted') {
            syncPushSubscription(false);
        }
    });

    syncStandaloneClasses();

    const themeObserver = new MutationObserver(() => syncThemeColorMeta());
    themeObserver.observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['class'],
    });

    registerServiceWorker();
})();
