/* Tests for ownPages.ts: the links to the volunteers' pages, for small roles too. */
import { describe, expect, it } from 'vitest';
import { ownPages } from './ownPages';

/** The names of the links of somebody with these permissions. */
const labels = (permissions: string[], leads_activity = false) => ownPages({ user: { leads_activity }, mayDo: (one) => permissions.includes(one) }).map(({ label }) => label);

describe('ownPages', () => {
	it('gives the caterer the kitchen, and nothing of HR', () => {
		// Início said "não há nada aqui para você" to them.
		expect(labels(['voluntario.read_kitchen'])).toEqual(['Lista da cozinha']);
		// Who may read people's health data reads the same list, which has the allergies.
		expect(labels(['voluntario.read_sensitive'])).toEqual(['Lista da cozinha']);
	});

	it('gives who leads an activity their page', () => {
		expect(labels(['voluntario.demand'], true)).toEqual(['Atividades que lidero']);
	});

	it('gives HR the management, and "Atividades que lidero" only when they lead one', () => {
		const hr = ['voluntario.manage', 'voluntario.demand'];
		expect(labels(hr)).toEqual(['Gestão de voluntários']);
		expect(labels(hr, true)).toEqual(['Atividades que lidero', 'Gestão de voluntários']);
	});

	it('gives SAE’s staff, who only read, the management too', () => {
		expect(labels(['voluntario.read'])).toEqual(['Gestão de voluntários']);
	});

	it('gives nothing to a judge, a volunteer or a visitor', () => {
		expect(labels(['prova.enter_scores'])).toEqual([]);
		expect(ownPages({ user: null, mayDo: () => false })).toEqual([]);
	});
});
