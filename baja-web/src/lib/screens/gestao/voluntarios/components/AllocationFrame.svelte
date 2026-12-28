<!--
	Around every page of the allocation: the links between them, and how many
	people still have to be told. That line is always there, and always as tall:
	it is what HR forgets first, and nothing below it may move.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import { ALLOCATION_PAGES, allocationAddress, untoldLine, type AllocationPage, type Counts } from '../allocation.ts';

	let { program, round, here, counts, children }: { program: string; round: number; here: AllocationPage; /** Null until they arrive. */ counts: Counts | null; children: Snippet } = $props();
	const line = $derived(counts === null ? null : untoldLine(counts));
</script>

<nav aria-label="Alocação">
	{#each ALLOCATION_PAGES as { page, name } (page)}<a href={allocationAddress(program, round, page)} aria-current={page === here ? 'page' : undefined}>{name}</a>{/each}
</nav>
<div class="untold" class:some={line !== null && line.link !== null} role="status">
	{#if line !== null}
		<span>{line.text}</span>
		{#if line.link !== null && here !== 'avisos'}<a href={allocationAddress(program, round, 'avisos')}>{line.link}</a>{/if}
	{/if}
</div>
{@render children()}

<style>
	nav {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-4);
	}
	a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
	nav a[aria-current] {
		color: var(--ink);
		font-weight: 600;
		text-decoration: none;
	}
	.untold {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-4);
		height: 72px;
		margin: var(--space-2) 0 var(--space-4);
		padding: 0 var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		line-height: 22px;
	}
	.untold a {
		flex: none;
	}
	.some {
		border-color: var(--warn);
		background: var(--warn-soft);
	}
</style>
