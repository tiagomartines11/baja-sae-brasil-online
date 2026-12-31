<!--
	"Colunas": in the order the site works them out and draws them, which is
	what is being edited, so this list does not sort by its headers. The
	buttons are about the chosen one and stay where they are.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import type { Problem } from './configApi.ts';
	import type { Path } from './jsonEdit.ts';
	import { keyOf } from './provaModel.ts';
	import { COLUMN_KINDS, isInColumn, type ColumnItem } from './resultadoModel.ts';

	let {
		items,
		selected,
		problems,
		ranking,
		canMoveUp,
		canMoveDown,
		onselect,
		onmove,
		onnew,
		onready,
		onduplicate,
		onremove
	}: {
		items: ColumnItem[];
		/** The key of the chosen one; '' for none. */
		selected: string;
		problems: Problem[];
		/** The title of the column that ranks. */
		ranking: string;
		canMoveUp: boolean;
		canMoveDown: boolean;
		onselect: (path: Path) => void;
		onmove: (by: -1 | 1) => void;
		onnew: () => void;
		/** Opens "Colunas prontas". */
		onready: () => void;
		onduplicate: () => void;
		onremove: () => void;
	} = $props();

	let box = $state<HTMLElement>();
	const marked = (item: ColumnItem) => problems.some((problem) => problem.paths.some((path) => isInColumn(path, item)));
	function shows(item: ColumnItem): string {
		if (item.kind === 'other') return 'Só no JSON';
		if (item.kind === 'list') return `${(item.values.val as unknown[]).length} linhas`;
		if (item.kind === 'repeated') return `Repete ${String(item.values.repetir)} vezes`;
		return item.kind === 'formula' ? 'Fórmula' : COLUMN_KINDS[item.kind];
	}

	// The chosen one is always in sight, moving nothing but this list.
	$effect(() => {
		const key = selected;
		void tick().then(() => {
			const row = key === '' ? null : box?.querySelector<HTMLElement>(`[data-row="${key}"]`);
			if (!box || !row) return;
			const head = 36;
			if (row.offsetTop - head < box.scrollTop) box.scrollTop = row.offsetTop - head;
			else if (row.offsetTop + row.offsetHeight > box.scrollTop + box.clientHeight) box.scrollTop = row.offsetTop + row.offsetHeight - box.clientHeight;
		});
	});
	export function focus() {
		box?.querySelector<HTMLElement>('[aria-current] button, button')?.focus();
	}
</script>

<div class="tools">
	<button type="button" class="button" onclick={onnew}>Nova coluna</button>
	<button type="button" class="button" onclick={onready}>Colunas prontas</button>
</div>
<div class="tools">
	<button type="button" class="button square" aria-label="Subir" disabled={!canMoveUp} onclick={() => onmove(-1)}>↑</button>
	<button type="button" class="button square" aria-label="Descer" disabled={!canMoveDown} onclick={() => onmove(1)}>↓</button>
	<button type="button" class="button" disabled={selected === ''} onclick={onduplicate}>Duplicar</button>
	<button type="button" class="button" disabled={selected === ''} onclick={onremove}>Remover</button>
</div>
<div class="list" bind:this={box}>
	<table>
		<thead><tr><th scope="col">Título</th><th scope="col">Mostra</th></tr></thead>
		<tbody>
			{#each items as item (keyOf(item.path))}
				{@const key = keyOf(item.path)}
				<!-- The button is what the keyboard and a screen reader use; the whole row answers to a press. -->
				<tr data-row={key} class:selected={key === selected} aria-current={key === selected ? 'true' : undefined} onclick={() => onselect(item.path)}>
					<td class="title">
						<button type="button">{item.header || '(sem título)'}</button>
						<!-- Its place is always there: the row does not move when it comes. -->
						<span class="mark" class:none={!marked(item)} role="img" aria-label="Tem um problema">!</span>
					</td>
					<td class="kind">{shows(item)}{#if ranking !== '' && item.header === ranking}&nbsp;· <strong>classifica</strong>{/if}</td>
				</tr>
			{/each}
		</tbody>
	</table>
	{#if items.length === 0}<p>Este resultado ainda não tem colunas.</p>{/if}
</div>

<style>
	.tools {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-bottom: var(--space-2);
	}
	.tools .button {
		min-height: 40px;
		padding: var(--space-1) var(--space-3);
		font-size: 15px;
	}
	.tools .square {
		width: 44px;
		padding: 0;
		font-size: 18px;
	}
	.list {
		position: relative;
		flex: 1;
		min-height: 0;
		overflow-y: auto;
		scrollbar-gutter: stable;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	table {
		width: 100%;
		table-layout: fixed;
		border-collapse: collapse;
		font: 500 15px/20px var(--font-data);
	}
	th {
		position: sticky;
		top: 0;
		height: 36px;
		padding: 0 var(--space-2);
		background: var(--surface-raised);
		color: var(--ink-muted);
		font-weight: 600;
		text-align: left;
	}
	tr {
		cursor: pointer;
	}
	td {
		height: 40px;
		padding: 0 var(--space-2);
		overflow: hidden;
		border-bottom: 1px solid var(--line);
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	tbody tr:hover {
		background: var(--row-hover);
	}
	tbody tr.selected {
		background: var(--action-soft);
		box-shadow: inset 4px 0 0 var(--action);
	}
	.kind {
		color: var(--ink-muted);
	}
	.kind strong {
		color: var(--ink);
		font-weight: 600;
	}
	.title button {
		max-width: calc(100% - 16px);
		padding: var(--space-1) 0;
		overflow: hidden;
		border: 0;
		background: none;
		color: inherit;
		font: inherit;
		font-weight: 600;
		text-overflow: ellipsis;
		vertical-align: middle;
		cursor: pointer;
	}
	.mark {
		color: var(--danger);
		font-weight: 700;
		vertical-align: middle;
	}
	.none {
		visibility: hidden;
	}
	p {
		padding: var(--space-4);
		color: var(--ink-muted);
	}
	@media (pointer: coarse) {
		.tools .button,
		td {
			height: 44px;
		}
	}
</style>
