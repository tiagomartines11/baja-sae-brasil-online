<!--
	The formula chosen in "Fórmulas": its name, its text, what the server says of
	it, what it gives, and what it can use. Each line that an answer changes has
	its place reserved, so nothing moves while somebody types.
-->
<script lang="ts">
	import type { Problem } from './configApi.ts';
	import { FUNCTIONS } from './formulaFunctions.ts';
	import FormulaInput from './FormulaInput.svelte';
	import { moveMarks } from './formulaText.ts';
	import { keyOf, type FormulaItem, type Preview, type UsableNames } from './provaModel.ts';
	import { allResults, carResult, count, type FormulaResults } from './texts.ts';

	let {
		item,
		problems,
		checkedFormula,
		isWaiting,
		hasFailed,
		names,
		car,
		results,
		nameError,
		used,
		onformula,
		onname,
		oncars,
		online
	}: {
		item: FormulaItem;
		/** Of the last check, about anything. */
		problems: Problem[];
		/** This formula as it was in that check. */
		checkedFormula: string;
		/** The last check was of another text. */
		isWaiting: boolean;
		hasFailed: boolean;
		/** What it can read, in groups, each name with what it is and what the car has. */
		names: UsableNames[];
		car: Preview['car'];
		/** Over all cars; null when nothing was worked out. */
		results: FormulaResults | null;
		nameError: string;
		used: string;
		onformula: (formula: string) => void;
		onname: (name: string) => void;
		/** Shows one of these cars in "Conta". */
		oncars: (numbers: number[]) => void;
		online: () => void;
	} = $props();

	const id = $props.id();
	let input = $state<FormulaInput>();
	let nameBox = $state<HTMLInputElement>();

	const own = $derived(problems.filter((problem) => problem.paths.some((path) => keyOf(path) === keyOf(item.path))));
	/** An error first; then a name that does not exist, which is often why something else fails. */
	const worst = $derived(own.find((problem) => problem.severity === 'error') ?? own.find((problem) => problem.code === 'variable') ?? own[0]);
	const marksOf = (some: Problem[]) => moveMarks(some.flatMap((problem) => problem.marks), checkedFormula, item.formula ?? '');
	/** All of that kind: every name that does not exist. */
	const marks = $derived(marksOf(own.filter((problem) => problem.code === worst?.code)));
	/** Of the one that is said. */
	const saidMarks = $derived(worst === undefined ? [] : marksOf([worst]));
	const suggestion = $derived(saidMarks.length > 0 ? (worst?.suggestion ?? null) : null);
	const status = $derived.by(() => {
		if (hasFailed) return { kind: '', text: 'Sem conexão para conferir agora.' };
		if (isWaiting) return { kind: '', text: 'Conferindo…' };
		if (worst === undefined) return { kind: 'good', text: 'Escrita certa' };
		return { kind: worst.severity, text: worst.message };
	});

	/** The right name in the place of the wrong one, everywhere. */
	function replaceName() {
		const formula = item.formula ?? '';
		onformula(saidMarks.toSorted((a, b) => b.start - a.start).reduce((text, { start, length }) => `${text.slice(0, start)}$${suggestion}${text.slice(start + length)}`, formula));
		input?.focus();
	}
	export function focus() {
		input?.focus();
	}
	/** Puts the cursor where it is wrong. */
	export function goToError() {
		if (saidMarks.length > 0) void input?.goTo(saidMarks[0]);
		else focus();
	}
	/** Shows the name the formula has, in the place of what was typed. */
	export function resetName() {
		if (nameBox) nameBox.value = item.name;
	}
</script>

