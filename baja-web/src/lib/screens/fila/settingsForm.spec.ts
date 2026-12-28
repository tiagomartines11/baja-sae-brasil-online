/*
 * Tests for settingsForm.ts: from a queue's settings to the form, and back.
 *
 * Somebody opens the settings to change the name and saves. Everything else
 * must arrive at the server exactly as it was, or a queue would change its
 * rules without anybody having wanted it.
 */
import { describe, expect, it } from 'vitest';
import type { QueueValues } from '#lib/api/appClient.ts';
import { formOf, scheduleText, valuesOf } from './settingsForm.ts';

const values = (some: Partial<QueueValues> = {}): QueueValues => ({
	name: 'ICTS', mode: 'opens_at', opens_at: '2027-03-31T08:00', closes_at: null, allows_swap: true, allows_multiple: false,
	calls_while_waiting: true, wait_seconds: 125, ...some
});

describe('formOf and valuesOf', () => {
	it.each([values(), values({ mode: 'closed', opens_at: null, wait_seconds: null }), values({ closes_at: '2027-03-31T18:00', allows_multiple: true })])(
		'give back the same settings when nothing was changed (%#)',
		(settings) => {
			expect(valuesOf(formOf(settings))).toEqual(settings);
		}
	);

	it('shows the time a car has as minutes and seconds', () => {
		expect(formOf(values())).toMatchObject({ hasLimit: true, minutes: 2, seconds: 5 });
	});

	it('sends no limit when the box is not ticked, whatever the fields say', () => {
		expect(valuesOf({ ...formOf(values()), hasLimit: false }).wait_seconds).toBeNull();
	});

	it('takes an empty field as zero', () => {
		expect(valuesOf({ ...formOf(values()), minutes: 3, seconds: null }).wait_seconds).toBe(180);
	});
});

describe('scheduleText', () => {
	it('says when the queue opens and closes', () => {
		expect(scheduleText(values())).toBe('Abre em 31/03/2027, 08:00');
		expect(scheduleText(values({ closes_at: '2027-03-31T18:00' }))).toBe('Abre em 31/03/2027, 08:00 e fecha em 31/03/2027, 18:00');
		expect(scheduleText(values({ mode: 'closes_at', closes_at: '2027-03-31T18:00' }))).toBe('Aberta até 31/03/2027, 18:00');
		expect(scheduleText(values({ mode: 'open' }))).toBe('Aberta');
	});
});
