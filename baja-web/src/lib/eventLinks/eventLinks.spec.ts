/*
 * Tests for the links of an event's page: rules.ts and sections.ts.
 *
 * The list of good and bad names and addresses is a file of the server's tests.
 * Both sides read the same one, so the screen can never accept what the server
 * then refuses, nor the other way round.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { problemOfAddress, problemOfName } from './rules';
import { isSafe, linksBySection, siteOf } from './sections';

const examples: { addresses: [string, boolean][]; names: [string, boolean][] } = JSON.parse(
	readFileSync(new URL('../../../../baja-php/tests/Unit/EventLinks/examples.json', import.meta.url), 'utf8')
);

describe('what may be a link', () => {
	it.each(examples.addresses)('the address %j: %s', (address, isRight) => {
		expect(problemOfAddress(address) === '', problemOfAddress(address)).toBe(isRight);
		// Whatever passes is safe to draw.
		if (isRight) expect(isSafe(address)).toBe(true);
	});
	it.each(examples.names)('the name %j: %s', (name, isRight) => {
		expect(problemOfName(name) === '', problemOfName(name)).toBe(isRight);
	});
	it('spaces pasted around it do not matter', () => {
		expect(problemOfAddress('  https://example.org/a \n')).toBe('');
	});
});

describe('the page', () => {
	const link = (section: string, name: string) => ({ section, name, address: 'https://example.org/' });

	it('has the sections in their order, without the empty ones', () => {
		const groups = linksBySection([link('other', 'Hotéis'), link('bulletins', 'Informativo 2'), link('regulation', 'Regulamento'), link('bulletins', 'Informativo 1')]);
		expect(groups.map(({ title, links }) => [title, ...links.map(({ name }) => name)])).toEqual([
			['Regulamento', 'Regulamento'],
			['Informativos', 'Informativo 2', 'Informativo 1'],
			['Outros', 'Hotéis']
		]);
		expect(linksBySection([])).toEqual([]);
	});

	it('says where a link leads', () => {
		expect(siteOf('https://www.saebrasil.org.br/2027/regulamento.pdf')).toBe('saebrasil.org.br');
		expect(siteOf('https://drive.google.com/file/d/1')).toBe('drive.google.com');
	});

	it('would not draw a program as a link', () => {
		for (const address of ['javascript:alert(1)', 'http://example.org/', '']) expect(isSafe(address)).toBe(false);
	});
});
