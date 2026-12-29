<!-- What the person typed beside what is stored, for the fields that differ. -->
<script lang="ts">
	import { sortRows, sortValueOf, type ColumnSort } from '#lib/components/columnSort.ts';
	import ColumnSortHeader from '#lib/components/ColumnSortHeader.svelte';
	import type { SaveProblem } from './outbox.ts';
	import { displayValue, type ScoreField } from './scoreForm.ts';

	let { conflict, fields }: { conflict: NonNullable<SaveProblem['conflict']>; fields: ScoreField[] } = $props();

	let sort = $state.raw<ColumnSort>(null);

	const rows = $derived(
		Object.entries(conflict.fields)
			.map(([code, { typed, stored }]) => {
				const place = fields.findIndex((one) => one.code === code);
				const show = (value: string | null) => (place === -1 ? (value ?? '') : displayValue(fields[place], value));
				return { code, place, name: fields[place]?.name ?? code, typed: show(typed), stored: show(stored) };
			})
			// Its own order is the form's. A field that left the form comes last.
			.sort((one, other) => (one.place === -1 ? Infinity : one.place) - (other.place === -1 ? Infinity : other.place) || 0)
	);
	const shown = $derived.by(() => {
		if (sort === null) return rows;
		const column = sort.column as 'name' | 'typed' | 'stored';
		return sortRows(rows, (row) => (column === 'name' ? row.name : sortValueOf(row[column])), sort.direction);
	});
</script>

<table>
	<thead>
		<tr>
			<ColumnSortHeader column="name" label="Campo" {sort} onsort={(next) => (sort = next)} />
			<ColumnSortHeader column="typed" label="Você digitou" {sort} onsort={(next) => (sort = next)} />
			<ColumnSortHeader column="stored" label="Gravado agora" {sort} onsort={(next) => (sort = next)} />
		</tr>
	</thead>
	<tbody>
		{#each shown as row (row.code)}
			<tr><th scope="row">{row.name}</th><td>{row.typed || 'vazio'}</td><td>{row.stored || 'vazio'}</td></tr>
		{/each}
	</tbody>
</table>

<style>
	table {
		width: 100%;
		margin-top: var(--space-4);
		border-collapse: collapse;
		table-layout: fixed;
	}
	th,
	td {
		padding: var(--space-2);
		border-bottom: 1px solid var(--line);
		font: 600 17px/22px var(--font-data);
		text-align: left;
		overflow-wrap: anywhere;
	}
	th {
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
