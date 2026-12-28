import { describe, expect, it } from 'vitest';
import type { NotificationDevice } from '#lib/api/appClient.ts';
import { DeviceError, ThisDevice, type BrowserSide, type ServerSide } from './thisDevice.svelte.ts';

/*
 * The situations a device can be in when somebody opens "Notificações". A
 * made-up browser and a made-up server stand for the real ones; the real ones
 * are tried in tests/browser/notificacoes.spec.ts.
 */
const FOLLOWS_7: NotificationDevice = { needs_renewal: false, receives_for_real: true, follows: [{ event: '26BR', team: 7 }] };

function world({ address = null as string | null, kept = null as string | null, permission = 'granted' as NotificationPermission, supported = true, known = {} as Record<string, NotificationDevice> } = {}) {
	const did: string[] = [];
	let made = 0;
	const keys = (address: string) => ({ address, p256dh: 'p', auth: 'a' });
	const browser: BrowserSide = {
		isSupported: () => supported,
		permission: () => permission,
		askPermission: async () => permission,
		current: async () => (address === null ? null : keys(address)),
		subscribe: async () => keys((address = `new-${++made}`)),
		unsubscribe: async () => void (address = null),
		remembered: async () => kept,
		remember: async (value) => void (kept = value)
	};
	const server: ServerSide = {
		readDevice: async (at) => known[at] ?? null,
		saveDevice: async ({ address: at }, previous, event) => {
			did.push(`save ${at} for ${previous} and follow ${event}`);
			const before = previous === null ? undefined : known[previous];
			if (previous !== null) delete known[previous];
			if (before === undefined && event === null) return null;
			return (known[at] = { ...(before ?? { ...FOLLOWS_7, follows: [{ event: event!, team: null }] }), needs_renewal: false });
		},
		follow: async (at, event, team, follows) => {
			const others = known[at].follows.filter((one) => one.event !== event || one.team !== team);
			return (known[at] = { ...known[at], follows: follows ? [...others, { event, team }] : others });
		},
		removeDevice: async (at) => (delete known[at], null),
		sendTest: async (at) => known[at] ?? null
	};
	return { device: new ThisDevice(browser, server), did, known, now: () => ({ address, kept }) };
}

describe('opening the page', () => {
	it('is off in a browser that never had them, and nobody is asked anything', async () => {
		const { device, did } = world({ permission: 'default' });
		await device.check('key');
		expect(device.status).toBe('off');
		expect(did).toEqual([]);
	});

	it('shows what the server has', async () => {
		const { device } = world({ address: 'a', kept: 'a', known: { a: FOLLOWS_7 } });
		await device.check('key');
		expect(device.status).toBe('on');
		expect(device.follows('26BR', 7)).toBe(true);
		expect(device.follows('26BR', null)).toBe(false);
	});

	it('gives the new address what the old one followed, when the browser replaced it', async () => {
		const { device, did, now } = world({ address: 'b', kept: 'a', known: { a: FOLLOWS_7 } });
		await device.check('key');
		expect(did).toEqual(['save b for a and follow null']);
		expect(device.follows('26BR', 7)).toBe(true);
		expect(now().kept).toBe('b');
	});

	it('asks for a new address when the browser lost it, and goes on as before', async () => {
		const { device, did } = world({ kept: 'a', known: { a: FOLLOWS_7 } });
		await device.check('key');
		expect(did).toEqual(['save new-1 for a and follow null']);
		expect(device.follows('26BR', 7)).toBe(true);
	});

	it('changes the address when the server has other keys now', async () => {
		const { device, did } = world({ address: 'a', kept: 'a', known: { a: { ...FOLLOWS_7, needs_renewal: true } } });
		await device.check('key');
		expect(did).toEqual(['save new-1 for a and follow null']);
		expect(device.follows('26BR', 7)).toBe(true);
	});

	it('is off when the server does not know the device any more', async () => {
		const { device, now } = world({ address: 'a', kept: 'a' });
		await device.check('key');
		expect(device.status).toBe('off');
		expect(now().kept).toBeNull();
	});

	it('says when they are blocked, when there are none, and when nobody knows', async () => {
		const blocked = world({ address: 'a', permission: 'denied' });
		await blocked.device.check('key');
		expect(blocked.device.status).toBe('blocked');

		const old = world({ supported: false });
		await old.device.check('key');
		expect(old.device.status).toBe('unsupported');

		const lost = world({ address: 'a', kept: 'a' });
		Object.defineProperty(lost.known, 'a', { get: () => { throw new Error('no network'); } });
		await lost.device.check('key');
		expect(lost.device.status).toBe('unavailable');
		expect(lost.now().kept, 'and the address is not forgotten').toBe('a');
	});
});

describe('turning on and off', () => {
	it('starts to follow the event that is on the screen', async () => {
		const { device, did } = world();
		await device.turnOn('key', '26BR');
		expect(did).toEqual(['save new-1 for null and follow 26BR']);
		expect(device.status).toBe('on');
		expect(device.follows('26BR', null)).toBe(true);
	});

	it('stays off when the question was closed, and says what to do', async () => {
		const { device } = world({ permission: 'default' });
		await expect(device.turnOn('key', '26BR')).rejects.toThrow(DeviceError);
		expect(device.status).not.toBe('on');
	});

	it('forgets everything when turned off', async () => {
		const { device, known, now } = world({ address: 'a', kept: 'a', known: { a: FOLLOWS_7 } });
		await device.check('key');
		await device.turnOff();
		expect(device.status).toBe('off');
		expect(known).toEqual({});
		expect(now()).toEqual({ address: null, kept: null });
	});

	it('follows two teams pressed one after the other', async () => {
		const { device } = world({ address: 'a', kept: 'a', known: { a: FOLLOWS_7 } });
		await device.check('key');
		await Promise.all([device.follow('26BR', 9, true), device.follow('26BR', 7, false)]);
		expect(device.stored?.follows).toEqual([{ event: '26BR', team: 9 }]);
	});
});
