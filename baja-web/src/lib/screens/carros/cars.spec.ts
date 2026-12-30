/** What the screens of an event's cars work out before drawing anything. */
import { describe, expect, it } from 'vitest';
import type { CarTeam, EventCar, FilledCar } from '#lib/api/appClient.ts';
import { carForm, carSave, carsToAdd, EMPTY, newCar, numberProblems, problemsByRow, refilled, rowsToRepeat, startOf, stateOptions, teamChoices } from './cars.ts';
import { carAddress, carIn, eventIn } from './place.ts';

const filled = (number: number | null, changes: Partial<FilledCar> = {}): FilledCar => ({ event: '25BR', number, name: `Carro ${number}`, short_name: null, school: 'Escola de Lá', short_school: null, city: 'Lá', state: 'SP', team_id: null, ...changes });
const here = (number: number, changes: Partial<EventCar> = {}): EventCar => ({ number, version: '0123456789abcdef', name: `Carro ${number}`, short_name: null, school: null, short_school: null, city: null, state: null, team_id: null, present: true, disqualified: false, ...changes });
const team = (last_cars: FilledCar[], campus: string | null = null): CarTeam => ({ id: 7, name: 'Baja Lá', active: true, school: 'Escola de Lá', campus, city: 'Lá', last_cars });

describe('one new car', () => {
	it('starts from the team\'s last car whose number is free', () => {
		const two = team([filled(5), filled(6)]);
		expect(startOf(two, new Set()).number).toBe(5);
		expect(startOf(two, new Set([5])).number).toBe(6);
		// Both are taken: the names still help, and the person chooses a number.
		expect(startOf(two, new Set([5, 6]))).toMatchObject({ number: null, name: 'Carro 5' });
	});

	it('keeps what the person typed when another team is chosen', () => {
		const first = filled(5, { team_id: 1 });
		let form = refilled(carForm(EMPTY), EMPTY, first);
		expect(form).toMatchObject({ number: 5, name: 'Carro 5', team_id: 1 });
		form.city = 'Digitada';
		form = refilled(form, first, filled(8, { team_id: 2, city: 'Outra' }));
		expect(form).toMatchObject({ number: 8, name: 'Carro 8', city: 'Digitada', team_id: 2 });
		// Without a team, what the team had filled in goes away too.
		expect(refilled(form, filled(8, { team_id: 2 }), EMPTY)).toMatchObject({ number: null, name: '', city: 'Digitada', team_id: null });
	});

	it('sends null for what is empty', () => {
		expect(newCar(carForm(EMPTY))).toEqual({ number: 0, name: '', short_name: null, school: null, short_school: null, city: null, state: null, team_id: null, present: true });
		expect(carSave(carForm(here(1)), '  ')).toMatchObject({ reason: null, disqualified: false });
	});
});

describe('adding many', () => {
	it('chooses all but those that are here already', () => {
		const rows = rowsToRepeat([filled(1, { team_id: 7 }), filled(2, { team_id: 7 }), filled(3), filled(4)], [here(9, { team_id: 7 }), here(3), here(4, { name: 'Outro' })]);
		expect(rows.map(({ isChosen, note }) => [isChosen, note])).toEqual([
			[false, 'A equipe já tem o carro 9'],
			[false, 'A equipe já tem o carro 9'],
			[false, 'Já está neste evento'],
			[true, '']
		]);
	});

	it('says what is wrong with each number, only in the chosen rows', () => {
		const rows = rowsToRepeat([filled(1), filled(1), filled(2), filled(null), filled(1000), filled(6)], [here(2, { name: 'Dono' })]);
		expect([...numberProblems(rows, [here(2, { name: 'Dono' })])]).toEqual([
			[0, 'Repetido nesta lista'],
			[1, 'Repetido nesta lista'],
			[2, 'Já é de Dono'],
			[3, 'Use um número de 1 a 999'],
			[4, 'Use um número de 1 a 999']
		]);
		rows[0]!.isChosen = false;
		expect(numberProblems(rows, []).has(1)).toBe(false);
	});

	it('gives each answer of the server to its row, whichever were sent', () => {
		const rows = rowsToRepeat([filled(1), filled(2), filled(3)], []);
		rows[0]!.isChosen = false;
		rows[2]!.number = 30;
		expect(carsToAdd(rows).map(({ number, name }) => [number, name])).toEqual([[2, 'Carro 2'], [30, 'Carro 3']]);
		expect([...problemsByRow({ '1.number': 'Já é de outro.', reason: 'Diga por quê.' }, rows)]).toEqual([[2, 'Já é de outro.']]);
	});
});

it('offers the state that an old car has, whatever it is', () => {
	expect(stateOptions('T1').at(-1)).toBe('T1');
	expect(stateOptions('SP').filter((state) => state === 'SP')).toHaveLength(1);
});

it('says the campus only when there is more than one', () => {
	expect(teamChoices([team([filled(1)]), team([filled(1)], 'Sul')]).map(({ school }) => school)).toEqual(['Escola de Lá', 'Escola de Lá, campus Sul']);
});

it('reads its own addresses', () => {
	const read = (address: string) => new URL(address, 'http://x').searchParams;
	expect([eventIn(read(carAddress('26BR', 12))), carIn(read(carAddress('26BR', 12)))]).toEqual(['26BR', 12]);
	expect([carIn(read(carAddress('26BR', 'new'))), carIn(read('?evt=26BR&carro=x')), eventIn(read('?evt=26'))]).toEqual(['new', null, null]);
});
