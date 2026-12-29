/*
 * The service worker of the notifications we had before ours, which stays in
 * people's browsers (docs/notificacoes.md, "The old service worker").
 *
 * The browser asks the server for the worker's file again from time to time.
 * What it gets decides: with a 404 the old one stays as it is; with
 * old-push-worker.js it is replaced by one that cleans up and leaves. A small
 * server made here answers each in turn. That nginx really answers so, for
 * each value of the setting, is in baja-infra/tests/app-host.
 */
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { expect, test } from './fixtures';

const FILE = '/OneSignalSDKWorker.js';
const CLEANER = readFileSync('../baja-php/resultados/old-push-worker.js', 'utf8');

test('the old worker stays with a 404, and leaves when it is told to', async ({ page }) => {
	let answer = { status: 200, body: "self.addEventListener('push', () => {});" };
	const asked: number[] = [];
	const server = createServer((request, response) => {
		const isWorker = request.url === FILE;
		if (isWorker) asked.push(answer.status);
		response.writeHead(isWorker ? answer.status : 200, { 'Content-Type': isWorker ? 'application/javascript' : 'text/html', 'Cache-Control': 'no-store' });
		response.end(isWorker ? answer.body : '<!doctype html><title>old site</title>');
	});
	await new Promise<void>((ready) => server.listen(0, '127.0.0.1', ready));
	// Browsers have service workers on https sites and on localhost.
	await page.goto(`http://localhost:${(server.address() as AddressInfo).port}/`);
	const update = () => page.evaluate(async () => (await navigator.serviceWorker.getRegistration('/'))?.update().then(() => 'updated', () => 'refused'));
	const isThere = () => page.evaluate(async () => (await navigator.serviceWorker.getRegistrations()).length === 1);

	// Somebody who turned notifications on last year.
	await page.evaluate(async (file) => {
		await navigator.serviceWorker.register(file);
		await navigator.serviceWorker.ready;
		await caches.open('left-by-the-old-one');
		await new Promise((done) => (indexedDB.open('ONE_SIGNAL_SDK_DB').onsuccess = (event) => ((event.target as IDBOpenDBRequest).result.close(), done(null))));
	}, FILE);
	expect(await isThere()).toBe(true);

	answer = { status: 404, body: '' };
	expect(await update()).toBe('refused');
	expect(await isThere()).toBe(true);
	expect(asked).toEqual([200, 404]);

	answer = { status: 200, body: CLEANER };
	expect(await update()).toBe('updated');
	await expect.poll(isThere).toBe(false);
	expect(await page.evaluate(async () => [await caches.keys(), (await indexedDB.databases()).map(({ name }) => name)])).toEqual([[], []]);
	server.closeAllConnections();
	server.close();
});
