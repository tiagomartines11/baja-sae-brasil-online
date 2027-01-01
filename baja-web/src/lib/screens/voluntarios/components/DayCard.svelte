<!-- One day of "Minhas atividades": the hours, and what they do. -->
<script lang="ts">
	import { hoursOf, namesOf, titleOf, withTops, type WorkDay } from '../activities.ts';

	let { day }: { day: WorkDay } = $props();
</script>

<section class="day">
	<h3>{titleOf(day.day)}</h3>
	<!-- HR moved them in the middle of the day: what they already did comes first. -->
	{#each day.done as done (done.from)}<p class="done">{hoursOf(done)}: {namesOf(withTops(done))} (já feito)</p>{/each}
	{#if day.activities.length === 0}
		<p>Nada mais neste dia.</p>
	{:else}
		{#if hoursOf(day) !== null}<p class="hours">{hoursOf(day)}</p>{/if}
		<ul>{#each day.activities as activity, i (i)}<li>{#if day.tops[i] !== null}<small>{day.tops[i]}</small>{/if}{activity}</li>{/each}</ul>
	{/if}
</section>

<style>
	.day {
		padding: var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	h3 {
		margin: 0;
		font: 600 18px/24px var(--font-data);
	}
	h3::first-letter {
		text-transform: uppercase;
	}
	.hours,
	.done {
		color: var(--ink-muted);
	}
	ul {
		margin: var(--space-1) 0 0;
		padding: 0;
		list-style: none;
		font: 600 18px/26px var(--font-data);
	}
	/* The activity at the top, above the one they do. */
	small {
		display: block;
		color: var(--ink-muted);
		font: 400 15px/20px var(--font-data);
	}
</style>
