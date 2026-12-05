self.addEventListener('install', function () {
    self.skipWaiting();
});

self.addEventListener('activate', function (event) {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('push', function (event) {
    let payload = {};
    try {
        if (event.data) {
            payload = event.data.json();
        }
    } catch (e) {
        try {
            payload = { body: event.data ? event.data.text() : '' };
        } catch (err) {}
    }

    const orderCode = payload.order_code || '';
    const outletName = payload.outlet_name || 'Kantin Esa Corner';
    const title = payload.title || (orderCode ? '🔔 Pesanan Siap Diambil! (' + orderCode + ')' : '🔔 Pesanan Kantin Siap Diambil!');
    const body = payload.body || ('Pesanan Anda di ' + outletName + ' sudah matang! Silakan ambil di kasir/stan kantin.');
    const targetUrl = payload.url || (orderCode ? '/order/track/' + orderCode : '/order/track');

    const options = {
        body: body,
        icon: '/images/esa-logo.png',
        badge: '/images/esa-logo.png',
        tag: 'esa-ready-' + (orderCode || 'latest'),
        renotify: true,
        requireInteraction: true,
        vibrate: [250, 120, 250, 120, 400],
        data: { url: targetUrl }
    };

    event.waitUntil(
        self.registration.showNotification(title, options)
    );
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    const targetUrl = (event.notification.data && event.notification.data.url) ? event.notification.data.url : '/order/track';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
            for (let i = 0; i < clientList.length; i++) {
                const client = clientList[i];
                if ('focus' in client) {
                    client.focus();
                    if (client.url.indexOf(targetUrl) === -1 && 'navigate' in client) {
                        return client.navigate(targetUrl);
                    }
                    return;
                }
            }
            if (self.clients.openWindow) {
                return self.clients.openWindow(targetUrl);
            }
        })
    );
});
