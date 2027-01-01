<!--
	Around every page of the allocation: the links between them, and how many
	people still have to be told. That line is always there, and always as tall:
	it is what HR forgets first, and nothing below it may move. Before the result
	is published nobody can be told anything, and the page writes its own line there.

	Short, for a phone: the links that show the same round in other ways, and the
	others after "Mais", which opens them below and moves none of the first ones.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import { allocationAddress, allocationPages, untoldLine, type AllocationPage, type Counts } from '../allocation.ts';

	let { program, mayPrepare = true, round, here, counts, note, isCalm = false, isShort = false, children }: { program: string; /** False: only to read. The pages that change something are for HR alone, and need not say it. */ mayPrepare?: boolean; round: number; here: AllocationPage; /** Null until they arrive. */ counts: Counts | null; /** Instead of how many people have to be told. */ note?: Snippet; /** The note asks nobody for anything. */ isCalm?: boolean; isShort?: boolean; children: Snippet } = $props();
	const pages = $derived(allocationPages(mayPrepare));
	/** Mapa, Dia, Pessoas and Seleção. */
	const VIEWS = 4;
	let hasAll = $state(false);
	const line = $derived(counts === null ? null : untoldLine(counts));
</script>

<nav aria-label="Alocação">
	{#if isShort}
		{@render links(pages.slice(0, VIEWS))}
		<button type="button" class="more" aria-expanded={hasAll} onclick={() => (hasAll = !hasAll)}>Mais</button>
		{#if hasAll}<div>{@render links(pages.slice(VIEWS))}</div>{/if}
	{:else}
		{@render links(pages)}
	{/if}
</nav>
<div class="untold" class:short={isShort} class:some={note !== undefined ? !isCalm : (line !== null && line.link !== null)} role="status">
	{#if note !== undefined}
		{@render note()}
	{:else if line !== null}
		<span>{line.text}</span>
		{#if mayPrepare && line.link !== null && here !== 'avisos'}<a href={allocationAddress(program, round, 'avisos')}>{line.link}</a>{/if}
	{/if}
</div>
{@render children()}

{#snippet links(some: typeof pages)}
	{#each some as { page, name } (page)}<a href={allocationAddress(program, round, page)} aria-current={page === here ? 'page' : undefined}>{name}</a>{/each}
{/snippet}

<style>
	nav,
	nav div {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-4);
	}
	nav div {
		flex-basis: 100%;
	}
	.more {
		min-height: 44px;
		padding: 0;
		border: 0;
		background: none;
		color: var(--link);
		font: inherit;
		cursor: pointer;
	}
	.more::after {
		content: ' ▾' / '';
	}
	.more[aria-expanded='true']::after {
		content: ' ▴' / '';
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
	/* Two lines of text at most, and a link as tall as the line. */
	.short {
		gap: var(--space-3);
		height: 48px;
		margin: 0 0 var(--space-2);
		padding: 0 var(--space-3);
		font-size: 15px;
		line-height: 20px;
	}
	.untold :global(a) {
		color: var(--link);
		flex: none;
	}
	.some {
		border-color: var(--warn);
		background: var(--warn-soft);
	}
</style>
