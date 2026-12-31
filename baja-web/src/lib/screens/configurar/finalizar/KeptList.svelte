<!-- What stays as published: every prova and every car, never shortened. -->
<script lang="ts">
	import type { FinishCheck } from './finishApi.ts';
	import { keptLines } from './finishView.ts';

	let { check }: { check: FinishCheck } = $props();
</script>

<ul>
	{#each keptLines(check) as line, index (index)}<li><strong>{line.name}:</strong> {line.what}</li>{/each}
</ul>

<style>
	ul {
		display: grid;
		gap: var(--space-1);
		margin: 0;
		padding-left: var(--space-4);
		font-size: 15px;
		line-height: 22px;
		overflow-wrap: anywhere;
	}
	strong {
		font-weight: 600;
	}
</style>
