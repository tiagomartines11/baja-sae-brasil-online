<!-- "Fórmulas": in the three steps the server works them out, and inside each in the order of the text. -->
<script lang="ts">
	import type { Problem } from './configApi.ts';
	import type { Path } from './jsonEdit.ts';
	import { GROUPS, GROUP_KEYS, keyOf, type FormulaGroup, type FormulaItem } from './provaModel.ts';

	let {
		items,
		selected,
		problems,
		onselect,
		onnew,
		onready,
		onremove
	}: {
		items: FormulaItem[];
		/** The key of the chosen one; '' for none. */
		selected: string;
		problems: Problem[];
		onselect: (path: Path) => void;
		onnew: (group: FormulaGroup) => void;
		/** Opens "Fórmulas prontas". */
		onready: () => void;
		onremove: () => void;
	} = $props();

	let box = $state<HTMLElement>();
	const marked = (item: FormulaItem) => problems.some((problem) => problem.severity === 'error' && problem.paths.some((path) => keyOf(path) === keyOf(item.path)));
	export function focus() {
		box?.querySelector<HTMLElement>('[aria-current], button')?.focus();
	}
</script>

<div class="tools">
	<button type="button" class="button" onclick={onready}>Fórmulas prontas</button>
	<button type="button" class="button" disabled={selected === ''} onclick={onremove}>Remover fórmula</button>
</div>
<div class="list" bind:this={box}>
	{#each GROUP_KEYS as group (group)}
		{@const own = items.filter((item) => item.group === group)}
		<div class="head">
			<h3>{GROUPS[group]}</h3>
			<button type="button" class="button" aria-label="Nova fórmula em {GROUPS[group].slice(3)}" onclick={() => onnew(group)}>Nova</button>
		</div>
		<ul>
			{#each own as item (keyOf(item.path))}
				{@const key = keyOf(item.path)}
				<li>
					<button type="button" class="row" class:selected={key === selected} aria-current={key === selected ? 'true' : undefined} onclick={() => onselect(item.path)}>
						<span class="name">{item.name}{#if marked(item)}<span class="mark" title="Tem um erro">&nbsp;!</span>{/if}</span>
						<span class="formula">{item.formula ?? 'Só no JSON'}</span>
					</button>
				</li>
			{/each}
			{#if own.length === 0}<li class="none">Nenhuma</li>{/if}
		</ul>
	{/each}
</div>

<style>
	.tools {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-bottom: var(--space-2);
	}
	.tools .button,
	.head .button {
		min-height: 40px;
		padding: var(--space-1) var(--space-3);
		font-size: 15px;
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
	.head {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-2);
		padding: var(--space-1) var(--space-1) var(--space-1) var(--space-3);
		background: var(--surface-raised);
	}
	h3 {
		margin: 0;
		font: 600 15px/20px var(--font-data);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.row {
		display: block;
		width: 100%;
		min-height: 52px;
		padding: var(--space-1) var(--space-3);
		border: 0;
		border-bottom: 1px solid var(--line);
		background: none;
		color: var(--ink);
		text-align: left;
		cursor: pointer;
	}
	.row:hover {
		background: var(--row-hover);
	}
	.row.selected {
		background: var(--action-soft);
		box-shadow: inset 4px 0 0 var(--action);
	}
	.row:focus-visible {
		outline-offset: -2px;
	}
	.name,
	.formula {
		display: block;
		overflow: hidden;
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	.name {
		font: 600 15px/22px var(--font-data);
	}
	.formula {
		color: var(--ink-muted);
		font: 13px/20px ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
	}
	.mark {
		color: var(--danger);
	}
	.none {
		padding: var(--space-2) var(--space-3);
		color: var(--ink-muted);
		font-size: 15px;
	}
	@media (pointer: coarse) {
		.tools .button,
		.head .button {
			min-height: 44px;
		}
	}
</style>
