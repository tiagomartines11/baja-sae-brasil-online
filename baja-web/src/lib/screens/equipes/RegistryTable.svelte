<!--
	A table of the registry: it sorts by its headers, scrolls sideways when the
	screen is narrow, and starts with the first rows only.

		<RegistryTable label="Equipes" {columns} {rows} keyOf={(team) => team.id}>
			{#snippet cell(team, column)}...{/snippet}
		</RegistryTable>
-->
<script lang="ts" generics="Row">
	import type { Snippet } from 'svelte';
	import ColumnSortHeader from '#lib/components/ColumnSortHeader.svelte';
	import { sortRows, type ColumnSort, type SortValue } from '#lib/components/columnSort.ts';
	import SidewaysScroller from '#lib/components/SidewaysScroller.svelte';

	interface Column {
		id: string;
		label: string;
		/** Pixels. The columns keep this proportion when there is room to spare. */
		width: number;
		numeric?: boolean;
		/** What the row is sorted by. Without it the column does not sort: it only has buttons. */
		value?: (row: Row) => SortValue;
	}

	let {
		label,
		columns,
		rows,
		keyOf,
		cell,
		empty
	}: {
		/** What the table is, for screen readers. */
		label: string;
		columns: Column[];
		/** In the table's own order. */
		rows: Row[];
		keyOf: (row: Row) => string | number;
		cell: Snippet<[Row, string]>;
		/** Said in place of a table without rows. */
		empty: string;
	} = $props();

	/** Drawing 1600 rows at once is slow on a phone, and nobody reads them all. */
	const FEW = 100;

	let room = $state(0);
	let sort = $state.raw<ColumnSort>(null);
	let showsAll = $state(false);

	const width = $derived(columns.reduce((sum, column) => sum + column.width, 0));
	const sorted = $derived.by(() => {
		const valueOf = columns.find(({ id }) => id === sort?.column)?.value;
		return sort === null || valueOf === undefined ? rows : sortRows(rows, valueOf, sort.direction);
	});
	const shown = $derived(showsAll ? sorted : sorted.slice(0, FEW));
</script>

<div bind:clientWidth={room}>
	{#if rows.length === 0}
		<p class="empty">{empty}</p>
	{:else}
		<SidewaysScroller scrolls={room > 0 && width > room} {label}>
			<table style:width="{Math.max(width, room - 2)}px">
				<colgroup>
					{#each columns as column (column.id)}<col style:width="{(100 * column.width) / width}%" />{/each}
				</colgroup>
				<thead>
					<tr>
						{#each columns as column (column.id)}
							{#if column.value}
								<ColumnSortHeader column={column.id} label={column.label} numeric={column.numeric} {sort} onsort={(next) => (sort = next)} />
							{:else}
								<th scope="col"><span class="visually-hidden">{column.label}</span></th>
							{/if}
						{/each}
					</tr>
				</thead>
				<tbody>
					{#each shown as row (keyOf(row))}
						<tr>
							{#each columns as column (column.id)}
								<td class:numeric={column.numeric}>{@render cell(row, column.id)}</td>
							{/each}
						</tr>
					{/each}
				</tbody>
			</table>
		</SidewaysScroller>
		{#if shown.length < rows.length}
			<button type="button" class="button more" onclick={() => (showsAll = true)}>Mostrar todas as {rows.length} linhas</button>
		{/if}
	{/if}
</div>

<style>
	table {
		border-collapse: separate;
		border-spacing: 0;
		/* Fixed widths: other rows at the top move no column. */
		table-layout: fixed;
	}
	thead {
		--header-side: var(--space-3);
	}
	thead th {
		/* Holds the hidden label of a column of buttons, which would widen the page on a phone. */
		position: relative;
		border-bottom: 1px solid var(--line-strong);
	}
	td {
		height: 52px;
		padding: var(--space-1) var(--space-3);
		overflow-wrap: anywhere;
		font: 500 16px/22px var(--font-data);
		text-align: left;
	}
	tbody tr:nth-child(even) {
		background: var(--row-alternate);
	}
	tbody tr:hover {
		background: var(--row-hover);
	}
	td.numeric {
		text-align: right;
		font-variant-numeric: tabular-nums;
	}
	td :global(a) {
		color: var(--link);
		font-weight: 600;
	}
	td :global(small) {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
	}
	.empty {
		padding: var(--space-6) 0;
		color: var(--ink-muted);
	}
	.more {
		margin-top: var(--space-3);
	}
</style>
