<!-- Marks for the formula the person is in: only those the site draws (formulaFormat.ts). -->
<script lang="ts">
	import { FORMATS, type Format } from './formulaFormat.ts';

	let { onformat }: { onformat: (format: Format) => void } = $props();
</script>

<div class="formats" role="group" aria-label="Aparência do valor">
	{#each Object.entries(FORMATS) as [format, { name }] (format)}
		<!-- The box keeps the cursor and what is chosen in it. -->
		<button type="button" class={format} onmousedown={(event) => event.preventDefault()} onclick={() => onformat(format as Format)}>{name}</button>
	{/each}
</div>

<style>
	.formats {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-1);
		margin-bottom: var(--space-2);
	}
	button {
		min-height: 36px;
		padding: 0 var(--space-2);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink);
		font: 500 14px/20px var(--font-data);
		cursor: pointer;
	}
	button:hover {
		border-color: var(--action);
	}
	.bold {
		font-weight: 700;
	}
	.struck {
		text-decoration: line-through;
	}
	.red {
		color: var(--danger);
	}
	.orange {
		color: var(--warn);
	}
	.green {
		color: var(--ok);
	}
	@media (pointer: coarse) {
		button {
			min-height: 44px;
			padding: 0 var(--space-3);
		}
	}
</style>
