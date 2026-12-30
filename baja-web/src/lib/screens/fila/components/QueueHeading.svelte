<!--
	The top of every queue's screen: which queue it is, whether it is open, and
	whether what is shown is of now. Always the same height.
-->
<script lang="ts">
	import type { Queue } from '#lib/api/types.ts';
	import TestMark from '#lib/components/TestMark.svelte';
	import { clockTime, clockTimeWithSeconds, openingText } from '../texts.ts';

	let {
		queue,
		isCurrent,
		confirmedAt,
		serverNow
	}: {
		/** Null while loading. */
		queue: Queue | null;
		/** False when the last answer is too old, or there was none. */
		isCurrent: boolean;
		confirmedAt: number | null;
		serverNow: number | null;
	} = $props();
</script>

<header>
	{#if queue === null}
		<span class="placeholder" style="width: 180px; height: 20px"></span>
		<span class="placeholder" style="width: 240px; height: 40px"></span>
		<span class="placeholder" style="width: 200px; height: 24px"></span>
	{:else}
		<p class="event" class:marked={queue.event.test}><TestMark event={queue.event} /><span>{queue.event.title}</span></p>
		<h1>{queue.name}</h1>
		<p class="state">
			{#if isCurrent}
				<strong class:open={queue.open}>{openingText(queue, serverNow ?? 0)}</strong>
				<span class="when">Atualizado às {clockTimeWithSeconds(confirmedAt ?? 0)}</span>
			{:else}
				<strong class="lost" role="status">Sem conexão desde {clockTime(confirmedAt ?? 0)}</strong>
			{/if}
		</p>
	{/if}
</header>

<style>
	header {
		display: grid;
		grid-template-rows: 20px 40px 24px;
		margin-bottom: var(--space-4);
	}
	.event,
	h1,
	.state {
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.event {
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
	}
	/* The mark is taller than the line, which keeps its height. */
	.marked {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		overflow: visible;
	}
	.marked span {
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
	}
	h1 {
		font: 700 32px/40px var(--font-display);
	}
	.state {
		font: 500 15px/24px var(--font-data);
	}
	strong {
		font-weight: 600;
	}
	.open {
		color: var(--ok);
	}
	.lost {
		color: var(--danger);
	}
	.when {
		margin-left: var(--space-2);
		color: var(--ink-muted);
		font-variant-numeric: tabular-nums;
	}
</style>
