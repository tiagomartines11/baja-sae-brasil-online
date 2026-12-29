<!--
	What the last check found. The panel has its size from the start and
	scrolls inside, so an answer never moves the text next to it.
-->
<script lang="ts">
	import type { Problem } from './configApi.ts';
	import { inOrder, problemLabel, problemsSummary } from './texts.ts';

	let {
		problems,
		note,
		summaryId,
		online,
		onmark
	}: {
		/** Null before the first check. */
		problems: Problem[] | null;
		/** Which text these are about. */
		note: string;
		summaryId: string;
		/** Goes to a line of the text. */
		online: (line: number) => void;
		/** Goes to what is marked inside a formula, where the screen can show it. */
		onmark?: (problem: Problem) => void;
	} = $props();
</script>

<section class="problems" aria-label="Problemas">
	<h2 id={summaryId}>{problems === null ? 'Problemas' : problemsSummary(problems)}</h2>
	<p class="note">{note}</p>
	<!-- tabindex: with the keyboard alone, the list must scroll too. -->
	<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
	<div class="list" tabindex="0" role="group" aria-label="Lista de problemas">
		<!-- Another answer, another list: nothing in it slides. -->
		{#key problems}<ul>
			{#each inOrder(problems ?? []) as problem, index (index)}
				<li class={problem.severity} class:blocks={problem.blocks}>
					<p class="head">
						<strong>{problemLabel(problem)}</strong>
						{#if problem.line !== null}
							{@const line = problem.line}
							<button type="button" onclick={() => online(line)}>Linha {line}</button>
						{/if}
						{#if onmark && problem.marks.length > 0}<button type="button" onclick={() => onmark(problem)}>Ir para o erro</button>{/if}
						<span>{problem.where}</span>
					</p>
					<p>{problem.message}</p>
				</li>
			{/each}
		</ul>{/key}
	</div>
</section>

<style>
	.problems {
		display: flex;
		flex-direction: column;
		min-height: 0;
		height: 100%;
	}
	h2 {
		margin-bottom: var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	.note {
		height: 24px;
		overflow: hidden;
		color: var(--ink-muted);
		font-size: 14px;
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	.list {
		flex: 1;
		min-height: 0;
		overflow-y: auto;
		scrollbar-gutter: stable;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-2) var(--space-3);
		border-bottom: 1px solid var(--line);
		border-left: 4px solid var(--warn);
		font-size: 15px;
		line-height: 22px;
		overflow-wrap: anywhere;
	}
	li.error {
		border-left-color: var(--ink-faint);
	}
	li.blocks {
		border-left-color: var(--danger);
	}
	.head {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 0 var(--space-2);
		color: var(--ink-muted);
	}
	strong {
		color: var(--ink);
		font: 600 15px/24px var(--font-data);
	}
	button {
		min-height: 32px;
		padding: 0 var(--space-1);
		border: 0;
		background: none;
		color: var(--link);
		font: 600 15px/24px var(--font-data);
		text-decoration: underline;
		cursor: pointer;
	}
	@media (pointer: coarse) {
		button {
			min-height: 44px;
			padding: 0 var(--space-2);
		}
	}
</style>
