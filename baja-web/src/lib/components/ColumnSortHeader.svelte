<!--
	The header of a column that sorts its table. Pressed once: from the
	smallest, or from A to Z. Twice: the other way round. A third time: the
	table's own order again. The arrow has its room before it comes, so no
	column changes its width.

		<ColumnSortHeader column="team" label="Equipe" {sort} onsort={(next) => (sort = next)} />

	It only says what was asked for; sortRows() (columnSort.ts) puts the rows in
	order. A table that gives the cells another space at their sides sets
	the CSS variable "header-side" on its <thead>, so that the names stand over
	the values (CarTable.svelte).
-->
<script lang="ts">
	import { sortAfterPress, type ColumnSort } from './columnSort.ts';

	let {
		column,
		label,
		sort,
		onsort,
		numeric = false,
		class: extraClass = ''
	}: {
		/** What this table calls the column in its `sort`. Never on the screen. */
		column: string;
		label: string;
		/** What the table is sorted by now. */
		sort: ColumnSort;
		onsort: (next: ColumnSort) => void;
		/** For values at the right end of their cells: the name ends where they end. */
		numeric?: boolean;
		/** For the table's own style. It reaches this <th> with :global(). */
		class?: string;
	} = $props();

	const direction = $derived(sort?.column === column ? sort.direction : 'none');
</script>

<th scope="col" class={extraClass} class:numeric aria-sort={direction}>
	<button type="button" onclick={() => onsort(sortAfterPress(sort, column))}>
		<span>{label}</span>
		<svg viewBox="0 0 12 12" width="12" height="12" aria-hidden="true">
			<!-- Both, and faint: this column can be sorted too. -->
			<path class:faint={direction === 'none'} d={{ ascending: 'M6 2 L11 10 L1 10 Z', descending: 'M6 10 L11 2 L1 2 Z', none: 'M6 0 L10 5 L2 5 Z M6 12 L10 7 L2 7 Z' }[direction]} />
		</svg>
	</button>
</th>

<style>
	th {
		padding: 0;
		border-bottom: 1px solid var(--line-strong);
		text-align: left;
		vertical-align: bottom;
	}
	button {
		display: flex;
		align-items: center;
		gap: var(--space-1);
		width: 100%;
		min-height: 44px;
		padding: var(--space-2) var(--header-side, var(--space-2));
		border: 0;
		background: none;
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
		text-align: left;
		cursor: pointer;
	}
	/* The arrow goes before the name. */
	.numeric button {
		flex-direction: row-reverse;
		text-align: right;
	}
	button:hover,
	th:not([aria-sort='none']) button {
		color: var(--ink);
	}
	/* Inside: a table that scrolls sideways would cut it. */
	button:focus-visible {
		outline-offset: -2px;
	}
	span {
		min-width: 0;
		overflow-wrap: anywhere;
	}
	svg {
		flex: none;
		fill: currentColor;
	}
	.faint {
		opacity: 0.5;
	}
</style>
