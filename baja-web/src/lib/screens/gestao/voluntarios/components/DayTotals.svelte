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
	import { roleName } from '../words.ts';
	import DayTotalsTable from './DayTotalsTable.svelte';

	let { rounds }: { rounds: Round[] } = $props();
	const people = (count: number) => (count === 1 ? '1 pessoa' : `${count} pessoas`);
</script>

{#each rounds as round (round.code)}
	<section>
		<h2>{round.name}: {people(round.people)}</h2>
		{#if round.days.some((day) => day.people > 0)}
			<!-- Focusable, so that the arrow keys can slide a wide table. -->
			<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
			<div class="frame" role="region" aria-label="{round.name}, por dia" tabindex="0">
				<DayTotalsTable {round} />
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
	p {
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
