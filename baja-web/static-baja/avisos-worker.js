/*
 * Receives the notifications (docs/notificacoes.md).
 *
 * A service worker is a script the browser keeps and can run with no page
 * open: the only way to show a notification then. This one is for /notificacoes
 * only, keeps no file and answers no request of a page. The one that opens the
 * score screens without signal (src/service-worker) is another, with its own
 * part of the site; changing or removing one does not touch the other.
 *
 * It is served as it is, without the build, so it must run in every browser
 * that has notifications.
 */

/** Where the address this device is known by is kept. The page uses the same names: browserPush.ts. */
const MEMORY = 'baja-avisos';
const ADDRESS = '/endereco';
const API = '/api/app/notifications';

self.addEventListener('install', () => self.skipWaiting());

// ---- A message arrived -----------------------------------------------------

self.addEventListener('push', (event) => {
	let message = {};
	try {
		message = event.data.json();
	} catch {
		// Not one of ours, or empty. Something must be shown all the same: a
		// browser takes the permission away from a site that shows nothing.
	}
	event.waitUntil(
		self.registration.showNotification(message.title || 'Baja SAE BRASIL', {
			body: message.text || '',
			lang: 'pt-BR',
			icon: '/favicon-192.png',
			// The same message again takes the place of the first, in silence.
			tag: `aviso-${message.id ?? 0}`,
			data: { link: message.link }
		})
	);
});

// ---- Somebody tapped it ----------------------------------------------------

/** The link when it is a page of one of our sites, or else the notifications' own page. */
function ourLink(link) {
	const fallback = new URL('/notificacoes', location.origin).href;
	let address;
	try {
		address = new URL(link);
	} catch {
		return fallback;
	}
	// app.<domain> and its neighbours: resultados.<domain>, forum.<domain>...
	const domain = location.hostname.replace(/^app\./, '');
	const isOurs = address.hostname === domain || address.hostname.endsWith(`.${domain}`);
	return isOurs && address.protocol === location.protocol ? address.href : fallback;
}

self.addEventListener('notificationclick', (event) => {
	event.notification.close();
	const link = ourLink(event.notification.data?.link);
	event.waitUntil(
		(async () => {
			const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
			const open = windows.find(({ url }) => url === link);
			await (open ? open.focus() : self.clients.openWindow(link));
		})()
	);
});

// ---- The browser replaced this device's address ----------------------------

self.addEventListener('pushsubscriptionchange', (event) => event.waitUntil(replaceAddress(event)));

/**
 * The new address continues what the old one followed: the server knows which
 * device it is by the old one. If anything fails here, the page does the same
 * the next time it is opened.
 */
async function replaceAddress(event) {
	const memory = await caches.open(MEMORY);
	const kept = await memory.match(ADDRESS);
	const old = event.oldSubscription?.endpoint ?? (await kept?.text());
	if (!old) return;

	let subscription = event.newSubscription ?? (await self.registration.pushManager.getSubscription());
	if (!subscription) {
		const answer = await fetch(API);
		const { public_key: applicationServerKey } = await answer.json();
		subscription = await self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey });
	}
	const { endpoint, keys } = subscription.toJSON();
	const answer = await fetch(`${API}/device/save`, {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify({ address: endpoint, p256dh: keys.p256dh, auth: keys.auth, previous: old, event: null })
	});
	if (answer.ok) await memory.put(ADDRESS, new Response(endpoint));
}
