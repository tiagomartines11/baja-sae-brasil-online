<!--
	The table of "Mapa": a row for each activity, under its area, and a column for
	each day. On a phone there is one day at a time, in the same table.

	A cell says in words what is missing, and its colour says it again, stronger
	the more there is: nobody has to see the colour.
-->
<script lang="ts">
	import { KeptSorting, type Sorting } from '#lib/components/sorting.svelte.ts';
	import { whichDay, type Allocation } from '../allocation.ts';
	import { balanceOf, byArea, cellWords, dayTotal, dayWords, keyOf, type MapRow } from '../map.ts';
	import AreaName from './AreaName.svelte';
	import SortHeader from './SortHeader.svelte';

	let { board, all, shown, days, order, addressOf, onopen }: {
		board: Allocation;
		all: MapRow[];
		/** Those the filter lets through. */
		shown: MapRow[];
		/** The days on the screen. [null]: reports, which have none. */
		days: (string | null)[];
		order: Sorting;
		/** Where a day opens. */
		addressOf: (day: string | null) => string;
		onopen: (activity: number, day: string | null) => void;
	} = $props();

	// Kept while HR fills places: the row they work on does not go away from under their finger.
	// svelte-ignore state_referenced_locally (the page has one, and the same always)
	const sorting = new KeptSorting<MapRow>(order, () => all, ({ id }) => id, (row, column) => (column === 'name' ? row.name : balanceOf(row.cells.get(column === 'place' ? '' : column))));
	const codeOf = (day: string | null) => day ?? 'place';
	// On a phone another day is another column: "the emptiest first" goes on being about the day on the screen.
	$effect(() => {
		const [only] = days;
		const column = sorting.sort.replace(/^-/, '');
		if (days.length === 1 && column !== '' && column !== 'name' && column !== codeOf(only)) sorting.sortBy(`${sorting.sort.startsWith('-') ? '-' : ''}${codeOf(only)}`);
	});
	const totals = $derived(days.map((day) => ({ day, total: dayTotal(board, day) })));
</script>

<table>
	<thead>
		<tr><SortHeader list={sorting} code="name" label="Atividade" />{#each days as day (day)}<SortHeader list={sorting} code={codeOf(day)} label={day === null ? 'Pessoas' : `${whichDay(day)}${day === board.now.day ? ' · hoje' : ''}`} />{/each}</tr>
		<tr class="totals">
			<td>Todas</td>
			{#each totals as { day, total } (day)}
				{@const words = dayWords(total)}
				<td>
					<a href={addressOf(day)}>
						<span class="visually-hidden">Abrir {whichDay(day)}: </span>
						<strong>{words.main}</strong>
						<span class="bar" aria-hidden="true"><i style:width="{total.asked === 0 ? 0 : ((total.asked - total.missing) / total.asked) * 100}%"></i></span>
						<span>{words.rest}</span>
						{#if day !== null}<span>{total.free === 1 ? '1 livre' : `${total.free} livres`}</span>{/if}
					</a>
				</td>
			{/each}
		</tr>
	</thead>
	<tbody>
		{#if sorting.sort === ''}
			{#each byArea(shown) as { area, rows } (area.id)}
				{#if rows[0].id !== area.id}<tr class="area"><th colspan={days.length + 1} scope="colgroup"><AreaName {area} /></th></tr>{/if}
				{#each rows as row (row.id)}{@render activity(row, false)}{/each}
			{/each}
		{:else}
			{#each sorting.arrange(shown) as row (row.id)}{@render activity(row, true)}{/each}
		{/if}
	</tbody>
</table>

{#snippet activity(row: MapRow, isAlone: boolean)}
	<tr>
		<th scope="row" class:under={row.id !== row.area.id && !isAlone}>
			{#if row.id === row.area.id}<AreaName area={row.area} />{:else}{row.name}{#if isAlone}<small><AreaName area={row.area} /></small>{/if}{/if}
		</th>
		{#each days as day (day)}
			{@const cell = row.cells.get(keyOf(day))}
			{@const words = cellWords(cell)}
			<td>
				{#if cell === undefined}<span class="nothing"><span aria-hidden="true">–</span><span class="visually-hidden">nada pedido</span></span>
				{:else}
					<button type="button" class={words.fullness} onclick={() => onopen(row.id, day)}>
						<span class="visually-hidden">{row.name}, {whichDay(day)}: {words.spoken}</span>
						<strong aria-hidden="true">{words.main}</strong><span aria-hidden="true">{words.rest}</span>
					</button>
				{/if}
			</td>
		{/each}
	</tr>
{/snippet}

<p class="legend" aria-hidden="true"><i class="few"></i>falta pouco <i class="quarter"></i>falta 1 em cada 4 <i class="third"></i>falta 1 em cada 3 ou mais <i class="over"></i>gente a mais</p>

<style>
	table {
		/* The names only a screen reader reads are placed on their own: they stay inside. */
		position: relative;
		width: 100%;
		border-collapse: separate;
		border-spacing: 2px;
		table-layout: fixed;
	}
	thead :global(.name) {
		width: 30%;
	}
	th {
		padding: var(--space-1) var(--space-2);
		font: 400 16px/22px var(--font-data);
		text-align: left;
		overflow-wrap: anywhere;
	}
	.under {
		padding-left: 28px;
	}
	.area th {
		padding-top: var(--space-4);
		font-weight: 600;
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
	}
	td {
		padding: 0;
	}
	.totals td:first-child {
		padding: var(--space-2);
		color: var(--ink-muted);
	}
	a {
		display: grid;
		min-height: 104px;
		padding: var(--space-2);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
		text-decoration: none;
	}
	a:hover,
	button:hover {
		border-color: var(--action);
	}
	a strong {
		color: var(--ink);
		font: 700 28px/32px var(--font-display);
	}
	.bar {
		height: 6px;
		margin: var(--space-1) 0;
		overflow: hidden;
		border-radius: 3px;
		background: var(--surface-sunken);
	}
	.bar i {
		display: block;
		height: 100%;
		background: var(--ink-muted);
	}
	button {
		display: grid;
		align-content: center;
		width: 100%;
		min-height: 60px;
		padding: var(--space-1) var(--space-2);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--fill, transparent);
		color: var(--ink);
		font: 400 14px/18px var(--font-body);
		text-align: left;
		cursor: pointer;
		overflow-wrap: anywhere;
	}
	button strong {
		font: 600 18px/24px var(--font-data);
	}
	.full strong {
		color: var(--ok);
	}
	.nothing {
		display: grid;
		place-items: center start;
		min-height: 60px;
		padding: 0 var(--space-2);
		color: var(--ink-muted);
	}
	/* One colour that grows with what is missing. */
	.few {
		--fill: color-mix(in srgb, var(--warn) 10%, var(--surface));
	}
	.quarter {
		--fill: color-mix(in srgb, var(--warn) 24%, var(--surface));
	}
	.third {
		--fill: color-mix(in srgb, var(--warn) 42%, var(--surface));
	}
	.over {
		--fill: var(--info-soft);
	}
	.legend {
		margin-top: var(--space-3);
		color: var(--ink-muted);
		font-size: 14px;
	}
	.legend i {
		display: inline-block;
		width: 14px;
		height: 14px;
		margin: 0 var(--space-1) 0 var(--space-2);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-plate);
		background: var(--fill);
		vertical-align: -2px;
	}
	@media (max-width: 899px) {
		thead :global(.name) {
			width: 50%;
		}
	}
</style>
