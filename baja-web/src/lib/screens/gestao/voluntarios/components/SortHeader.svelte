<!--
	The header of a column that sorts the list. Once: from A to Z. Twice: the
	other way round. A third time: the list's own order again. The arrow has its
	room before it comes, so no column changes its width.
-->
<script lang="ts">
	import type { PagedList } from '../pagedList.svelte.ts';

	let {
		list,
		code,
		label
	}: {
		// eslint-disable-next-line @typescript-eslint/no-explicit-any -- whichever list and filters
		list: PagedList<any, any>;
		/** What the server calls it. Also its class, for the width. */
		code: string;
		label: string;
	} = $props();

	const direction = $derived(list.sort === code ? 'ascending' : list.sort === `-${code}` ? 'descending' : 'none');
	const next = $derived({ none: code, ascending: `-${code}`, descending: '' }[direction]);
</script>

<th class={code} aria-sort={direction}>
	<button type="button" onclick={() => list.sortBy(next)}>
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
	}
	button {
		display: flex;
		align-items: center;
		gap: var(--space-1);
		width: 100%;
		min-height: 44px;
		padding: var(--space-2);
		border: 0;
		background: none;
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
		text-align: left;
		cursor: pointer;
	}
	button:hover,
	th:not([aria-sort='none']) button {
		color: var(--ink);
	}
	svg {
		flex: none;
		fill: currentColor;
	}
	.faint {
		opacity: 0.5;
	}
</style>
