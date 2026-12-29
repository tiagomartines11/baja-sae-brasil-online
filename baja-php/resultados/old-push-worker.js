/*
 * Removes the service worker of the notifications we had before ours
 * (docs/notificacoes.md, "The old service worker").
 *
 * A service worker is a script the browser keeps after the page is closed. It
 * stays until it removes itself: taking its file off the server is not
 * enough. nginx serves this one at the old one's addresses. The browser puts
 * it in the old one's place, and it deletes what the old one kept and leaves.
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => {
	event.waitUntil(
		(async () => {
			// Its address at the push service stops working: nobody can send to it any more.
			const subscription = await self.registration.pushManager?.getSubscription().catch(() => null);
			await subscription?.unsubscribe().catch(() => false);
			indexedDB.deleteDatabase('ONE_SIGNAL_SDK_DB');
			for (const name of await caches.keys()) await caches.delete(name);
			await self.registration.unregister();
		})()
	);
});
