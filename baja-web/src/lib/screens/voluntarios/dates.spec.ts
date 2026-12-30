/* Tests for dates.ts. A wrong day here would send a volunteer to the event on the wrong date. */
import { describe, expect, it } from 'vitest';
import { dayAfter, dayLabel, dayRange, daysBetween, momentLabel } from './dates';

describe('days', () => {
	it('shows the day of the week that the calendar shows', () => {
		expect(dayLabel('2027-03-19')).toBe('sex., 19/03');
	});

	it('writes a range the way people say it', () => {
		expect(dayRange('2027-03-18', '2027-03-21')).toBe('18 a 21 de março de 2027');
		expect(dayRange('2027-03-30', '2027-04-02')).toBe('30 de março a 2 de abril de 2027');
		expect(dayRange('2027-12-30', '2028-01-02')).toBe('30 de dezembro de 2027 a 2 de janeiro de 2028');
		expect(dayRange('2027-03-18', '2027-03-18')).toBe('18 de março de 2027');
	});

	it('goes from one day to the next across months and years', () => {
		expect(dayAfter('2028-02-28')).toBe('2028-02-29'); // a leap year
		expect(daysBetween('2027-12-31', '2028-01-01')).toEqual(['2027-12-31', '2028-01-01']);
	});
});

describe('momentLabel', () => {
	it("shows the deadline on Brasília's clock, wherever the person is", () => {
		// 02:59 of the 21st in London is still 23:59 of the 20th in Brasília.
		expect(momentLabel('2027-01-21T02:59:00+00:00')).toBe('20/01 às 23:59');
	});
});
