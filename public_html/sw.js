/*
 * The league's service worker: push notifications only.
 *
 * There is deliberately no fetch handler and no cache. An offline copy would
 * show last week's table on race night (CLAUDE.md, "Add to home screen"), so
 * every page still comes from the network. This file only shows a notification
 * when one arrives and opens the right page when it is tapped.
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let m = {};
    try { m = event.data ? event.data.json() : {}; } catch (e) { m = { body: event.data ? event.data.text() : '' }; }
    const title = m.title || 'Kartfolio';
    event.waitUntil(self.registration.showNotification(title, {
        body: m.body || '',
        icon: '/assets/img/omk-favicon-192.png',
        badge: '/assets/img/omk-favicon-192.png',
        tag: m.tag || undefined,
        data: { url: m.url || '/' },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL((event.notification.data && event.notification.data.url) || '/', self.location.origin).href;
    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((wins) => {
        for (const w of wins) {
            if (w.url === url && 'focus' in w) return w.focus();
        }
        return self.clients.openWindow(url);
    }));
});
