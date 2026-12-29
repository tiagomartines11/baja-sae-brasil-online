<!-- Every day side by side: which activity needs how many. Only to read. -->
<script lang="ts">
	import { Sorting, sortRows } from '#lib/components/sorting.svelte.ts';
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { everyDay, placesOn, type Demand, type DemandLine } from '../demand.ts';
	import SortHeader from './SortHeader.svelte';

	let { demand, lines }: { demand: Demand; lines: DemandLine[] } = $props();
	const sorting = new Sorting();
	const rows = $derived(sortRows(everyDay(demand, lines), sorting.sort, ({ name, people }, column) => (column === 'name' ? name : people[demand.days.indexOf(column)])));
</script>

{#if rows.length === 0}
	<p>Nenhuma linha ainda.</p>
{:else}
	<p class="muted">Uma linha com duas atividades conta nas duas, e uma vez só no total do dia.</p>
	<!-- svelte-ignore a11y_no_noninteractive_tabindex (it scrolls, also with the keyboard) -->
	<div class="frame" role="region" aria-label="Todos os dias" tabindex="0">
		<table>
			<thead>
				<tr><SortHeader list={sorting} code="name" label="Atividade" />{#each demand.days as day (day)}<SortHeader list={sorting} code={day} label={dayLabel(day)} isNumeric />{/each}</tr>
			</thead>
			<tbody>
				{#each rows as { id, name, level, people } (id)}
					<!-- Under the activity it is part of, but only in the usual order: in another, the one above is any other. -->
					<tr><th scope="row" style:padding-left="{8 + (sorting.sort === '' ? level * 16 : 0)}px">{name}</th>{#each people as n, index (index)}<td class:none={n === 0}>{n}</td>{/each}</tr>
				{/each}
			</tbody>
			<tfoot>
				<tr>
					<th scope="row">{demand.sees_all ? 'Total do dia' : 'Total das suas linhas'}</th>
					{#each demand.days as day (day)}
						{@const places = placesOn(lines, day)}
						{@const isOver = demand.limit !== null && places > demand.limit}
						<td class:over={isOver}>{places}{#if isOver}&nbsp;<span aria-hidden="true">▲</span><span class="visually-hidden">, acima do limite</span>{/if}</td>
					{/each}
				</tr>
				{#if demand.limit !== null}<tr><th scope="row">Limite</th>{#each demand.days as day (day)}<td>{demand.limit}</td>{/each}</tr>{/if}
			</tfoot>
		</table>
	</div>
{/if}

<style>
	.muted {
		margin-bottom: var(--space-3);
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
		min-width: 64px;
		padding: var(--space-2);
		border-bottom: 1px solid var(--line);
		text-align: right;
	}
	th {
		font: 600 15px/20px var(--font-data);
	}
	/* The headers are in SortHeader.svelte. */
	thead :global(th) {
		min-width: 64px;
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
	.none {
		color: var(--ink-muted);
	}
	tfoot td {
		font-weight: 600;
	}
	.over {
		color: var(--danger);
	}
</style>