{#if item.formula === null}
	<p>O que há em {item.name} não é uma fórmula, e fica como está. <button type="button" class="link" onclick={online}>Ver no JSON</button></p>
{:else}
	<label for="{id}-name">Nome da fórmula</label>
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
	<FormulaInput
		bind:this={input}
		id="{id}-formula"
		value={item.formula}
		{marks}
		kind={worst?.severity ?? 'error'}
		names={names.flatMap((group) => group.names)}
		describedBy="{id}-status"
		onchange={onformula}
	/>
	<p class="status {status.kind}" id="{id}-status" role="status" title={status.text}>{status.text}</p>
	<div class="actions">
		{#if saidMarks.length > 0}<button type="button" class="button" onclick={goToError}>Ir para o erro</button>{/if}
		{#if suggestion !== null}<button type="button" class="button" onclick={replaceName}>Trocar por ${suggestion}</button>{/if}
	</div>
	<div class="results" class:old={isWaiting} role="group" aria-label="Resultado da fórmula">
		<p class="own">{carResult(car, item.group, item.name)}</p>
		<div class="all">
			<!-- Made again only when it says something else: the button that was pressed keeps the focus. -->
			{#key JSON.stringify(results)}{#if results !== null}
				<p>
					{allResults(results)}
					{#if results.empty.length > 0}· <button type="button" class="link" onclick={() => oncars(results.empty)}>{results.empty.length} sem valor</button>{/if}
					{#if results.failed.length > 0}· <button type="button" class="link" onclick={() => oncars(results.failed)}>{results.failed.length} com erro</button>{/if}
				</p>
				{#if results.unearned.length > 0}
					<p class="warning">Atenção: <button type="button" class="link" onclick={() => oncars(results.unearned)}>{count(results.unearned.length, 'carro sem valor ganha pontos', 'carros sem valor ganham pontos')}</button></p>
				{/if}
				{#if results.negative.length > 0}
					<p class="warning">Atenção: <button type="button" class="link" onclick={() => oncars(results.negative)}>{count(results.negative.length, 'carro fica', 'carros ficam')} com pontos negativos</button></p>
				{/if}
			{/if}{/key}
		</div>
	</div>
	<h3>O que pode usar aqui <span>(toque para inserir, ou digite $ na fórmula)</span></h3>
	<!-- First what never changes: the names come from the server, a moment later. -->
	<h4>Funções</h4>
	<div class="chips">
		{#each FUNCTIONS as [what, help] (what)}
			<button type="button" onclick={() => input?.insert(what)}><span class="words">{help}</span> <code class="under">{what.replace('|', what.startsWith('|') ? '…' : '')}</code></button>
		{/each}
	</div>
	{#each names as group (group.title)}
		{#if group.names.length > 0}
			<h4>{group.title}</h4>
			<div class="chips">
				{#each group.names as { name, help, value } (name)}
					<button type="button" title={help} onclick={() => input?.insert(`$${name}`)}><code>${name}</code> <span class="under">{[value, help].filter((part) => part !== '').join(' · ')}</span></button>
				{/each}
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
	input {
		display: block;
		width: 100%;
		height: 40px;
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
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
	/* The buttons come and go in here. */
	.actions {
		display: flex;
		gap: var(--space-2);
		height: 32px;
	}
	.actions .button {
		min-height: 32px;
		padding: 0 var(--space-3);
		font-size: 15px;
		white-space: nowrap;
	}
	.results {
		margin-top: var(--space-2);
		padding: var(--space-1) var(--space-3);
		border-left: 4px solid var(--line-strong);
		font: 500 15px/24px var(--font-data);
	}
	.old {
		color: var(--ink-muted);
	}
	.own {
		height: 24px;
		overflow: hidden;
		font-weight: 600;
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	/* Three lines, always there. */
	.all {
		height: 72px;
		overflow: hidden auto;
	}
	/* Equal columns: another value moves no button. */
	.chips {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(148px, 1fr));
		gap: var(--space-1);
	}
	.chips button {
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
	.chips code,
	.chips span {
		display: block;
		overflow: hidden;
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	.chips span {
		font: 500 14px/20px var(--font-data);
	}
	.chips code {
		font: 14px/20px ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
	}
	.chips .under {
		color: var(--ink-muted);
		font-size: 13px;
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
		.actions,
		.actions .button {
			height: 44px;
		}
		.all {
			height: 132px;
		}
		.all .link {
			min-height: 44px;
		}
	}
</style>
