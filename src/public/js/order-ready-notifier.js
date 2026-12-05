(function () {
    'use strict';

    let audioCtx = null;
    let wavUrlCache = null;
    let pendingChime = false;
    let swRegistration = null;
    let stopBgTicker = null;
    let titleFlashTimer = null;
    let pushSubscribeInFlight = {};
    const originalTitle = document.title;

    function createBackgroundTicker(callback, intervalMs) {
        let worker = null;
        let fallbackId = null;

        try {
            const blob = new Blob([
                'let id = setInterval(function(){ postMessage(1); }, ' + Number(intervalMs || 3500) + ');' +
                'onmessage = function(e){ if(e.data === "stop"){ clearInterval(id); close(); } };'
            ], { type: 'application/javascript' });
            const workerUrl = URL.createObjectURL(blob);
            worker = new Worker(workerUrl);
            worker.onmessage = function () {
                callback();
            };
        } catch (e) {
            fallbackId = setInterval(callback, intervalMs || 3500);
        }

        const onVis = function () {
            if (!document.hidden) {
                callback();
            }
        };
        document.addEventListener('visibilitychange', onVis);

        return function stop() {
            document.removeEventListener('visibilitychange', onVis);
            if (worker) {
                try {
                    worker.postMessage('stop');
                    worker.terminate();
                } catch (e) {}
                worker = null;
            }
            if (fallbackId) {
                clearInterval(fallbackId);
                fallbackId = null;
            }
        };
    }

    function getAudioCtx() {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return null;
        if (!audioCtx) {
            audioCtx = new Ctx();
        }
        return audioCtx;
    }

    function unlockAudio() {
        try {
            const ctx = getAudioCtx();
            if (ctx && ctx.state === 'suspended') {
                ctx.resume().then(function () {
                    if (pendingChime) {
                        pendingChime = false;
                        playReadySound(false);
                    }
                }).catch(function () {});
            } else if (pendingChime) {
                pendingChime = false;
                playReadySound(false);
            }
        } catch (e) {}
    }

    ['click', 'touchstart', 'pointerdown', 'keydown'].forEach(function (evt) {
        window.addEventListener(evt, unlockAudio, { passive: true });
    });

    // Prompt notification on explicit user click when tracking an active order
    window.addEventListener('click', function () {
        try {
            const hasActiveOrder =
                window.location.pathname.indexOf('/order/track') !== -1 ||
                window.location.pathname.indexOf('/order/invoice') !== -1 ||
                Boolean(localStorage.getItem('esa_last_order_code'));

            if (hasActiveOrder && 'Notification' in window && Notification.permission === 'default') {
                Notification.requestPermission().then(function (perm) {
                    window.dispatchEvent(new CustomEvent('esa-notification-permission-changed'));
                    if (perm === 'granted') {
                        const code = getActiveOrderCodeHint();
                        if (code) subscribeWebPushForOrder(code);
                    }
                }).catch(function () {});
            }
        } catch (e) {}
    }, { passive: true });

    window.addEventListener('focus', function () {
        stopTitleFlash();
    });

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/sw-notify.js').then(function (reg) {
            swRegistration = reg;
            if ('Notification' in window && Notification.permission === 'granted') {
                const code = getActiveOrderCodeHint();
                if (code) subscribeWebPushForOrder(code);
            }
        }).catch(function () {});
    }

    function getActiveOrderCodeHint() {
        try {
            const m = window.location.pathname.match(/\/order\/(?:track|invoice)\/([A-Za-z0-9_-]+)/);
            if (m && m[1]) return m[1];
            return localStorage.getItem('esa_last_order_code') || '';
        } catch (e) {
            return '';
        }
    }

    function urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - base64String.length % 4) % 4);
        const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        const rawData = window.atob(base64);
        const outputArray = new Uint8Array(rawData.length);
        for (let i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
    }

    async function subscribeWebPushForOrder(orderCode) {
        if (!orderCode) return;
        const cleanCode = String(orderCode).trim().toUpperCase();
        if (!cleanCode) return;

        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            return;
        }
        if (Notification.permission !== 'granted') {
            return;
        }
        if (pushSubscribeInFlight[cleanCode]) {
            return;
        }

        const syncedKey = 'esa_push_synced_' + cleanCode;
        try {
            if (sessionStorage.getItem(syncedKey) === '1') {
                return;
            }
        } catch (e) {}

        pushSubscribeInFlight[cleanCode] = true;
        try {
            const reg = swRegistration || await navigator.serviceWorker.ready;
            if (!reg || !reg.pushManager) return;

            let pubKey = '';
            try { pubKey = localStorage.getItem('esa_vapid_pub') || ''; } catch (e) {}
            if (!pubKey) {
                const keyRes = await fetch('/push/vapid-public-key', { headers: { 'Accept': 'application/json' } });
                if (!keyRes.ok) return;
                const keyData = await keyRes.json();
                pubKey = keyData && keyData.public_key ? keyData.public_key : '';
                if (!pubKey) return;
                try { localStorage.setItem('esa_vapid_pub', pubKey); } catch (e) {}
            }

            let subscription = await reg.pushManager.getSubscription();
            if (!subscription) {
                subscription = await reg.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: urlBase64ToUint8Array(pubKey)
                });
            }

            const res = await fetch('/push/subscribe', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    order_code: cleanCode,
                    subscription: subscription.toJSON()
                })
            });

            if (res.ok) {
                try { sessionStorage.setItem(syncedKey, '1'); } catch (e) {}
            }
        } catch (e) {
            // Silently fall back to worker polling + in-app/OS Notification
        } finally {
            delete pushSubscribeInFlight[cleanCode];
        }
    }

    function startTitleFlash(orderCode) {
        stopTitleFlash();
        if (!document.hidden) return;
        let toggle = false;
        titleFlashTimer = setInterval(function () {
            if (!document.hidden) {
                stopTitleFlash();
                return;
            }
            toggle = !toggle;
            document.title = toggle ? ('🔔 PESANAN SIAP! (' + orderCode + ')') : originalTitle;
        }, 1200);
    }

    function stopTitleFlash() {
        if (titleFlashTimer) {
            clearInterval(titleFlashTimer);
            titleFlashTimer = null;
            document.title = originalTitle;
        }
    }

    function buildBellWavUrl() {
        if (wavUrlCache) return wavUrlCache;
        try {
            const sampleRate = 22050;
            const duration = 1.65;
            const numSamples = Math.floor(sampleRate * duration);
            const buffer = new ArrayBuffer(44 + numSamples * 2);
            const view = new DataView(buffer);

            function writeStr(offset, str) {
                for (let i = 0; i < str.length; i++) {
                    view.setUint8(offset + i, str.charCodeAt(i));
                }
            }

            writeStr(0, 'RIFF');
            view.setUint32(4, 36 + numSamples * 2, true);
            writeStr(8, 'WAVE');
            writeStr(12, 'fmt ');
            view.setUint32(16, 16, true);
            view.setUint16(20, 1, true);
            view.setUint16(22, 1, true);
            view.setUint32(24, sampleRate, true);
            view.setUint32(28, sampleRate * 2, true);
            view.setUint16(32, 2, true);
            view.setUint16(34, 16, true);
            writeStr(36, 'data');
            view.setUint32(40, numSamples * 2, true);

            const notes = [
                { start: 0.00, len: 0.22, freq: 783.99 },
                { start: 0.18, len: 0.24, freq: 1046.50 },
                { start: 0.36, len: 0.42, freq: 1318.51 },
                { start: 0.82, len: 0.22, freq: 783.99 },
                { start: 1.00, len: 0.24, freq: 1046.50 },
                { start: 1.18, len: 0.45, freq: 1567.98 }
            ];

            for (let i = 0; i < numSamples; i++) {
                const t = i / sampleRate;
                let sample = 0;
                for (let n = 0; n < notes.length; n++) {
                    const note = notes[n];
                    if (t >= note.start && t <= note.start + note.len) {
                        const localT = t - note.start;
                        const env = Math.exp(-localT * 6.5) * Math.min(1, localT / 0.008);
                        sample += env * (
                            0.65 * Math.sin(2 * Math.PI * note.freq * localT) +
                            0.25 * Math.sin(2 * Math.PI * note.freq * 2 * localT)
                        );
                    }
                }
                const clamped = Math.max(-1, Math.min(1, sample * 0.78));
                view.setInt16(44 + i * 2, clamped * 32767, true);
            }

            wavUrlCache = URL.createObjectURL(new Blob([buffer], { type: 'audio/wav' }));
            return wavUrlCache;
        } catch (e) {
            return null;
        }
    }

    function playWebAudioBell(ctx, shortPreview) {
        const now = ctx.currentTime;
        const schedule = shortPreview
            ? [
                { t: 0.00, d: 0.18, f: 1046.50 },
                { t: 0.14, d: 0.32, f: 1318.51 }
            ]
            : [
                { t: 0.00, d: 0.24, f: 783.99 },
                { t: 0.18, d: 0.24, f: 1046.50 },
                { t: 0.36, d: 0.42, f: 1318.51 },
                { t: 0.84, d: 0.24, f: 783.99 },
                { t: 1.02, d: 0.24, f: 1046.50 },
                { t: 1.20, d: 0.48, f: 1567.98 }
            ];

        schedule.forEach(function (n) {
            const osc = ctx.createOscillator();
            const overtone = ctx.createOscillator();
            const gain = ctx.createGain();
            const overGain = ctx.createGain();

            osc.type = 'sine';
            osc.frequency.setValueAtTime(n.f, now + n.t);

            overtone.type = 'triangle';
            overtone.frequency.setValueAtTime(n.f * 2, now + n.t);

            gain.gain.setValueAtTime(0.001, now + n.t);
            gain.gain.linearRampToValueAtTime(0.45, now + n.t + 0.015);
            gain.gain.exponentialRampToValueAtTime(0.001, now + n.t + n.d);

            overGain.gain.setValueAtTime(0.001, now + n.t);
            overGain.gain.linearRampToValueAtTime(0.14, now + n.t + 0.015);
            overGain.gain.exponentialRampToValueAtTime(0.001, now + n.t + n.d * 0.8);

            osc.connect(gain);
            overtone.connect(overGain);
            gain.connect(ctx.destination);
            overGain.connect(ctx.destination);

            osc.start(now + n.t);
            overtone.start(now + n.t);
            osc.stop(now + n.t + n.d + 0.02);
            overtone.stop(now + n.t + n.d + 0.02);
        });
    }

    function playReadySound(shortPreview) {
        try {
            if (!shortPreview && navigator.vibrate) {
                navigator.vibrate([250, 120, 250, 120, 400]);
            }
        } catch (e) {}

        if (!shortPreview) {
            playWavFallback(true);
        }

        try {
            const ctx = getAudioCtx();
            if (ctx) {
                if (ctx.state === 'suspended') {
                    ctx.resume().then(function () {
                        playWebAudioBell(ctx, !!shortPreview);
                    }).catch(function () {
                        if (shortPreview) playWavFallback(false);
                    });
                    return;
                }
                playWebAudioBell(ctx, !!shortPreview);
                return;
            }
        } catch (e) {}

        if (shortPreview) playWavFallback(false);
    }

    function playWavFallback(quietIfWebAudioActive) {
        try {
            const url = buildBellWavUrl();
            if (!url) return;
            const audio = new Audio(url);
            audio.volume = quietIfWebAudioActive ? 0.9 : 1.0;
            const p = audio.play();
            if (p && typeof p.catch === 'function') {
                p.catch(function () {
                    pendingChime = true;
                });
            }
        } catch (e) {
            pendingChime = true;
        }
    }

    function showSystemNotification(order) {
        if (!('Notification' in window) || Notification.permission !== 'granted') {
            return;
        }

        const title = '🔔 Pesanan Siap Diambil! (' + order.order_code + ')';
        const outletName = order.outlet_name || order.outlet || 'Kantin Esa Corner';
        const options = {
            body: 'Pesanan Anda di ' + outletName + ' sudah matang! Silakan ambil di kasir/stan kantin.',
            icon: '/images/esa-logo.png',
            badge: '/images/esa-logo.png',
            tag: 'esa-ready-' + order.order_code,
            renotify: true,
            requireInteraction: true,
            vibrate: [250, 120, 250, 120, 400],
            data: { url: '/order/track/' + order.order_code }
        };

        if (swRegistration && typeof swRegistration.showNotification === 'function') {
            swRegistration.showNotification(title, options).catch(function () {
                fallbackWindowNotification(title, options, order.order_code);
            });
            return;
        }

        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.getRegistration('/sw-notify.js').then(function (reg) {
                if (reg && typeof reg.showNotification === 'function') {
                    swRegistration = reg;
                    reg.showNotification(title, options).catch(function () {
                        fallbackWindowNotification(title, options, order.order_code);
                    });
                } else {
                    fallbackWindowNotification(title, options, order.order_code);
                }
            }).catch(function () {
                fallbackWindowNotification(title, options, order.order_code);
            });
            return;
        }

        fallbackWindowNotification(title, options, order.order_code);
    }

    function fallbackWindowNotification(title, options, orderCode) {
        try {
            const n = new Notification(title, options);
            n.onclick = function () {
                window.focus();
                if (window.location.pathname.indexOf('/order/track') === -1) {
                    window.location.href = '/order/track/' + orderCode;
                }
                n.close();
            };
        } catch (e) {}
    }

    function injectBannerStyles() {
        if (document.getElementById('esa-ready-toast-styles')) return;
        const style = document.createElement('style');
        style.id = 'esa-ready-toast-styles';
        style.textContent =
            '@keyframes esaSlideDown{from{opacity:0;transform:translateY(-20px) scale(.97)}to{opacity:1;transform:translateY(0) scale(1)}}' +
            '@keyframes esaBellRing{0%,100%{transform:rotate(0)}15%{transform:rotate(16deg)}30%{transform:rotate(-14deg)}45%{transform:rotate(10deg)}60%{transform:rotate(-8deg)}75%{transform:rotate(4deg)}}' +
            '.esa-ready-toast-wrap{position:fixed;top:16px;right:16px;left:16px;max-width:410px;margin-left:auto;z-index:99999;animation:esaSlideDown .32s cubic-bezier(.16,1,.3,1)}' +
            '@media(max-width:640px){.esa-ready-toast-wrap{margin:0 auto;top:12px;left:12px;right:12px}}' +
            '.esa-ready-toast{background:#ffffff;border:2px solid #10b981;border-radius:18px;padding:16px 18px;box-shadow:0 20px 40px rgba(15,23,42,.18),0 0 0 4px rgba(16,185,129,.14);font-family:Inter,"Plus Jakarta Sans",Arial,sans-serif;color:#0f172a}' +
            '.esa-ready-bell{width:44px;height:44px;border-radius:13px;background:#dcfce7;color:#047857;display:flex;align-items:center;justify-content:center;font-size:22px;flex-shrink:0;animation:esaBellRing 1.1s ease-in-out 3}';
        document.head.appendChild(style);
    }

    function showInAppNotification(order) {
        injectBannerStyles();

        const existing = document.getElementById('esa-ready-toast-container');
        if (existing) existing.remove();

        const outletName = order.outlet_name || order.outlet || 'Kantin Esa Corner';
        const onTrackPage = window.location.pathname.indexOf('/order/track') !== -1;

        const wrap = document.createElement('div');
        wrap.id = 'esa-ready-toast-container';
        wrap.className = 'esa-ready-toast-wrap';

        const safeCode = String(order.order_code || '').replace(/[^a-zA-Z0-9_-]/g, '');
        const safeOutlet = String(outletName).replace(/[<>&"]/g, '');

        wrap.innerHTML =
            '<div class="esa-ready-toast">' +
                '<div style="display:flex;align-items:flex-start;gap:13px;">' +
                    '<div class="esa-ready-bell">🔔</div>' +
                    '<div style="flex:1;min-width:0;">' +
                        '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">' +
                            '<span style="display:inline-block;background:#dcfce7;color:#047857;font-size:10px;font-weight:800;padding:2px 8px;border-radius:999px;letter-spacing:.05em;text-transform:uppercase;">PESANAN SIAP DIAMBIL</span>' +
                            '<button type="button" id="esaToastCloseBtn" style="background:#f1f5f9;border:none;width:24px;height:24px;border-radius:999px;color:#64748b;font-weight:800;font-size:12px;cursor:pointer;line-height:1;">✕</button>' +
                        '</div>' +
                        '<div style="font-size:15px;font-weight:800;color:#0f172a;margin-top:5px;line-height:1.3;">Pesanan ' + safeCode + ' Sudah Siap!</div>' +
                        '<div style="font-size:12.5px;color:#475569;margin-top:3px;line-height:1.45;">Hidangan Anda di <strong>' + safeOutlet + '</strong> sudah matang. Silakan ambil di kasir/stan kantin.</div>' +
                        '<div style="display:flex;align-items:center;gap:8px;margin-top:12px;">' +
                            (onTrackPage
                                ? '<button type="button" id="esaToastOkBtn" style="flex:1;background:#f15a29;color:#fff;border:none;border-radius:10px;padding:8px 14px;font-size:12px;font-weight:800;cursor:pointer;">Mengerti ✓</button>' +
                                  '<button type="button" id="esaToastReplayBtn" style="background:#f8fafc;color:#334155;border:1px solid #cbd5e1;border-radius:10px;padding:8px 12px;font-size:12px;font-weight:700;cursor:pointer;">🔊 Bunyi</button>'
                                : '<a href="/order/track/' + safeCode + '" style="flex:1;text-align:center;text-decoration:none;background:#f15a29;color:#fff;border-radius:10px;padding:8px 14px;font-size:12px;font-weight:800;">Lihat Kode Pesanan &rarr;</a>'
                            ) +
                        '</div>' +
                    '</div>' +
                '</div>' +
            '</div>';

        document.body.appendChild(wrap);

        const closeBtn = document.getElementById('esaToastCloseBtn');
        if (closeBtn) closeBtn.onclick = function () { stopTitleFlash(); wrap.remove(); };
        const okBtn = document.getElementById('esaToastOkBtn');
        if (okBtn) okBtn.onclick = function () { stopTitleFlash(); wrap.remove(); };
        const replayBtn = document.getElementById('esaToastReplayBtn');
        if (replayBtn) replayBtn.onclick = function () { playReadySound(false); };
    }

    function handleOrderStatus(order) {
        if (!order || !order.order_code) return;
        const notifyKey = 'esa_ready_notified_' + order.order_code;

        if (order.status !== 'completed') {
            subscribeWebPushForOrder(order.order_code);
        }

        try {
            let list = JSON.parse(localStorage.getItem('esa_recent_orders') || '[]');
            list = list.map(function (item) {
                if (item.code === order.order_code) {
                    item.status = order.status;
                }
                return item;
            });
            localStorage.setItem('esa_recent_orders', JSON.stringify(list));
        } catch (e) {}

        if (order.status === 'ready') {
            if (!localStorage.getItem(notifyKey)) {
                try {
                    localStorage.setItem(notifyKey, '1');
                } catch (e) {}
                playReadySound(false);
                showInAppNotification(order);
                showSystemNotification(order);
                startTitleFlash(order.order_code);
            }
        } else {
            stopTitleFlash();
            try {
                localStorage.removeItem(notifyKey);
            } catch (e) {}
        }
    }

    function enableAlertsInteractive(onDone) {
        unlockAudio();
        playReadySound(true);

        const activeCode = getActiveOrderCodeHint();
        if ('Notification' in window && Notification.permission === 'default') {
            Notification.requestPermission().then(function (perm) {
                window.dispatchEvent(new CustomEvent('esa-notification-permission-changed'));
                if (perm === 'granted' && activeCode) {
                    subscribeWebPushForOrder(activeCode);
                }
                if (typeof onDone === 'function') onDone(perm);
            }).catch(function () {
                if (typeof onDone === 'function') onDone(Notification.permission);
            });
        } else {
            if ('Notification' in window && Notification.permission === 'granted' && activeCode) {
                subscribeWebPushForOrder(activeCode);
            }
            if (typeof onDone === 'function') {
                onDone(('Notification' in window) ? Notification.permission : 'unsupported');
            }
        }
    }

    function startBackgroundOrderWatch() {
        if (window.location.pathname.indexOf('/order/track') !== -1) return;
        if (stopBgTicker) {
            stopBgTicker();
            stopBgTicker = null;
        }

        async function checkLatestActiveOrder() {
            try {
                const lastCode = localStorage.getItem('esa_last_order_code');
                if (!lastCode) return;

                const recent = JSON.parse(localStorage.getItem('esa_recent_orders') || '[]');
                const entry = recent.find(function (r) { return r.code === lastCode; });
                if (entry && entry.status === 'completed') {
                    if (stopBgTicker) {
                        stopBgTicker();
                        stopBgTicker = null;
                    }
                    return;
                }

                subscribeWebPushForOrder(lastCode);

                const res = await fetch('/order/' + encodeURIComponent(lastCode) + '/status', {
                    headers: { 'Accept': 'application/json' }
                });
                if (!res.ok) return;
                const data = await res.json();
                if (data && data.success && data.order) {
                    handleOrderStatus(data.order);
                    if (data.order.status === 'completed' && stopBgTicker) {
                        stopBgTicker();
                        stopBgTicker = null;
                    }
                }
            } catch (e) {}
        }

        checkLatestActiveOrder();
        stopBgTicker = createBackgroundTicker(checkLatestActiveOrder, 4000);
    }

    window.EsaOrderNotifier = {
        handleOrderStatus: handleOrderStatus,
        playReadySound: playReadySound,
        enableAlertsInteractive: enableAlertsInteractive,
        startBackgroundOrderWatch: startBackgroundOrderWatch,
        subscribeWebPushForOrder: subscribeWebPushForOrder,
        createBackgroundTicker: createBackgroundTicker
    };
})();
