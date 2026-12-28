<!--
	Stands in for a table while its data loads.
	Rows have the same height as real rows, so the page does not jump when the
	data arrives.
-->
<script lang="ts">
	import TableHints from './TableHints.svelte';

	let { rowCount = 12 }: { rowCount?: number } = $props();
</script>

<!-- Keeps the space of the tips that come with the real table. -->
<TableHints isPlaceholder />

<div class="wrap" aria-hidden="true">
	{#each { length: rowCount } as _, rowIndex (rowIndex)}
		<div class="row">
			<span class="placeholder" style="width: 20px; height: 20px"></span>
			<span class="placeholder" style="width: 46px; height: 28px"></span>
			<span class="placeholder" style="width: {40 + ((rowIndex * 17) % 35)}%; height: 16px"></span>
		</div>
	{/each}
</div>
<p class="visually-hidden" role="status">Carregando resultados</p>

<style>
	.wrap {
		background: var(--surface);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
	}
	.row {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		height: 57px;
		padding: 0 var(--space-3);
		border-bottom: 1px solid var(--line);
	}
	.row:last-child {
		border-bottom: 0;
	}
</style>
