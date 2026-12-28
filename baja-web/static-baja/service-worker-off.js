/*
 * Served in the place of service-worker.js when APP_OFFLINE=off
 * (docs/notas.md). Every browser that has the worker fetches this one the
 * next time the score screens open: it deletes the copies of the app's files
 * and removes itself. Saves that wait are in IndexedDB and stay.
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => {
	event.waitUntil(
		(async () => {
			for (const name of await caches.keys()) if (name.startsWith('baja-app-')) await caches.delete(name);
			await self.registration.unregister();
		})()
	);
});
