<!-- Questions and answers, to read. -->
<script lang="ts">
	import type { Snippet } from 'svelte';

	let {
		rows,
		blank = 'Sem resposta'
	}: {
		rows: { key: string; question: string; lines: string[]; problem?: string; button?: Snippet }[];
		/** What to write where there is nothing. */
		blank?: string;
	} = $props();
</script>

<dl>
	{#each rows as row (row.key)}
		<div>
			<dt>{row.question}</dt>
			{#each row.lines as line, index (index)}<dd class:beside={row.button !== undefined}>{line}{@render row.button?.()}</dd>{/each}
			{#if row.lines.length === 0 && !row.problem}<dd class="blank">{blank}</dd>{/if}
			{#if row.problem}<dd class="problem">{row.problem}</dd>{/if}
		</div>
	{/each}
</dl>

<style>
	dl {
		margin: 0;
	}
	div {
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
	}
	dt {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	dd {
		margin: 0;
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	/* What can be done with the answer, at its side. */
	.beside {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-4);
	}
	.blank {
		color: var(--ink-faint);
	}
	.problem {
		color: var(--danger);
		font-weight: 600;
	}
</style>
