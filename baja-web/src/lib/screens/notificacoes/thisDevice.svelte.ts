/**
 * The notifications of this device: on or off, and what it follows, always as
 * the server has it stored. Nothing here changes before the server says so.
 */
import type { NotificationDevice } from '#lib/api/appClient.ts';
import { ApiError } from '#lib/api/client.ts';
import * as browserPush from './browserPush.ts';
import { follow, readDevice, removeDevice, saveDevice, sendTest } from './notificationsApi.ts';

export type DeviceStatus =
	| 'loading'
	/** The browser has no notifications. */
	| 'unsupported'
	/** The person, or the phone's settings, forbade them. */
	| 'blocked'
	| 'off'
	| 'on'
	/** Our server did not answer, so nobody knows. */
	| 'unavailable';

/** Something to tell the person, in their language. */
export class DeviceError extends Error {}

export type BrowserSide = typeof browserPush;
export type ServerSide = { follow: typeof follow; readDevice: typeof readDevice; removeDevice: typeof removeDevice; saveDevice: typeof saveDevice; sendTest: typeof sendTest };

export class ThisDevice {
	status = $state<DeviceStatus>('loading');
	stored = $state.raw<NotificationDevice | null>(null);
	#address: string | null = null;
	/** One thing at a time: an answer that is late cannot undo a newer one. */
	#last: Promise<unknown> = Promise.resolve();
	#browser: BrowserSide;
	#server: ServerSide;

	/** The two sides are given by the tests. */
	constructor(browser: BrowserSide = browserPush, server: ServerSide = { follow, readDevice, removeDevice, saveDevice, sendTest }) {
		this.#browser = browser;
		this.#server = server;
	}

	follows(event: string, team: number | null): boolean {
		return this.stored?.follows.some((one) => one.event === event && one.team === team) ?? false;
	}

	/** The secret address, for the one organisers' button that needs it. */
	get address(): string | null {
		return this.#address;
	}

	/**
	 * Finds out how things are, each time the page is opened. The browser may
	 * have replaced the address, or lost it, while nobody looked: then the new
	 * one takes the old one's place at our server, with all it followed.
	 */
	check(publicKey: string | null): Promise<void> {
		return this.#inTurn(async () => {
			if (!this.#browser.isSupported()) return this.#set('unsupported', null);
			if (this.#browser.permission() === 'denied') return this.#set('blocked', null);
			try {
				const known = await this.#browser.remembered();
				let now = await this.#browser.current();
				if (now === null) {
					if (known === null || publicKey === null || this.#browser.permission() !== 'granted') return this.#set('off', null);
					now = await this.#browser.subscribe(publicKey);
				}
				let device = known !== null && known !== now.address
					? await this.#server.saveDevice(now, known, null)
					: await this.#server.readDevice(now.address);
				// Made with keys the server no longer has: a new address, in its place.
				if (device?.needs_renewal && publicKey !== null) {
					const old = now.address;
					await this.#browser.unsubscribe();
					now = await this.#browser.subscribe(publicKey);
					device = await this.#server.saveDevice(now, old, null);
				}
				await this.#keep(now.address, device);
			} catch {
				this.#set('unavailable', null);
			}
		});
	}

	/** @param event what a device that is new starts to follow */
	turnOn(publicKey: string, event: string | null): Promise<void> {
		return this.#inTurn(async () => {
			const answer = await this.#browser.askPermission();
			if (answer === 'denied') return this.#set('blocked', null);
			if (answer !== 'granted') throw new DeviceError('Para receber, toque em Ligar de novo e escolha “Permitir”.');
			let now: browserPush.Subscribed;
			try {
				// One left from before may be tied to other keys. A new one always works.
				await this.#browser.unsubscribe();
				now = await this.#browser.subscribe(publicKey);
			} catch {
				throw new DeviceError('O navegador não conseguiu ligar as notificações. Verifique a internet e tente de novo. No Brave, ligue antes os “serviços do Google para mensagens push”, nas configurações de privacidade.');
			}
			await this.#keep(now.address, await this.#server.saveDevice(now, await this.#browser.remembered(), event));
		});
	}

	turnOff(): Promise<void> {
		return this.#inTurn(async () => {
			// The server first: if the browser then fails, nothing arrives all the same.
			await this.#withServer((address) => this.#server.removeDevice(address));
			await this.#browser.unsubscribe().catch(() => {});
			await this.#keep(null, null);
		});
	}

	follow(event: string, team: number | null, follows: boolean): Promise<void> {
		return this.#inTurn(async () => {
			await this.#withServer((address) => this.#server.follow(address, event, team, follows));
		});
	}

	sendTest(): Promise<void> {
		return this.#inTurn(async () => {
			await this.#withServer((address) => this.#server.sendTest(address));
		});
	}

	/** Shows what the server answered, wherever the answer came from. */
	async receive(device: NotificationDevice | null): Promise<void> {
		await this.#keep(this.#address, device);
	}

	async #withServer(ask: (address: string) => Promise<NotificationDevice | null>): Promise<void> {
		if (this.#address === null) throw new DeviceError('As notificações estão desligadas neste aparelho.');
		await this.receive(await ask(this.#address));
	}

	async #keep(address: string | null, device: NotificationDevice | null): Promise<void> {
		// The server forgot it (nobody opened the page for two years, or the
		// push service said it was gone): it is off, and says so.
		this.#address = device === null ? null : address;
		await this.#browser.remember(this.#address).catch(() => {});
		this.#set(device === null ? 'off' : 'on', device);
	}

	#set(status: DeviceStatus, stored: NotificationDevice | null): void {
		this.status = status;
		this.stored = stored;
	}

	#inTurn(work: () => Promise<void> | void): Promise<void> {
		const done = this.#last.then(work);
		this.#last = done.catch(() => {});
		return done;
	}
}

/** What to say about something that did not work. */
export function sentenceFor(error: unknown): string {
	if (error instanceof DeviceError || error instanceof ApiError) return error.message;
	return 'Não funcionou. Tente de novo em instantes.';
}
