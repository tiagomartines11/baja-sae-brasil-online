/**
 * This browser's side of the notifications: the permission, the worker that
 * receives them (static-baja/avisos-worker.js) and the address it gives us.
 *
 * FOR SOMEONE NEW TO THIS. A page asks the browser for permission, and then
 * for a "subscription": an address at the browser maker's push service, and
 * keys. Our server sends a message to that address, and the maker hands it to
 * the browser, also with our site closed. Whoever knows the address can write
 * to the device, so it goes to our server only, and never on the screen.
 */

import { site } from '#site';

/** The names the worker uses too: where the address of last time is kept. */
const MEMORY = `${site.id}-avisos`;
const ADDRESS = '/endereco';

const WORKER = '/avisos-worker.js';
const SCOPE = '/notificacoes';

/** What our server needs to send to this device. */
export interface Subscribed {
	address: string;
	p256dh: string;
	auth: string;
}

/** Whether this browser can receive at all. On an iPhone, only inside the icon of the Home Screen. */
export const isSupported = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

export const permission = (): NotificationPermission => Notification.permission;

/** The browser asks the person. "default": they closed the question without answering. */
export const askPermission = (): Promise<NotificationPermission> => Notification.requestPermission();

/** What this browser has now, or null. Also gets the worker's current version. */
export async function current(): Promise<Subscribed | null> {
	const registration = await navigator.serviceWorker.getRegistration(SCOPE);
	if (registration?.scope !== new URL(SCOPE, location.origin).href) return null;
	void registration.update().catch(() => {}); // without signal, the one it has goes on working
	const subscription = await registration.pushManager.getSubscription();
	return subscription && read(subscription);
}

/** Gets an address. Must follow a permission. @param publicKey the server's, which the address is tied to */
export async function subscribe(publicKey: string): Promise<Subscribed> {
	const registration = await navigator.serviceWorker.register(WORKER, { scope: SCOPE, updateViaCache: 'none' });
	await isActive(registration);
	return read(await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: publicKey }));
}

/** Gives the address back: nobody can send to it any more. */
export async function unsubscribe(): Promise<void> {
	const registration = await navigator.serviceWorker.getRegistration(SCOPE);
	const subscription = await registration?.pushManager.getSubscription();
	await subscription?.unsubscribe();
}

/** The address our server knows this device by, or null. */
export async function remembered(): Promise<string | null> {
	const kept = await (await caches.open(MEMORY)).match(ADDRESS);
	return kept ? await kept.text() : null;
}

export async function remember(address: string | null): Promise<void> {
	const memory = await caches.open(MEMORY);
	if (address === null) await memory.delete(ADDRESS);
	else await memory.put(ADDRESS, new Response(address));
}

function read(subscription: PushSubscription): Subscribed {
	const { endpoint, keys } = subscription.toJSON();
	return { address: endpoint ?? '', p256dh: keys?.p256dh ?? '', auth: keys?.auth ?? '' };
}

/** A worker just registered needs a moment before it may subscribe. */
function isActive(registration: ServiceWorkerRegistration): Promise<void> {
	const worker = registration.installing ?? registration.waiting;
	if (registration.active || worker === null) return Promise.resolve();
	return new Promise((resolve, reject) =>
		worker.addEventListener('statechange', () => {
			if (worker.state === 'activated') resolve();
			if (worker.state === 'redundant') reject(new Error('the worker was not installed'));
		})
	);
}
