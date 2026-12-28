<!-- The formula chosen in "Fórmulas": its name, its text, what the server says of it, and what it can use. -->
<script lang="ts" module>
	/**
	 * The functions worth showing: what is written, and where the cursor goes
	 * ("|"). The server knows a few more (Baja\Formula\Allowlist); the tests
	 * check that it knows all of these.
	 */
	export const FUNCTIONS: [insert: string, help: string][] = [
		['MENOR([|])', 'O menor valor, sem contar os vazios'],
		['MAIOR([|])', 'O maior valor, sem contar os vazios'],
		['CONTAR([|])', 'Quantos valores não estão vazios'],
		['ROUND(|, 2)', 'Arredonda, aqui para 2 casas'],
		['MAX(|, 0)', 'O maior de dois números: aqui, nunca abaixo de zero'],
		['MIN(|, 0)', 'O menor de dois números'],
		['ABS(|)', 'Sem o sinal'],
		['CEIL(|)', 'Arredonda para cima'],
		['FLOOR(|)', 'Arredonda para baixo'],
		['(| ? 1 : 0)', 'Se for verdade, o primeiro; se não, o segundo'],
		['| === null', 'Está vazio?'],
		["| == 'SIM'", 'É igual a este texto?']
	];
</script>

<script lang="ts">
	import type { Problem } from './configApi.ts';
	import { keyOf, type FormulaItem, type UsableNames } from './provaModel.ts';

	let {
		item,
		problems,
		isWaiting,
		hasFailed,
		names,
		nameError,
		used,
		onformula,
		onname,
		online
	}: {
		item: FormulaItem;
		/** Of the last check, about anything. */
		problems: Problem[];
		/** The last check was of another text. */
		isWaiting: boolean;
		hasFailed: boolean;
		/** What it can read, in groups, each name with what it is. */
		names: UsableNames[];
		nameError: string;
		used: string;
		onformula: (formula: string) => void;
		onname: (name: string) => void;
		online: () => void;
	} = $props();

	const id = $props.id();
	let field = $state<HTMLTextAreaElement>();
	let nameBox = $state<HTMLInputElement>();

	const own = $derived(problems.filter((problem) => problem.paths.some((path) => keyOf(path) === keyOf(item.path))));
	const worst = $derived(own.find((problem) => problem.severity === 'error') ?? own[0]);
	const status = $derived.by(() => {
		if (hasFailed) return { kind: '', text: 'Sem conexão para conferir agora.' };
		if (isWaiting) return { kind: '', text: 'Conferindo…' };
		if (worst === undefined) return { kind: 'good', text: 'Sem erros' };
		return { kind: worst.severity, text: worst.message };
	});

	/** Writes at the cursor. "|" is where the cursor ends up. */
	function insert(what: string) {
		if (!field) return;
		const [before, after = ''] = what.split('|');
		field.focus();
		field.setRangeText(before + after, field.selectionStart, field.selectionEnd, 'end');
		field.setSelectionRange(field.selectionEnd - after.length, field.selectionEnd - after.length);
		onformula(field.value);
	}
	export function focus() {
		field?.focus();
	}
	/** Shows the name the formula has, in the place of what was typed. */
	export function resetName() {
		if (nameBox) nameBox.value = item.name;
	}
</script>

{#if item.formula === null}
	<p>O que há em {item.name} não é uma fórmula, e fica como está. <button type="button" class="link" onclick={online}>Ver no JSON</button></p>
{:else}
	<label for="{id}-name">Nome</label>
	<input
		bind:this={nameBox}
		id="{id}-name"
		type="text"
		autocomplete="off"
		autocapitalize="characters"
		spellcheck="false"
		value={item.name}
		onchange={(event) => onname(event.currentTarget.value.trim())}
		aria-invalid={nameError !== ''}
		aria-describedby="{id}-name-help"
	/>
	<p class="help" class:error={nameError !== ''} id="{id}-name-help">{nameError || used}</p>
	<label for="{id}-formula">Fórmula</label>
	<textarea id="{id}-formula" bind:this={field} rows="5" spellcheck="false" autocomplete="off" autocapitalize="off" value={item.formula} oninput={(event) => onformula(event.currentTarget.value)} aria-describedby="{id}-status"></textarea>
	<p class="status {status.kind}" id="{id}-status" role="status" title={status.text}>{status.text}</p>
	<h3>O que pode usar aqui <span>(toque para inserir)</span></h3>
	<!-- First what never changes: the names come from the server, a moment later. -->
	<h4>Funções</h4>
	<div class="chips">
		{#each FUNCTIONS as [what, help] (what)}<button type="button" title={help} onclick={() => insert(what)}>{what.replace('|', what.startsWith('|') ? '…' : '')}</button>{/each}
	</div>
	{#each names as group (group.title)}
		{#if group.names.length > 0}
			<h4>{group.title}</h4>
			<div class="chips">
				{#each group.names as { name, help } (name)}<button type="button" title={help} onclick={() => insert(`$${name}`)}>${name}</button>{/each}
			</div>
		{/if}
	{/each}
{/if}

<style>
	label,
	h3 {
		font: 600 15px/20px var(--font-data);
	}
	h3 {
		margin: var(--space-2) 0 0;
	}
	h3 span,
	h4 {
		color: var(--ink-muted);
		font: 500 14px/20px var(--font-data);
	}
	h4 {
		margin: var(--space-2) 0 var(--space-1);
	}
	input,
	textarea {
		display: block;
		width: 100%;
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	input {
		height: 40px;
	}
	textarea {
		resize: vertical;
		font: 15px/22px ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
	}
	.help {
		height: 28px;
		overflow: hidden;
		color: var(--ink-muted);
		font-size: 14px;
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	/* Two lines, always there. */
	.status {
		height: 48px;
		overflow: hidden auto;
		padding-top: var(--space-1);
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.good {
		color: var(--ok);
	}
	.error {
		color: var(--danger);
	}
	.warning {
		color: var(--warn);
	}
	.chips {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-1);
	}
	.chips button {
		min-height: 32px;
		padding: 0 var(--space-2);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink);
		font: 14px/20px ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
		cursor: pointer;
	}
	.chips button:hover {
		border-color: var(--action);
	}
	.link {
		padding: 0;
		border: 0;
		background: none;
		color: var(--link);
		font: inherit;
		text-decoration: underline;
		cursor: pointer;
	}
	@media (pointer: coarse) {
		.chips button {
			min-height: 44px;
		}
		textarea {
			font-size: 16px;
		}
	}
</style>
