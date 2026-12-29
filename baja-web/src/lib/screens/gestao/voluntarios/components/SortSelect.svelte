<!--
	The order of a table on a phone, where its rows are cards and there is no
	header to press. On a computer it is not there. See SortHeader.svelte.
-->
<script lang="ts">
	import type { Sortable } from '#lib/components/sorting.svelte.ts';

	let {
		list,
		columns,
		usual
	}: {
		list: Sortable;
		/** The same as the headers. */
		columns: { code: string; label: string }[];
		/** The order without any choice, in words: "Quem espera há mais tempo". */
		usual: string;
	} = $props();
	const id = $props.id();
</script>

<div>
	<label for="{id}-order">Ordem</label>
	<select id="{id}-order" class="input" value={list.sort} onchange={(event) => list.sortBy(event.currentTarget.value)}>
		<option value="">{usual}</option>
		{#each columns as { code, label } (code)}
			<option value={code}>{label}</option>
			<option value="-{code}">{label}, ao contrário</option>
		{/each}
	</select>
</div>

<style>
	div {
		display: none;
	}
	@media (max-width: 899px) {
		div {
			display: grid;
			gap: var(--space-1);
			margin-bottom: var(--space-3);
			font: 600 14px/20px var(--font-data);
		}
	}
</style>
