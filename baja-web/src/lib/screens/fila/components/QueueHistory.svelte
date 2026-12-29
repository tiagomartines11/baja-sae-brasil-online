<!-- Who did what. The lines are places, newest first: the texts change, and nothing moves. -->
<script lang="ts">
	import type { QueueChange } from '#lib/api/appClient.ts';
	import { clockTime, historySentence } from '../texts.ts';

	let { history, me }: { history: QueueChange[]; me: string | null } = $props();
</script>

<section aria-label="Histórico">
	<h2>Histórico</h2>
	<ol>
		{#each history as change, index (index)}
			<li><time>{clockTime(change.at_ms)}</time> <span title={historySentence(change, me)}>{historySentence(change, me)}</span></li>
		{/each}
	</ol>
	{#if history.length === 0}<p>Nada mudou nesta fila desde que ela guarda o histórico.</p>{/if}
</section>

<style>
	h2 {
		margin-bottom: var(--space-2);
		color: var(--ink-muted);
		font: 600 15px/20px var(--font-data);
	}
	ol {
		max-height: 420px;
		margin: 0;
		padding: 0;
		overflow-y: auto;
		list-style: none;
	}
	li {
		display: flex;
		gap: var(--space-3);
		height: 32px;
		align-items: center;
		font: 500 15px/20px var(--font-data);
	}
	time {
		flex: none;
		color: var(--ink-muted);
		font-variant-numeric: tabular-nums;
	}
	span {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	p {
		color: var(--ink-muted);
	}
</style>
