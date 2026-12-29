<!--
	"Campos": the fields in the judge's order. The buttons are about the chosen
	one and stay where they are, so that pressing "↑" three times moves the
	same field three places.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import type { Problem } from './configApi.ts';
	import type { Path } from './jsonEdit.ts';
	import { isAbout, keyOf, typeLabel, type FieldItem } from './provaModel.ts';

	let {
		items,
		selected,
		problems,
		countedCodes,
		canMoveUp,
		canMoveDown,
		onselect,
		onmove,
		onnew,
		onnewgroup,
		onduplicate,
		onremove
	}: {
		items: FieldItem[];
		/** The key of the chosen one; '' for none. */
		selected: string;
		problems: Problem[];
		/** The keys of those the lap counting writes. */
		countedCodes: Set<string>;
		canMoveUp: boolean;
		canMoveDown: boolean;
		onselect: (path: Path) => void;
		onmove: (by: -1 | 1) => void;
		onnew: () => void;
		onnewgroup: () => void;
		onduplicate: () => void;
		onremove: () => void;
	} = $props();

	let box = $state<HTMLElement>();
	const marked = (item: FieldItem) => problems.some((problem) => problem.paths.some((path) => isAbout(path, item)));
	const isCounted = $derived(countedCodes.has(selected));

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
	<button type="button" class="button" onclick={onnew}>Novo campo</button>
	<button type="button" class="button" onclick={onnewgroup}>Novo grupo repetido</button>
</div>
<div class="tools">
	<button type="button" class="button square" aria-label="Subir" disabled={!canMoveUp} onclick={() => onmove(-1)}>↑</button>
	<button type="button" class="button square" aria-label="Descer" disabled={!canMoveDown} onclick={() => onmove(1)}>↓</button>
	<button type="button" class="button" disabled={selected === ''} onclick={onduplicate}>Duplicar</button>
	<button type="button" class="button" disabled={selected === '' || isCounted} onclick={onremove}>Remover</button>
</div>
<div class="list" bind:this={box}>
	<table>
		<thead><tr><th scope="col">Código</th><th scope="col">Nome</th><th scope="col">Tipo</th></tr></thead>
		<tbody>
			{#each items as item (keyOf(item.path))}
				{@const key = keyOf(item.path)}
				<!-- The button is what the keyboard and a screen reader use; the whole row answers to a press. -->
				<tr data-row={key} class:selected={key === selected} class:inner={item.isInner} class:group={item.kind === 'group'} aria-current={key === selected ? 'true' : undefined} onclick={() => onselect(item.path)}>
					<td class="code">
						<button type="button">{item.kind === 'group' ? 'Grupo' : item.code || '(sem código)'}</button>
						{#if marked(item)}<span class="mark" title="Tem um problema">!</span>{/if}
					</td>
					<td title={item.name}>{item.name}</td>
					<td class="type">{countedCodes.has(key) ? 'da contagem' : typeLabel(item)}</td>
				</tr>
			{/each}
		</tbody>
	</table>
	{#if items.length === 0}<p>Esta prova ainda não tem campos.</p>{/if}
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
	th:first-child {
		width: 34%;
	}
	th:last-child {
		width: 28%;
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
	.type {
		color: var(--ink-muted);
	}
	.group td {
		font-weight: 600;
	}
	.inner .code {
		padding-left: var(--space-6);
	}
	.code button {
		max-width: 100%;
		padding: var(--space-1) 0;
		overflow: hidden;
		border: 0;
		background: none;
		color: inherit;
		font: inherit;
		font-weight: 600;
		text-overflow: ellipsis;
		cursor: pointer;
	}
	.mark {
		color: var(--danger);
		font-weight: 700;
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
