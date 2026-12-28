/**
 * What lets the score screens open without signal: the service worker
 * (src/service-worker.ts), a script the browser keeps. Only for /notas; the
 * other pages never see it.
 *
 * To turn it off everywhere, the server sets APP_OFFLINE=off (docs/notas.md):
 * the same address then serves a worker that removes itself.
 */
export async function startOffline(): Promise<void> {
	// Asks the browser not to throw this site's data away when space is short.
	void navigator.storage?.persist?.().catch(() => false);
	if (!('serviceWorker' in navigator)) return;
	try {
		const registration = await navigator.serviceWorker.register('/service-worker.js', { scope: '/notas', type: 'module', updateViaCache: 'none' });
		await registration.update();
	} catch {
		// Without it, everything works while there is signal.
	}
}
