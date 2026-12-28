/**
 * Keeps the score screens opening without signal (scope: /notas only).
 *
 * It keeps a copy of the app's own files, and nothing else: scores and saves
 * are in IndexedDB (src/lib/screens/notas/store.ts), which an update of the
 * app, or turning this off, does not touch. Calls to /api/ never pass here.
 *
 *   the page       from the server; from the copy when it does not answer
 *   app files      from the copy: their names change when they do
 */
import { site } from '#site';
import { version } from '$app/env';
import { assets, immutable } from '$app/manifest';
import { self as worker } from '$app/service-worker';

const PREFIX = `${site.id}-app-`;
const CACHE = PREFIX + version;
const PAGE = '/notas';
/** With a signal too weak to be of use, the copy opens after this. */
const PAGE_WAIT_MS = 4000;

const files = [...immutable, ...assets.filter(({ path }) => /^\/?(fonts|img)\//.test(path))];
const KEPT = [PAGE, ...files.map(({ path }) => new URL(path, `${location.origin}/`).pathname)];

worker.addEventListener('install', (event) => {
	event.waitUntil(
		(async () => {
			const cache = await caches.open(CACHE);
			await cache.addAll(KEPT.map((file) => new Request(file, { cache: 'no-cache' })));
			await worker.skipWaiting();
		})()
	);
});

worker.addEventListener('activate', (event) => {
	event.waitUntil(
		(async () => {
			// The version before stays: a page opened with it may still need its files.
			const ours = (await caches.keys()).filter((name) => name.startsWith(PREFIX) && name !== CACHE);
			await Promise.all(ours.slice(0, -1).map((name) => caches.delete(name)));
			await worker.clients.claim();
		})()
	);
});

worker.addEventListener('fetch', (event) => {
	const { request } = event;
	const url = new URL(request.url);
	if (request.method !== 'GET' || url.origin !== location.origin || url.pathname.startsWith('/api/')) return;
	if (request.mode === 'navigate') {
		if (url.pathname === PAGE) event.respondWith(page(request));
	} else if (KEPT.includes(url.pathname) || url.pathname.startsWith('/_app/immutable/')) {
		event.respondWith(caches.match(url.pathname).then((kept) => kept ?? fetch(request)));
	}
});

async function page(request: Request): Promise<Response> {
	const kept = await (await caches.open(CACHE)).match(PAGE);
	try {
		return await fetch(request, kept ? { signal: AbortSignal.timeout(PAGE_WAIT_MS) } : undefined);
	} catch (error) {
		if (kept) return kept;
		throw error;
	}
}
