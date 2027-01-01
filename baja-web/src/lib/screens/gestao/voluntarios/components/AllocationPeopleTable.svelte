<!--
	The table of "Pessoas". The name opens the summary. A day opens the window
	where HR changes it; whoever only reads gets the summary there too.

	On a phone each row is a card, all of them as tall as each other, and the days
	are two by two: nothing slides sideways. The order is then in SortSelect.

	Initials and no photos: with 300 people, a photo each would be 300 more things
	to load on a bad signal. The photo is in the summary.
-->
<script lang="ts">
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import { KeptSorting, type Sorting } from '#lib/components/sorting.svelte.ts';
	import { whichDay, type Allocation } from '../allocation.ts';
	import { personValue, type PersonRow } from '../map.ts';
	import SortHeader from './SortHeader.svelte';
	import SortSelect from './SortSelect.svelte';
	import type { Actions } from './WithMap.svelte';

	let { board, all, shown, order, actions }: { board: Allocation; all: PersonRow[]; /** Those the filters let through. */ shown: PersonRow[]; order: Sorting; actions: Actions } = $props();
	const days = $derived(board.days.length === 0 ? [null] : board.days);
	/** The column of a round without days has a name too. */
	const codeOf = (day: string | null) => day ?? 'place';
	// A day is sorted by what the cell says, so everybody in Projeto is together. Who cannot come is at the end.
	// svelte-ignore state_referenced_locally (the page has one, and the same always)
	const sorting = new KeptSorting<PersonRow>(order, () => all, ({ person }) => person.id, personValue);
	const columns = $derived([{ code: 'name', label: 'Nome' }, { code: 'role', label: 'Cargo' }, { code: 'asked', label: 'Pediu' }, ...days.map((day) => ({ code: codeOf(day), label: whichDay(day) })), { code: 'busy', label: board.days.length === 0 ? 'Lugares' : 'Dias com lugar' }]);
</script>

<SortSelect list={sorting} {columns} usual="A ordem da lista" />
<p class="count">{shown.length === 1 ? '1 pessoa' : `${shown.length} pessoas`}</p>
<table>
	<thead><tr>{#each columns as { code, label } (code)}<SortHeader list={sorting} {code} {label} isNumeric={code === 'busy'} />{/each}</tr></thead>
	<tbody>
		{#each sorting.arrange(shown) as { person, asked, days: theirs, busy } (person.id)}
			<tr>
				<th scope="row">
					<button type="button" class="name" onclick={() => actions.show(person)}>
						<PersonPhoto code={null} name={person.name} pixels={32} />
						<span><strong>{person.name}</strong>{#if person.included !== null}<small class:free={person.included.must_complete}>{person.included.must_complete ? 'Falta completar o cadastro' : 'Entrou sem inscrição'}</small>{/if}</span>
					</button>
				</th>
				<td class="role">{person.role ?? 'Sem cargo'}</td>
				<td class="asked"><span class="on-phone">{asked === null ? 'Não pediu nada' : 'Pediu '}</span>{asked ?? ''}</td>
				{#each theirs as { day, text, line, canCome, area, outside } (day)}
					<td class="day">
						<button type="button" class:free={line === null && canCome} class:away={!canCome} style:--area={area === null ? 'transparent' : `var(--area-${area.colour})`} onclick={() => (actions.mayChange ? actions.open({ person, day }) : actions.show(person))}>
							<span class="visually-hidden">{person.name}, {whichDay(day)}: </span>
							<small class="on-phone" aria-hidden="true">{whichDay(day)}</small>
							<span class="text">{text}</span>
							{#if outside !== ''}<small class="outside">{outside}</small>{/if}
						</button>
					</td>
				{/each}
				<td class="busy">{busy}</td>
			</tr>
		{/each}
	</tbody>
</table>

<style>
	.count {
		margin-bottom: var(--space-2);
		color: var(--ink-muted);
	}
	table {
		width: 100%;
		border-collapse: collapse;
	}
	tr {
		/* The names only a screen reader reads stay inside their row. */
		position: relative;
		border-bottom: 1px solid var(--line);
	}
	th {
		padding: 0;
		font: 400 15px/20px var(--font-body);
		text-align: left;
	}
	td {
		padding: var(--space-1) var(--space-2);
		font-size: 15px;
		line-height: 20px;
	}
	.busy {
		text-align: right;
		font-variant-numeric: tabular-nums;
	}
	button {
		width: 100%;
		min-height: 56px;
		padding: var(--space-1) var(--space-2);
		border: 0;
		background: none;
		color: var(--ink);
		font: 400 15px/20px var(--font-body);
		text-align: left;
		cursor: pointer;
	}
	button:hover {
		background: var(--action-soft);
	}
	.name {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-width: 180px;
	}
	.name > span {
		min-width: 0;
	}
	strong {
		font: 600 16px/20px var(--font-data);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 18px;
	}
	td.day {
		padding: 0 2px;
	}
	/* The colour of the area, beside its name. */
	.day button {
		border-left: 4px solid var(--area);
	}
	button.free,
	small.free,
	small.outside {
		color: var(--warn);
	}
	button.away {
		color: var(--ink-muted);
	}
	.on-phone {
		display: none;
	}
	@media (max-width: 899px) {
		table,
		tbody {
			display: block;
		}
		thead {
			display: none;
		}
		tr {
			display: grid;
			grid-template-columns: repeat(2, minmax(0, 1fr));
			gap: 0 var(--space-2);
			padding: var(--space-2) 0;
		}
		th {
			grid-column: 1 / -1;
		}
		.name {
			min-width: 0;
			height: 52px;
			padding-inline: 0;
		}
		/* One line each, whatever is written there. The whole of it is one touch away. */
		strong,
		small,
		.text,
		.role,
		.asked {
			display: block;
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}
		.role,
		.asked {
			height: 24px;
			padding: 0;
			color: var(--ink-muted);
		}
		.busy {
			display: none;
		}
		td.day {
			min-width: 0;
			margin-top: var(--space-1);
			padding: 0;
		}
		.day button {
			height: 64px;
			padding: 2px var(--space-2);
			background: var(--surface);
		}
		small.on-phone {
			display: block;
		}
		.asked .on-phone {
			display: inline;
		}
	}
</style>
