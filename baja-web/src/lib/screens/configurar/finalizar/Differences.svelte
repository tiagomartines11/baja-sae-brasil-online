<!-- Published against calculated: every prova, table and car that differs. And the laps that are not the scores'. -->
<script lang="ts">
	import type { FinishCheck } from './finishApi.ts';

	let { check }: { check: FinishCheck } = $props();
	const id = $props.id();
	const TITLES = { prova: '', table: 'Tabela ', awards: 'Premiação ', other: '' };
</script>

{#if check.points !== null}
	<section aria-labelledby="{id}-points">
		<h2 id="{id}-points">Publicado e calculado</h2>
		{#each check.points.groups as group, index (index)}
			<table>
				<thead>
					<tr><th scope="col">{TITLES[group.kind]}{group.name}</th><th scope="col">Publicado</th><th scope="col">Calculado</th></tr>
				</thead>
				<tbody>
					{#each group.rows as row, place (place)}
						<tr><th scope="row">{row.car === null ? row.what : `Carro ${row.car}, ${row.what}`}</th><td>{row.published}</td><td>{row.calculated}</td></tr>
					{/each}
				</tbody>
			</table>
		{/each}
	</section>
{/if}
{#if check.laps.length > 0}
	<section aria-labelledby="{id}-laps">
		<h2 id="{id}-laps">Contagem e notas</h2>
		{#each check.laps as prova (prova.id)}
			<h3>{prova.name}</h3>
			<ul>
				{#each prova.lines as line, place (place)}<li>{line}</li>{/each}
			</ul>
		{/each}
	</section>
{/if}

<style>
	h2 {
		margin-bottom: var(--space-2);
		font: 600 18px/24px var(--font-data);
	}
	h3 {
		margin: 0;
		font: 600 16px/24px var(--font-data);
	}
	table {
		width: 100%;
		margin-bottom: var(--space-4);
		border-collapse: collapse;
		table-layout: fixed;
		background: var(--surface);
		font: 400 15px/22px var(--font-data);
	}
	th,
	td {
		padding: var(--space-2) var(--space-3);
		border-bottom: 1px solid var(--line);
		text-align: right;
		vertical-align: top;
		overflow-wrap: anywhere;
	}
	th:first-child {
		width: 46%;
		text-align: left;
	}
	thead th {
		font-weight: 600;
	}
	tbody th {
		font-weight: 400;
	}
	ul {
		margin: 0 0 var(--space-4);
		padding-left: var(--space-6);
	}
</style>
