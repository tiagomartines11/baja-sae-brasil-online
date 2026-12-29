<!-- One button for each day, with its number under it. -->
<script lang="ts">
	interface Day {
		value: string;
		name: string;
		text: string;
		/** More than the round takes. */
		isOver?: boolean;
	}
	let { days, chosen, onchoose }: { days: Day[]; chosen: string | null; onchoose: (value: string) => void } = $props();
</script>

<div class="days" role="group" aria-label="Dia">
	{#each days as { value, name, text, isOver = false } (value)}
		<button type="button" aria-pressed={chosen === value} onclick={() => onchoose(value)}>
			{name}
			<span class="places" class:over={isOver}>{text}{#if isOver}&nbsp;<span aria-hidden="true">▲</span><span class="visually-hidden">, acima do limite</span>{/if}</span>
		</button>
	{/each}
</div>

<style>
	.days {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin: var(--space-4) 0 var(--space-6);
	}
	.days button {
		display: grid;
		min-width: 104px;
		min-height: var(--size-touch);
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 600 15px/20px var(--font-data);
		text-align: left;
		cursor: pointer;
	}
	.days button:hover {
		border-color: var(--action);
	}
	.days button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
		box-shadow: inset 0 0 0 1px var(--action);
	}
	.places {
		color: var(--ink-muted);
		font-weight: 400;
	}
	.over {
		color: var(--danger);
		font-weight: 600;
	}
</style>
