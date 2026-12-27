<!--
	How many people there are for each part of an event: one table each, with
	the days across and down what people are there. A part without days to choose (the
	reports) is only a sentence.
-->
<script module lang="ts">
	import type { RoleCount } from '../words.ts';

	export interface Round {
		code: string;
		name: string;
		people: number;
		by_role: RoleCount[];
		days: { day: string; people: number; by_role: RoleCount[] }[];
	}
</script>

<script lang="ts">
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { roleName } from '../words.ts';

	let { rounds }: { rounds: Round[] } = $props();
	const people = (count: number) => (count === 1 ? '1 pessoa' : `${count} pessoas`);
	const countOf = (day: Round['days'][number], role: RoleCount) => day.by_role.find(({ code }) => code === role.code)?.people ?? 0;
</script>

{#each rounds as round (round.code)}
	<section>
		<h2>{round.name}: {people(round.people)}</h2>
		{#if round.days.some((day) => day.people > 0)}
			<!-- Focusable, so that the arrow keys can slide a wide table. -->
			<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
			<div class="frame" role="region" aria-label="{round.name}, por dia" tabindex="0">
				<table>
					<thead>
						<tr><th scope="col">Papel</th>{#each round.days as { day } (day)}<th scope="col">{dayLabel(day)}</th>{/each}<th scope="col">Pessoas</th></tr>
					</thead>
					<tbody>
						{#each round.by_role as role (role.code)}
							<tr><th scope="row">{roleName(role)}</th>{#each round.days as day (day.day)}<td>{countOf(day, role)}</td>{/each}<td>{role.people}</td></tr>
						{/each}
						<tr class="all"><th scope="row">Todos</th>{#each round.days as day (day.day)}<td>{day.people}</td>{/each}<td>{round.people}</td></tr>
					</tbody>
				</table>
			</div>
			<p>Conta quem pode em alguma hora do dia. Quem saiu ou foi recusado não conta.</p>
		{:else if round.people > 0}
			<p>{round.by_role.map((role) => `${roleName(role)}: ${role.people}`).join(', ')}</p>
		{/if}
	</section>
{/each}

<style>
	section {
		margin-bottom: var(--space-6);
	}
	h2 {
		margin-bottom: var(--space-2);
		font: 600 18px/28px var(--font-data);
	}
	.frame {
		overflow-x: auto;
	}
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
	thead th {
		border-color: var(--line-strong);
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
	}
	th:first-child {
		padding-left: 0;
		text-align: left;
	}
	tbody th {
		font-weight: 400;
	}
	.all > * {
		border: 0;
		font-weight: 700;
	}
	p {
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
