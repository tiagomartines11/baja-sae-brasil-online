<!--
	The table of "Pessoas". On a phone the names stay in place and the days slide
	under a finger, so the headers are there to press too.
-->
<script lang="ts">
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import { KeptSorting, type Sorting } from '#lib/components/sorting.svelte.ts';
	import { dayOf, whichDay, type Allocation } from '../allocation.ts';
	import type { Start } from './ChangeDialog.svelte';
	import SortHeader from './SortHeader.svelte';

	type Person = Allocation['people'][number];
	let { board, shown, order, open }: { board: Allocation; /** Those the filters let through. */ shown: Person[]; order: Sorting; open: (start: Start) => void } = $props();
	const days = $derived(board.days.length === 0 ? [null] : board.days);
	/** The column of a round without days has a name too. */
	const codeOf = (day: string | null) => day ?? 'place';

	// A day is sorted by what the cell says, so everybody in Projeto is together. Who cannot come is at the end.
	// svelte-ignore state_referenced_locally (the page has one, and the same always)
	const sorting = new KeptSorting<Person>(order, () => board.people, ({ id }) => id, (person, column) => {
		if (column === 'name') return person.name;
		const { text, canCome } = dayOf(board, person, column === 'place' ? null : column);
		return canCome ? text : null;
	});
</script>

<!-- It slides sideways, so the keyboard has to reach it too. -->
<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
<div class="wide" role="region" aria-label="Pessoas e dias" tabindex="0">
	<table>
		<thead><tr><SortHeader list={sorting} code="name" label={shown.length === 1 ? '1 pessoa' : `${shown.length} pessoas`} />{#each days as day (day)}<SortHeader list={sorting} code={codeOf(day)} label={whichDay(day)} />{/each}</tr></thead>
		<tbody>
			{#each sorting.arrange(shown) as person (person.id)}
				<tr>
					<th scope="row"><div><PersonPhoto code={person.photo} name={person.name} pixels={32} /><span>{person.name}<small>{person.role ?? 'Sem cargo'}</small>{#if person.included !== null}<small class:free={person.included.must_complete}>{person.included.must_complete ? 'Falta completar o cadastro' : 'Entrou sem inscrição'}</small>{/if}</span></div></th>
					{#each days as day (day)}
						{@const now = dayOf(board, person, day)}
						<td><button type="button" class:free={now.line === null && now.canCome} class:away={!now.canCome} onclick={() => open({ person, day })}><span class="visually-hidden">{person.name}, {whichDay(day)}: </span>{now.text}</button></td>
					{/each}
				</tr>
			{/each}
		</tbody>
	</table>
</div>

<style>
	.wide {
		/* The names only a screen reader reads are placed on their own: without this they made the whole page slide sideways on a phone. */
		position: relative;
		overflow-x: auto;
	}
	table {
		width: 100%;
		border-collapse: collapse;
	}
	th {
		padding: var(--space-2);
		font: 600 15px/20px var(--font-data);
		text-align: left;
	}
	/* The headers are in SortHeader.svelte. */
	th:first-child,
	thead :global(th:first-child) {
		position: sticky;
		left: 0;
		z-index: 1;
		width: 220px;
		min-width: 168px;
		background: var(--bg);
	}
	th div {
		display: flex;
		align-items: center;
		gap: var(--space-2);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-weight: 400;
		font-size: 14px;
	}
	tr {
		border-bottom: 1px solid var(--line);
	}
	td {
		min-width: 132px;
		padding: 0;
	}
	td button {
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
	td button:hover {
		background: var(--action-soft);
	}
	.free {
		color: var(--warn);
	}
	.away {
		color: var(--ink-muted);
	}
</style>
