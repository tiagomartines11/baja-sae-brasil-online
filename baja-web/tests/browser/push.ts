/**
 * A phone with notifications, for the browser tests.
 *
 * WHAT IS REAL AND WHAT IS NOT. A browser under test cannot subscribe at
 * Google's or Apple's push service, and no test should. So:
 *
 *   made up   where the browser gets its address: PushManager gives one of
 *             the tests' own push service (baja-php/tests/Push/Support/
 *             fake-push-service.php), with real keys made here
 *   real      our page, our worker script in the browser (avisos-worker.js),
 *             our server, its queue, the program that sends, the encryption
 *             and its check
 *
 * The last step, from the push service to the browser, is made by the test:
 * it takes the message that arrived there and hands it to the browser the way
 * the push service does (deliver()).
 */
import { createECDH, randomBytes, randomUUID } from 'node:crypto';
import { expect, type BrowserContext, type Page, type Worker } from '@playwright/test';

const PUSH_SERVICE = 'http://push-teste:8099';
const APP = 'http://app.baja.local';

export interface Message {
	id: number;
	title: string;
	text: string;
	link: string;
	/** Why the push service refused it, when it did. */
	refused?: string;
}

/** Runs in every page, before its scripts: PushManager as a real one behaves, with the addresses that the test makes. */
function installPushManager() {
	const KEY = 'test-subscription';
	const make = (stored: string | null) => {
		if (stored === null) return null;
		const { endpoint, keys } = JSON.parse(stored);
		return {
			endpoint,
			toJSON: () => ({ endpoint, keys }),
			unsubscribe: async () => (localStorage.removeItem(KEY), true)
		};
	};
	Object.defineProperties(PushManager.prototype, {
		getSubscription: { value: async () => make(localStorage.getItem(KEY)) },
		subscribe: {
			value: async (options: PushSubscriptionOptionsInit) => {
				// As browsers do: without permission, or without a key, there is no address.
				if (Notification.permission !== 'granted' || !options.userVisibleOnly || !options.applicationServerKey) throw new DOMException('refused', 'NotAllowedError');
				if (localStorage.getItem(KEY) === null) localStorage.setItem(KEY, await (window as unknown as { newAddress: () => Promise<string> }).newAddress());
				return make(localStorage.getItem(KEY));
			}
		}
	});
}

export class Phone {
	/** Its names at the push service, the newest last. */
	readonly ids: string[] = [];

	private constructor(private context: BrowserContext) {}

	static async in(context: BrowserContext): Promise<Phone> {
		const phone = new Phone(context);
		await context.grantPermissions(['notifications'], { origin: APP });
		await context.exposeFunction('newAddress', () => phone.newAddress());
		await context.addInitScript(installPushManager);
		return phone;
	}

	/** One more address at the push service, with its keys, as a browser keeps it. */
	async newAddress(): Promise<string> {
		const id = randomUUID();
		const pair = createECDH('prime256v1');
		const p256dh = pair.generateKeys('base64url');
		const auth = randomBytes(16).toString('base64url');
		const made = await fetch(`${PUSH_SERVICE}/devices`, { method: 'POST', body: JSON.stringify({ id, private: pair.getPrivateKey('base64url'), auth }) });
		expect(made.status).toBe(201);
		this.ids.push(id);
		return JSON.stringify({ endpoint: `${PUSH_SERVICE}/send/ok/${id}`, keys: { p256dh, auth } });
	}

	/** What arrived at the push service for one of its addresses, already decrypted. */
	async arrived(id = this.ids.at(-1)): Promise<Message[]> {
		return (await fetch(`${PUSH_SERVICE}/messages/${id}`)).json();
	}

	/** Waits for a message with this title. The program that sends takes a second or two. */
	async receives(title: string, id = this.ids.at(-1)): Promise<Message> {
		const find = async () => (await this.arrived(id)).find((message) => message.title === title || message.refused !== undefined);
		await expect.poll(async () => (await find())?.title, { timeout: 15_000 }).toBe(title);
		return (await find())!;
	}

	/** Our script in the browser that receives. */
	async worker(): Promise<Worker> {
		const ours = () => this.context.serviceWorkers().find((worker) => worker.url() === `${APP}/avisos-worker.js`);
		await expect.poll(() => ours() !== undefined).toBe(true);
		return ours()!;
	}

