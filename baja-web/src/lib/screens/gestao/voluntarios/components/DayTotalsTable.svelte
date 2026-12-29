<!-- One part of an event: what people are there, by day. "Todos" is no role, so it is always the last. -->
<script lang="ts">
	import { Sorting, sortRows } from '#lib/components/sorting.svelte.ts';
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { roleName, type RoleCount } from '../words.ts';
	import type { Round } from './DayTotals.svelte';
	import SortHeader from './SortHeader.svelte';

	let { round }: { round: Round } = $props();
	const ALL = 'people';
	const countOf = (day: Round['days'][number], role: RoleCount) => day.by_role.find(({ code }) => code === role.code)?.people ?? 0;
	const sorting = new Sorting();
	const roles = $derived(
		sortRows(round.by_role, sorting.sort, (role, column) => {
			if (column === 'name') return roleName(role);
			const day = round.days.find((one) => one.day === column);
			return day === undefined ? role.people : countOf(day, role);
		})
	);
</script>

<table>
	<thead>
		<tr><SortHeader list={sorting} code="name" label="Papel" />{#each round.days as { day } (day)}<SortHeader list={sorting} code={day} label={dayLabel(day)} isNumeric />{/each}<SortHeader list={sorting} code={ALL} label="Pessoas" isNumeric /></tr>
	</thead>
	<tbody>
		{#each roles as role (role.code)}
			<tr><th scope="row">{roleName(role)}</th>{#each round.days as day (day.day)}<td>{countOf(day, role)}</td>{/each}<td>{role.people}</td></tr>
		{/each}
	</tbody>
	<tfoot>
		<tr><th scope="row">Todos</th>{#each round.days as day (day.day)}<td>{day.people}</td>{/each}<td>{round.people}</td></tr>
	</tfoot>
</table>

<style>
	table {
		border-collapse: collapse;
	}
	th,
	td {
		padding: var(--space-2) var(--space-3);
		border-bottom: 1px solid var(--line);
		text-align: right;
		white-space: nowrap;
		font-variant-numeric: tabular-nums;
	}
	th:first-child {
		padding-left: 0;
		text-align: left;
	}
	tbody th {
		font-weight: 400;
	}
	tfoot > tr > * {
		border: 0;
		font-weight: 700;
	}
</style>
