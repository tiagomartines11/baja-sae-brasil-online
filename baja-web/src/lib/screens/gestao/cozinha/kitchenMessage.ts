/**
 * The kitchen's list as a message for WhatsApp: whoever cooks does not log in,
 * so HR or SAE's staff send it. Lines and no table, because a table breaks on
 * a phone. Numbers only: the list it comes from has nobody's name.
 */
import { dayLabel, momentLabel } from '#lib/screens/voluntarios/dates.ts';
import type { Kitchen, KitchenCount, KitchenList } from './kitchen.ts';

const people = (count: number): string => (count === 0 ? 'nenhuma pessoa' : count === 1 ? '1 pessoa' : `${count} pessoas`);

/** @param copiedAt an ISO moment. Who reads the message must see how old its numbers are */
export function kitchenMessage(round: Pick<Kitchen, 'event_name' | 'name'>, list: KitchenList, copiedAt: string): string {
	/** One day, or those with no day yet. What nobody has on that day is left out. */
	const block = (title: string, of: (count: KitchenCount) => number): string => {
		const lines: [string, KitchenCount][] = [
			...list.restrictions.map(({ name, count }): [string, KitchenCount] => [name, count]),
			// Beside the restrictions, so that a day is never read as "no restrictions" when there is something we do not know.
			['Escreveu algo, ainda vamos conferir', list.unnamed],
			['Marcou “Outra” sem dizer qual', list.untold],
			['Não respondeu', list.silent]
		];
		const here = lines.filter(([, count]) => of(count) > 0).map(([name, count]) => `- ${name}: ${of(count)}`);
		const eating = of(list.everybody);
		return [`${title}: ${people(eating)}`, ...(eating > 0 && here.length === 0 ? ['- Nenhuma restrição'] : here)].join('\n');
	};

	return [
		`Restrições alimentares\n${round.event_name}: ${round.name}\nCopiado em ${momentLabel(copiedAt)}`,
		...list.days.map((day, index) => block(dayLabel(day), ({ days }) => days[index])),
		...(list.everybody.no_day > 0 ? [block('Ainda sem dia definido', ({ no_day }) => no_day)] : []),
		[...unknownLines(list), 'Quem tem duas restrições conta nas duas.'].join('\n')
	].join('\n\n');
}

/** Whom we do not know how to feed yet, in the whole event. */
function unknownLines({ unnamed, untold, silent }: KitchenList): string[] {
	const line = (count: number, one: string, many: string) => (count === 0 ? [] : [`- ${people(count)} ${count === 1 ? one : many}`]);
	const lines = [
		...line(unnamed.people, 'escreveu algo que ainda vamos conferir', 'escreveram algo que ainda vamos conferir'),
		...line(untold.people, 'marcou “Outra” e não escreveu qual', 'marcaram “Outra” e não escreveram qual'),
		...line(silent.people, 'não respondeu', 'não responderam')
	];
	return lines.length === 0 ? [] : ['Ainda não sabemos tudo. No evento inteiro:', ...lines, ''];
}
