<!--
	"Como fica no site": the resultado as its page draws it, by the page's own
	components. Its place has one height, and the table scrolls inside it.
-->
<script lang="ts">
	import type { ResultTableAnswer } from '#lib/api/types.ts';
	import ResultsTable from '#lib/screens/resultados/components/ResultsTable.svelte';
	import { OFFICIAL_ORDER, sortRowKeys, type SortChoice } from '#lib/screens/resultados/sorting.ts';
	import { buildDisplayTable } from '#lib/screens/resultados/tableModel.ts';
	import type { ResultadoPreview } from './resultadoModel.ts';

	let { table, event, isOld, nothing }: { table: ResultadoPreview['table'] | null; event: string; /** Of a text before this one. */ isOld: boolean; /** Why there is none. */ nothing: string } = $props();

	let width = $state(0);
	let sortChoice = $state.raw<SortChoice>(OFFICIAL_ORDER);
	const shown = $derived(table === null ? null : buildDisplayTable(table as ResultTableAnswer));
	const columns = $derived(shown?.valueColumns.length ?? 0);
	// The column it was sorted by may be gone, or be another one.
	$effect.pre(() => {
		if (typeof sortChoice.column === 'object' && sortChoice.column.valueColumn >= columns) sortChoice = OFFICIAL_ORDER;
	});
	/** A new table starts where somebody had slid the one before to. */
	let scrolledBy = $state(0);
	const rows = $derived(shown === null ? [] : sortRowKeys(shown.rowsByKey, shown.rankingOrder, sortChoice).map((key) => shown.rowsByKey.get(key)!));
</script>

<div class="whole">
<p class="note">
	{#if table === null}{nothing}
	{:else}Nada daqui é salvo.{table.spoilers_active ? ' O evento está com spoilers: aqui aparece o que o público vê.' : ''}{isOld ? ' Calculando…' : ''}{/if}
</p>
<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
<div class="place" bind:clientWidth={width} role="group" aria-label="Como fica no site" tabindex="0">
	{#if table !== null && shown !== null}
		{#if table.rows.length === 0}
			<p class="empty">Nenhum carro para mostrar: {table.provas.length === 0 ? 'marque as provas que ele lê.' : 'as provas marcadas ainda não têm notas.'}</p>
		{:else}
			<!-- Another answer, another table: nothing in it slides. -->
			{#key table}<ResultsTable valueColumns={shown.valueColumns} {rows} availableWidth={width} {sortChoice} onSort={(choice) => (sortChoice = choice)} teamAddressFor={(car) => `/resultados?evt=${event}&equipe=${car}`} bind:scrolledBy />{/key}
		{/if}
	{/if}
</div>
</div>

<style>
	.whole {
		display: flex;
		flex-direction: column;
		height: 100%;
	}
	.note {
		min-height: 28px;
		color: var(--ink-muted);
		font-size: 14px;
	}
	.place {
		flex: 1;
		min-height: 0;
		overflow-y: auto;
		scrollbar-gutter: stable;
	}
	.empty {
		padding: var(--space-4);
		color: var(--ink-muted);
	}
</style>
