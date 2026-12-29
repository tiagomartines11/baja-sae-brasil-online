import { describe, expect, it } from 'vitest';
import type { NotificationSent } from '#lib/api/appClient.ts';
import { needsHomeScreen, unblockSteps } from './platform.ts';
import { findTeams, followedFirst } from './teams.ts';
import { audienceText, resultDetails, resultText } from './texts.ts';

const TEAMS = [
	{ number: 1, name: 'São Bento', school: 'Escola A' },
	{ number: 7, name: 'Mangue', school: 'Escola B' },
	{ number: 17, name: 'Trilha 7', school: 'Escola de São Paulo' }
];
const numbers = (teams: { number: number }[]) => teams.map(({ number }) => number);

describe('finding a team', () => {
	it('by number, name or school, without accents', () => {
		expect(numbers(findTeams(TEAMS, ''))).toEqual([1, 7, 17]);
		expect(numbers(findTeams(TEAMS, '#1'))).toEqual([1, 17]);
		expect(numbers(findTeams(TEAMS, 'sao'))).toEqual([1, 17]);
		expect(numbers(findTeams(TEAMS, 'escola MANGUE'))).toEqual([7]);
		expect(findTeams(TEAMS, 'zzz')).toEqual([]);
	});

	it('shows the ones already followed first', () => {
		expect(numbers(followedFirst(TEAMS, ({ number }) => number === 7))).toEqual([7, 1, 17]);
	});
});

describe('which instructions', () => {
	const iphone = { userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) Safari/604.1', touchPoints: 5, isStandalone: false };
	const mac = { userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Version/18.5 Safari/605.1.15', touchPoints: 0, isStandalone: false };

	it('sends an iPhone and an iPad to the Home Screen, until they are there', () => {
		expect(needsHomeScreen(iphone)).toBe(true);
		expect(needsHomeScreen({ ...iphone, isStandalone: true })).toBe(false);
		expect(needsHomeScreen({ ...mac, touchPoints: 5 }), 'an iPad says it is a Mac').toBe(true);
		expect(needsHomeScreen(mac)).toBe(false);
	});

	it('says how to unblock in each browser', () => {
		expect(unblockSteps(iphone)[0]).toContain('Ajustes');
		expect(unblockSteps(mac)[0]).toContain('menu Safari');
		expect(unblockSteps({ ...mac, userAgent: 'Mozilla/5.0 (Linux; Android 15) Chrome/140.0 Mobile Safari/537.36' })).toHaveLength(4);
		expect(unblockSteps({ ...mac, userAgent: 'Mozilla/5.0 (X11; Linux) Gecko/20100101 Firefox/145.0' })[1]).toContain('Apague');
	});
});

describe('what became of a message', () => {
	const MESSAGE: NotificationSent = {
		id: 1, at_ms: 0, kind: 'general', title: 'T', text: 'T', link: '', teams: null, author: null, state: 'finished', captured_mode: false,
		devices: 10, delivered: 8, captured: 0, other_keys: 0, removed: 1, failed: 1, dropped: 0
	};

	it('in one line', () => {
		expect(resultText(MESSAGE)).toBe('Entregue a 8 de 10 aparelhos');
		expect(resultText({ ...MESSAGE, state: 'waiting' })).toBe('Na fila, ainda não saiu');
		expect(resultText({ ...MESSAGE, state: 'sending' })).toBe('Saindo. Entregue a 8 de 10 aparelhos');
		expect(resultText({ ...MESSAGE, state: 'cancelled' })).toBe('Cancelada antes de sair');
		expect(resultText({ ...MESSAGE, devices: 0 })).toBe('Ninguém seguia');
	});

	it('never says it was delivered when it was only captured', () => {
		expect(resultText({ ...MESSAGE, captured_mode: true, delivered: 0, captured: 10 })).toBe('Capturada, não enviada: 10 aparelhos');
	});

	it('in detail, without the zeros', () => {
		expect(resultDetails(MESSAGE).map(({ count }) => count)).toEqual([10, 8, 1, 1]);
	});

	it('says whom it was for', () => {
		expect(audienceText(null)).toBe('Quem segue o evento');
		expect(audienceText([7])).toBe('Quem segue a equipe 7');
		expect(audienceText([7, 9])).toBe('Quem segue as equipes 7, 9');
	});
});
