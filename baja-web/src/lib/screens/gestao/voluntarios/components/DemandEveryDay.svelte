<!-- Every day side by side: which activity needs how many. Only to read. -->
<script lang="ts">
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { everyDay, placesOn, type Demand, type DemandLine } from '../demand.ts';

	let { demand, lines }: { demand: Demand; lines: DemandLine[] } = $props();
	const rows = $derived(everyDay(demand, lines));
</script>

{#if rows.length === 0}
	<p>Nenhuma linha ainda.</p>
{:else}
	<p class="muted">Uma linha com duas atividades conta nas duas, e uma vez só no total do dia.</p>
	<!-- svelte-ignore a11y_no_noninteractive_tabindex (it scrolls, also with the keyboard) -->
	<div class="frame" role="region" aria-label="Todos os dias" tabindex="0">
		<table>
			<thead>
				<tr><th scope="col">Atividade</th>{#each demand.days as day (day)}<th scope="col">{dayLabel(day)}</th>{/each}</tr>
			</thead>
			<tbody>
				{#each rows as { id, name, level, people } (id)}
					<tr><th scope="row" style:padding-left="{8 + level * 16}px">{name}</th>{#each people as n, index (index)}<td class:none={n === 0}>{n}</td>{/each}</tr>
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
	th:first-child {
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
