<!--
	How many people a whole event needs: every round of it together, by activity
	and by what the lines ask for. Only to read. HR sees everything, and who leads
	an activity sees only the lines of theirs.
-->
<script lang="ts">
	import { Sorting, sortRows } from '#lib/components/sorting.svelte.ts';
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import DayButtons from './components/DayButtons.svelte';
	import SortHeader from './components/SortHeader.svelte';
	import { demandQuery } from './demandBoard.svelte.ts';
	import { eventTable, missingLine, sumOf, type EventDemand, type Places } from './eventDemand.ts';
	import { counted } from './rounds.ts';
	import { API } from './words.ts';

	let { program, round, activity = null }: { program: string; /** Any round of the event. */ round: number; /** For who leads one. */ activity?: number | null } = $props();

	const WHOLE = 'evento';
	const screen = loadScreen<EventDemand>(() => `${API}/round/demand/event${demandQuery(program, activity)}&round=${round}`);
	let shown = $state(WHOLE);
	/** The same on every day. */
	const sorting = new Sorting();
	const ALL = 'total';
	const neededIn = (of: Record<string, Places>) => sumOf(Object.values(of)).needed;
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver esta página.">
	{#snippet children(data: EventDemand)}
		{@const day = shown === WHOLE ? null : shown}
		{@const { columns, rows, total } = eventTable(data, day)}
		{@const sorted = sortRows(rows, sorting.sort, ({ name, cells }, column) => (column === 'name' ? name : cells[column === ALL ? columns.length : columns.findIndex(({ key }) => key === column)].needed))}
		{@const all = sumOf(Object.values(data.total))}
		<h2>{data.name}</h2>
		<p>Soma: {data.rounds.map(({ name }) => name).join('; ')}.{#if !data.sees_all}&nbsp;Só as linhas com as atividades que você lidera.{/if}</p>
		{#if all.needed === 0}
			<p>Nenhuma linha ainda.</p>
		{:else}
			<DayButtons
				chosen={shown}
				onchoose={(value) => (shown = value)}
				days={[{ value: WHOLE, name: 'O evento inteiro', text: counted(all.needed, 'lugar', 'lugares') }, ...Object.keys(data.by_day).map((one) => ({ value: one, name: dayLabel(one), text: String(neededIn(data.by_day[one])) }))]}
			/>
			<ul>
				<li>Cada lugar é uma pessoa em um dia: quem trabalha três dias ocupa três.</li>
				<li>Uma linha com duas atividades conta nas duas, e uma vez só no total.</li>
				{#if all.or_above > 0}<li>“Ou acima”: quantos desses lugares também aceitam cargos mais altos.</li>{/if}
				{#if all.filled === null}<li>Quantos lugares já têm gente aparece aqui quando todos estes resultados saírem.</li>{/if}
			</ul>
			<!-- svelte-ignore a11y_no_noninteractive_tabindex (it scrolls, also with the keyboard) -->
			<div class="frame" role="region" aria-label="Lugares por atividade e cargo" tabindex="0">
				<table>
					<thead>
						<tr><SortHeader list={sorting} code="name" label="Atividade" />{#each columns as { key, name } (key)}<SortHeader list={sorting} code={key} label={name} isNumeric />{/each}<SortHeader list={sorting} code={ALL} label="Total" isNumeric /></tr>
					</thead>
					<tbody>
						{#each sorted as { id, name, cells } (id)}
							<tr><th scope="row">{name}</th>{#each cells as cell, index (index)}{@render places(cell, (all.filled ?? 0) > 0)}{/each}</tr>
						{/each}
					</tbody>
					<tfoot>
						<tr><th scope="row">{data.sees_all ? 'Total' : 'Total das suas linhas'}</th>{#each total as cell, index (index)}{@render places(cell, (all.filled ?? 0) > 0)}{/each}</tr>
					</tfoot>
				</table>
			</div>
		{/if}
	{/snippet}
</LoadedPage>

<!-- Before anybody has a place, "missing" would only say the same number again. -->
{#snippet places(cell: Places, saysMissing: boolean)}
	<td class:none={cell.needed === 0}>
		{cell.needed}
		{#if saysMissing && cell.needed > 0}<small>{missingLine(cell)}</small>{/if}
		{#if cell.or_above > 0}<small>{cell.or_above} ou acima</small>{/if}
	</td>
{/snippet}

<style>
	h2 {
		font: 600 18px/28px var(--font-data);
	}
	ul {
		margin: 0 0 var(--space-4);
		padding-left: var(--space-6);
		color: var(--ink-muted);
	}
	.frame {
		overflow-x: auto;
	}
	table {
		border-collapse: collapse;
		font-variant-numeric: tabular-nums;
	}
	th,
	td {
		min-width: 92px;
		padding: var(--space-2);
		border-bottom: 1px solid var(--line);
		text-align: right;
		vertical-align: top;
	}
	th {
		font: 600 15px/20px var(--font-data);
	}
	/* The headers are in SortHeader.svelte. */
	thead :global(th) {
		min-width: 92px;
		max-width: 132px;
		vertical-align: bottom;
	}
	th:first-child,
	thead :global(th:first-child) {
		position: sticky;
		left: 0;
		min-width: 132px;
		background: var(--bg);
		text-align: left;
		overflow-wrap: anywhere;
	}
	td:last-child,
	tfoot td {
		font-weight: 600;
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		font-weight: 400;
		line-height: 20px;
		white-space: nowrap;
	}
	.none {
		color: var(--ink-muted);
	}
</style>
