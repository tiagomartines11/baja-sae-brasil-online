<!-- What a formula of a resultado can read, by where it comes from, and the functions. A press writes it at the cursor. -->
<script lang="ts">
	import { FUNCTIONS } from './formulaFunctions.ts';
	import type { UsableNames } from './provaModel.ts';

	let { names, oninsert }: { names: UsableNames[]; oninsert: (what: string) => void } = $props();
</script>

<h3>O que pode usar <span>(toque para inserir, ou digite $ na fórmula)</span></h3>
<details>
	<summary>Funções</summary>
	<div class="chips">
		{#each FUNCTIONS as [what, help] (what)}
			<button type="button" onclick={() => oninsert(what)}><span>{help}</span><code class="under">{what.replace('|', '…')}</code></button>
		{/each}
	</div>
</details>
{#each names as group (group.title)}
	<details>
		<summary>{group.title} <span>({group.names.length})</span></summary>
		<div class="chips">
			{#each group.names as { name, help } (name)}
				<button type="button" onclick={() => oninsert(`$${name}`)}><code>${name}</code><span class="under">{help}</span></button>
			{/each}
		</div>
	</details>
{/each}

<style>
	h3 {
		margin: var(--space-3) 0 var(--space-1);
		font: 600 15px/20px var(--font-data);
	}
	h3 span,
	summary span {
		color: var(--ink-muted);
		font-weight: 500;
	}
	summary {
		min-height: 36px;
		align-content: center;
		font: 600 15px/20px var(--font-data);
		cursor: pointer;
	}
	.chips {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(148px, 1fr));
		gap: var(--space-1);
		padding-bottom: var(--space-2);
	}
	button {
		min-width: 0;
		height: 48px;
		padding: 0 var(--space-2);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink);
		text-align: left;
		cursor: pointer;
	}
	button:hover {
		border-color: var(--action);
	}
	button code,
	button span {
		display: block;
		overflow: hidden;
		font: 500 14px/20px var(--font-data);
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	button code {
		font-family: ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
	}
	button .under {
		color: var(--ink-muted);
		font-size: 13px;
	}
	@media (pointer: coarse) {
		summary {
			min-height: 44px;
		}
	}
</style>
