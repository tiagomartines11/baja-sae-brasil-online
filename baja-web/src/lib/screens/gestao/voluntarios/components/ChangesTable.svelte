<!-- Each change of the allocation, newest first. The server sorts it, because it has pages. On a phone, a small card each. -->
<script lang="ts">
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { whichDay } from '../allocation.ts';
	import { COLUMNS, placesOf, whoLine, type ChangeMade } from '../changes.ts';
	import type { PagedList } from '../pagedList.svelte.ts';
	import ListToolbar from './ListToolbar.svelte';
	import SortHeader from './SortHeader.svelte';
	import SortSelect from './SortSelect.svelte';

	let { list }: { list: PagedList<ChangeMade, { made_by: string }> } = $props();
	const items = $derived(list.current?.items ?? []);
</script>

<ListToolbar {list} nobody="Nenhuma mudança." counts={['mudança', 'mudanças']}>
	<SortSelect {list} columns={COLUMNS} usual="Mais novas primeiro" />
	<table class:is-loading={list.isLoading} aria-busy={list.isLoading}>
		<thead><tr>{#each COLUMNS as { code, label } (code)}<SortHeader {list} {code} {label} />{/each}</tr></thead>
		<tbody>
			<!-- Another answer is another list: no line slides to a new place. -->
			{#key items}
				{#each items as change (change.id)}
					{@const places = placesOf(change)}
					<tr>
						<td class="muted">{momentLabel(change.at)}</td>
						<td class="muted">{whoLine(change)}</td>
						<td class="person">{change.name}{#each change.reasons as reason (reason)}<span class="muted reason">Motivo: {reason}</span>{/each}</td>
						<td>{whichDay(change.day)}</td>
						<td><span class="label">De: </span>{places.from}</td>
						<td><span class="label">Para: </span>{places.to}</td>
					</tr>
				{/each}
			{/key}
		</tbody>
	</table>
</ListToolbar>

<style>
	table {
		width: 100%;
		border-collapse: collapse;
		table-layout: fixed;
	}
	.is-loading {
		opacity: 0.6;
	}
	/* The headers are in SortHeader.svelte. */
	thead :global(.when),
	thead :global(.day) {
		width: 130px;
	}
	td {
		padding: var(--space-3) var(--space-2);
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
		vertical-align: top;
	}
	tbody tr:hover {
		background: var(--row-hover);
	}
	.person {
		font: 600 16px/24px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
	}
	.reason {
		display: block;
		font: 400 15px/22px var(--font-body);
	}
	.label {
		display: none;
	}
	@media (max-width: 899px) {
		table,
		tbody,
		tr,
		td {
			display: block;
		}
		thead {
			display: none;
		}
		.label {
			display: inline;
			color: var(--ink-muted);
		}
		tbody tr {
			padding: var(--space-3) 0;
			border-bottom: 1px solid var(--line);
		}
		tbody td {
			padding: 2px 0;
			border: 0;
		}
	}
</style>
