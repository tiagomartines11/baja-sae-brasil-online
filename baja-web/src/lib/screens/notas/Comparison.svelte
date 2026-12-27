<!-- What the person typed beside what is stored, for the fields that differ. -->
<script lang="ts">
	import type { SaveProblem } from './outbox.ts';
	import { displayValue, type ScoreField } from './scoreForm.ts';

	let { conflict, fields }: { conflict: NonNullable<SaveProblem['conflict']>; fields: ScoreField[] } = $props();

	const rows = $derived(
		Object.entries(conflict.fields).map(([code, { typed, stored }]) => {
			const field = fields.find((one) => one.code === code);
			const show = (value: string | null) => (field ? displayValue(field, value) : (value ?? '')) || 'vazio';
			return { code, name: field?.name ?? code, typed: show(typed), stored: show(stored) };
		})
	);
</script>

<table>
	<thead>
		<tr><th scope="col">Campo</th><th scope="col">Você digitou</th><th scope="col">Gravado agora</th></tr>
	</thead>
	<tbody>
		{#each rows as row (row.code)}
			<tr><th scope="row">{row.name}</th><td>{row.typed}</td><td>{row.stored}</td></tr>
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