	/**
	 * Hands a message to the browser, as the push service does, and waits until
	 * our worker has finished with it.
	 *
	 * The wait matters. A notification still being shown is already in the
	 * browser's list and not yet on the screen, and when somebody asks for the
	 * list just then (shown()), Chrome takes it for an old one and removes it:
	 * it never appears. Only the tests ask; the app and its worker never do.
	 */
	async deliver(page: Page, message: Message | string): Promise<void> {
		const chrome = await this.context.newCDPSession(page);
		const found = new Promise<string>((resolve) =>
			chrome.on('ServiceWorker.workerRegistrationUpdated', ({ registrations }) => {
				const ours = registrations.find(({ scopeURL, isDeleted }) => scopeURL === `${APP}/notificacoes` && !isDeleted);
				if (ours) resolve(ours.registrationId);
			})
		);
		// How it ended for the worker: the browser's own record, the one the
		// developer tools show in Application > Push messaging.
		let ended: string | undefined;
		chrome.on('BackgroundService.backgroundServiceEventReceived', ({ backgroundServiceEvent: { eventName, eventMetadata } }) => {
			if (eventName === 'Push event completed') ended = eventMetadata.find(({ key }) => key === 'Status')?.value;
		});
		const service = 'pushMessaging';
		await chrome.send('BackgroundService.clearEvents', { service }); // those of the messages before this one
		await chrome.send('BackgroundService.startObserving', { service });
		await chrome.send('BackgroundService.setRecording', { service, shouldRecord: true });

		await chrome.send('ServiceWorker.enable');
		await chrome.send('ServiceWorker.deliverPushMessage', {
			origin: APP,
			registrationId: await found,
			data: typeof message === 'string' ? message : JSON.stringify(message)
		});
		await expect.poll(() => ended, 'the worker finished with the message').toBe('Success');
		await chrome.detach();
	}

	/** The notifications on the phone's screen now. */
	async shown(): Promise<{ title: string; body: string; tag: string }[]> {
		return (await this.worker()).evaluate(async () => {
			const { registration } = self as unknown as ServiceWorkerGlobalScope;
			return (await registration.getNotifications()).map(({ title, body, tag }) => ({ title, body, tag }));
		});
	}

	/**
	 * Taps the notification with this title. A test cannot reach the phone's
	 * own list of notifications, so it tells the worker what the browser would.
	 *
	 * @returns the address the worker asked the browser to open, or to bring to
	 *   the front because it is open already
	 */
	async tap(title: string): Promise<{ opened?: string; toTheFront?: string }> {
		return (await this.worker()).evaluate(async (wanted) => {
			const scope = self as unknown as ServiceWorkerGlobalScope;
			const notification = (await scope.registration.getNotifications()).find((one) => one.title === wanted);
			if (!notification) throw new Error(`"${wanted}" is not on the screen`);
			let result: { opened?: string; toTheFront?: string } = {};
			// Only a real tap may do these two.
			Object.defineProperty(scope.clients, 'openWindow', { configurable: true, value: async (opened: string) => void (result = { opened }) });
			Object.defineProperty(WindowClient.prototype, 'focus', {
				configurable: true,
				value: async function (this: WindowClient) {
					result = { toTheFront: this.url };
				}
			});
			const event = new NotificationEvent('notificationclick', { notification });
			let work: Promise<unknown> = Promise.resolve();
			Object.defineProperty(event, 'waitUntil', { value: (promise: Promise<unknown>) => (work = promise) });
			scope.dispatchEvent(event);
			await work;
			return result;
		}, title);
	}

	/** The browser replaces its address with no page open, and tells the worker. */
	async replaceAddress(saysTheOldOne: boolean): Promise<void> {
		const old = `${PUSH_SERVICE}/send/ok/${this.ids.at(-1)}`;
		const fresh = JSON.parse(await this.newAddress());
		await (await this.worker()).evaluate(
			async ({ old, fresh }) => {
				const event = new ExtendableEvent('pushsubscriptionchange');
				let work: Promise<unknown> = Promise.resolve();
				Object.defineProperties(event, {
					// Firefox says both; other browsers may say neither.
					oldSubscription: { value: old === null ? null : { endpoint: old } },
					newSubscription: { value: { endpoint: fresh.endpoint, toJSON: () => fresh } },
					waitUntil: { value: (promise: Promise<unknown>) => (work = promise) }
				});
				self.dispatchEvent(event);
				await work;
			},
			{ old: saysTheOldOne ? old : null, fresh }
		);
	}
}
