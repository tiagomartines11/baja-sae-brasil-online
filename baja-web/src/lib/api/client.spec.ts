/*
 * Tests for client.ts, the file that talks to the results API.
 *
 * These tests never touch the network: they check how addresses are built
 * and which message a failure gives.
 */
import { describe, expect, it } from 'vitest';
import { ApiError, buildEndpointUrl, messageForFailure } from './client';

describe('buildEndpointUrl', () => {
	it('builds the address the API documents for an event', () => {
		expect(buildEndpointUrl('evento', { evt: '26BR' })).toBe('/api/resultados/evento.php?evt=26BR');
	});

	it('joins several parameters with &', () => {
		expect(buildEndpointUrl('resultado', { evt: '26BR', id: '26BR_GER' })).toBe(
			'/api/resultados/resultado.php?evt=26BR&id=26BR_GER'
		);
	});

	it('refuses a value with characters an id never has', () => {
		// Someone could type anything in the address bar. Letters, digits and
		// "_" are all a real id contains, so everything else is stopped here
		// and never becomes part of an address we call.
		expect(() => buildEndpointUrl('evento', { evt: '26BR&x=1' })).toThrow(ApiError);
		expect(() => buildEndpointUrl('evento', { evt: '../etc' })).toThrow(ApiError);
		expect(() => buildEndpointUrl('evento', { evt: '' })).toThrow(ApiError);
	});
});

describe('messageForFailure (what the visitor reads when a request fails)', () => {
	it('says the result does not exist for a 404', () => {
		expect(messageForFailure(404, 'not_found')).toContain('não existe');
	});

	it('says to wait when the rate limit is hit (429)', () => {
		expect(messageForFailure(429, null)).toContain('Muitas consultas');
	});

	it('names the API\'s error code for a bad parameter (400)', () => {
		expect(messageForFailure(400, 'unknown_parameter')).toContain('unknown_parameter');
	});

	it('gives a general message for anything else', () => {
		expect(messageForFailure(500, 'internal_error')).toContain('Tente de novo');
	});
});
