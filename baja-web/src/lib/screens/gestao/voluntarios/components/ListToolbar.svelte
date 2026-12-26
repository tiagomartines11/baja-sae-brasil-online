<!--
	Between the filters and a list: how many there are, the pages, a button of
	the list (children), and what the last button did. Always the same height:
	whatever happens to the list moves nothing here. Then the list itself, or
	what is there instead of it.
-->
<script lang="ts" generics="Item">
	import type { Snippet } from 'svelte';
	import type { PagedList } from '../pagedList.svelte.ts';

	let {
		list,
		nobody,
		button,
		children
	}: {
		// eslint-disable-next-line @typescript-eslint/no-explicit-any -- whichever filters the list has
		list: PagedList<Item, any>;
		/** What to say when the list is empty. */
		nobody: string;
		button?: Snippet;
		/** The table. */
		children: Snippet;
	} = $props();
	const total = $derived(list.current?.total ?? 0);
</script>

<div class="toolbar">
	<div class="count">
		<strong role="status">{list.current === null ? '' : total === 1 ? '1 pessoa' : `${total} pessoas`}</strong>
		{#if list.current !== null && list.current.pages > 1}
			<button type="button" class="button" disabled={list.isLoading || list.current.page === 1} onclick={() => list.load((list.current?.page ?? 2) - 1)}>Anterior</button>
			<span>Página {list.current.page} de {list.current.pages}</span>
			<button type="button" class="button" disabled={list.isLoading || list.current.page === list.current.pages} onclick={() => list.load((list.current?.page ?? 0) + 1)}>Próxima</button>
		{/if}
	</div>
	{@render button?.()}
</div>
<p class="outcome" role="status" class:error={list.error !== ''}>{list.error || list.outcome}</p>

{#if list.current === null}
	{#if list.error === ''}
		<div class="loading" role="status" aria-label="Carregando">{#each [1, 2, 3, 4] as row (row)}<span class="placeholder"></span>{/each}</div>
	{:else}
		<button type="button" class="button" onclick={() => list.load()}>Tentar de novo</button>
	{/if}
{:else if list.current.items.length === 0}
	<p>{nobody}</p>
{:else}
	{@render children()}
{/if}

<style>
	.toolbar {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		min-height: 44px;
		margin-top: var(--space-6);
	}
	.count {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 44px;
	}
	.outcome {
		/* Two lines, or one where there is room. */
		min-height: 72px;
		padding: var(--space-3) 0;
		color: var(--ink-muted);
	}
	.outcome.error {
		color: var(--danger);
	}
	@media (min-width: 600px) {
		.outcome {
			min-height: 48px;
		}
	}
	.loading {
		display: grid;
		gap: var(--space-2);
	}
	.loading .placeholder {
		height: 56px;
	}
</style>
