<!-- The column chosen in "Colunas": its title, what it shows, and its formulas. Each change goes to the config's text at once. -->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import type { Problem } from './configApi.ts';
	import FormatButtons from './FormatButtons.svelte';
	import { applyFormat, type Format } from './formulaFormat.ts';
	import { readJson, type JsonDocument, type Path } from './jsonEdit.ts';
	import NamesToUse from './NamesToUse.svelte';
	import { isName, keyOf, moveItem, setSetting, valueAt } from './provaModel.ts';
	import { addLine, COLUMN_KINDS, hiddenSettings, isWord, losesLines, namesFor, setKind, setOptional, setSlot, slotsOf, type ColumnItem, type ColumnKind, type ResultadoPreview } from './resultadoModel.ts';
	import SlotInput from './SlotInput.svelte';

	let {
		json,
		item,
		problems,
		checkedJson,
		preview,
		provas,
		headerError,
		used,
		onchange,
		onheader,
		online
	}: {
		json: JsonDocument;
		item: ColumnItem;
		problems: Problem[];
		/** The text the problems are about. */
		checkedJson: JsonDocument | null;
		preview: ResultadoPreview | null;
		/** The names of the event's provas. */
		provas: Map<string, string>;
		headerError: string;
		used: string;
		/** The whole new text, and which box changed it. */
		onchange: (text: string, mark: string) => void;
		onheader: (header: string) => void;
		/** Goes to a part in the JSON. */
		online: (path: Path) => void;
	} = $props();

	const id = $props.id();
	let headerBox = $state<HTMLInputElement>();
	const slots = $derived(slotsOf(json, item));
	const highlight = $derived<Path>([...item.path, 'highlight']);
	const spoilers = $derived<Path>([...item.path, 'val_spoilers']);
	const hasLines = $derived(item.kind === 'list' || item.kind === 'repeated');
	const hidden = $derived(hiddenSettings(item));

	/** By key: the boxes on the screen. The buttons and the names are about the last one used. */
	let boxes = $state<Record<string, SlotInput | undefined>>({});
	let usedKey = $state('');
	const active = $derived([...slots.map((slot) => slot.path), highlight, spoilers].find((path) => keyOf(path) === usedKey) ?? slots[0]?.path ?? spoilers);
	const box = $derived(boxes[keyOf(active)]);

	const asText = (value: unknown) => (typeof value === 'string' || typeof value === 'number' ? String(value) : '');
	const checkedAt = (path: Path) => (checkedJson === null ? '' : asText(valueAt(checkedJson, path)));
	const format = (what: Format) => box?.edit((formula, start, end) => applyFormat(formula, start, end, what));

	function chooseKind(event: Event & { currentTarget: HTMLSelectElement }) {
		onchange(setKind(json, item, event.currentTarget.value as ColumnKind), '');
	}
	/** Shows the title the column has, in the place of what was typed. */
	export function resetHeader() {
		if (headerBox) headerBox.value = item.header;
	}
	export const focusHeader = () => (headerBox?.focus(), headerBox?.select());
	/** Puts the cursor where a formula is wrong. */
	export function goToError(path: Path) {
		usedKey = keyOf(path);
		boxes[keyOf(path)]?.goToError();
	}
</script>

{#snippet slot(label: string, path: Path, value: string, help: string, rows: number, put: (formula: string) => string, tools?: Snippet)}
	<SlotInput
		bind:this={boxes[keyOf(path)]}
		{label}
		{help}
		{path}
		{value}
		{rows}
		{tools}
		{problems}
		checkedValue={checkedAt(path)}
		names={namesFor(preview, path, provas)}
		onchange={(formula) => onchange(put(formula), keyOf(path))}
		onuse={() => (usedKey = keyOf(path))}
	/>
{/snippet}

{#if item.kind === 'other'}
	<p>Esta coluna está escrita de um jeito que esta tela não mostra. Ela fica como está. <button type="button" class="link" onclick={() => online(item.path)}>Ver no JSON</button></p>
{:else}
	<div class="grid">
		<div>
			<label for="{id}-header">Título da coluna</label>
			<!-- Taken when the person leaves it, or presses Enter: others may use the title as a name. -->
			<input bind:this={headerBox} id="{id}-header" type="text" autocomplete="off" value={item.header} onchange={(event) => onheader(event.currentTarget.value.trim())} aria-invalid={headerError !== ''} aria-describedby="{id}-header-help" />
			<p class="help" class:bad={headerError !== ''} id="{id}-header-help">{headerError || `${used} ${isName(item.header) ? `À direita, use $${item.header}.` : 'Com espaço ou acento, as fórmulas não podem ler esta coluna.'}`}</p>
		</div>
		<div>
			<label for="{id}-kind">O que mostra</label>
			<select id="{id}-kind" value={item.kind} onchange={chooseKind} aria-describedby="{id}-kind-help">
				{#each Object.entries(COLUMN_KINDS) as [kind, name] (kind)}<option value={kind}>{name}</option>{/each}
			</select>
			<p class="help" id="{id}-kind-help">{losesLines(json, item) ? 'Trocar para uma fórmula só fica com a primeira linha.' : isWord(item.kind) ? 'O site sempre mostra posição, número e equipe primeiro.' : ''}</p>
		</div>
	</div>

	{#if !isWord(item.kind)}
		<FormatButtons onformat={format} />
		{#if item.kind === 'repeated'}
			<div class="times">
				<label for="{id}-times">Quantas linhas</label>
				<select id="{id}-times" value={asText(item.values.repetir)} onchange={(event) => onchange(setSetting(json, item.path, 'repetir', event.currentTarget.value), '')}>
					{#each Array.from({ length: 20 }, (_, index) => String(index + 1)) as times (times)}<option value={times}>{times}</option>{/each}
				</select>
			</div>
		{/if}
		{#each slots as { path, formula }, index (keyOf(path))}
			{@const label = item.kind === 'list' ? `Linha ${index + 1}` : item.kind === 'repeated' ? 'Fórmula de cada linha' : 'Fórmula'}
			{#snippet lineTools()}
				<button type="button" class="small" aria-label="Subir a linha {index + 1}" disabled={index === 0} onclick={() => onchange(moveItem(json, path, -1).text, '')}>↑</button>
				<button type="button" class="small" aria-label="Descer a linha {index + 1}" disabled={index === slots.length - 1} onclick={() => onchange(moveItem(json, path, 1).text, '')}>↓</button>
				<button type="button" class="small" aria-label="Remover a linha {index + 1}" onclick={() => onchange(json.remove(path), '')}>×</button>
			{/snippet}
			{@render slot(label, path, formula, item.kind === 'repeated' ? '{n} vira 1, 2, 3... As linhas vazias não aparecem.' : '', 5, (next) => setSlot(json, path, next), item.kind === 'list' ? lineTools : undefined)}
		{/each}
		{#if item.kind === 'list'}<button type="button" class="button new" onclick={() => onchange(readJson(addLine(json, item)).text, '')}>Acrescentar linha</button>{/if}
		{#if hasLines}
			{@render slot('Em negrito', highlight, asText(item.values.highlight), 'Vazio: nenhuma. Fica em negrito a linha igual a este valor.', 3, (next) => setOptional(json, highlight, next))}
		{/if}
	{/if}
	{#if Array.isArray(item.values.val_spoilers)}
		<p class="hidden">O valor com spoiler tem várias linhas, e só aparece no JSON. <button type="button" class="link" onclick={() => online(spoilers)}>Ver no JSON</button></p>
	{:else}
		{@render slot('Enquanto há spoiler, mostra', spoilers, asText(item.values.val_spoilers), "Vazio: mostra sempre o valor. Para esconder: '?'", 3, (next) => setOptional(json, spoilers, next))}
	{/if}
	{#each hidden as { path, what } (keyOf(path))}
		<p class="hidden">{what} <button type="button" class="link" onclick={() => online(path)}>Ver no JSON</button></p>
	{/each}
	<NamesToUse names={namesFor(preview, active, provas)} oninsert={(what) => box?.insert(what)} />
{/if}

<style>
	.grid {
		display: grid;
		/* One under the other where there is no room for the longest choice. */
		grid-template-columns: repeat(auto-fit, minmax(min(240px, 100%), 1fr));
		gap: 0 var(--space-4);
	}
	label {
		font: 600 15px/20px var(--font-data);
	}
	input,
	select {
		display: block;
		width: 100%;
		min-width: 0;
		height: 40px;
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	/* Two lines, always there. */
	.help {
		height: 44px;
		overflow: hidden auto;
		padding-top: 2px;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	.bad {
		color: var(--danger);
	}
	.times {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		margin-bottom: var(--space-2);
	}
	.times select {
		width: 88px;
	}
	.small {
		width: 36px;
		height: 32px;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink);
		font: 600 16px/20px var(--font-data);
		cursor: pointer;
	}
	.small:disabled {
		opacity: 0.5;
	}
	.new {
		display: block;
		margin-bottom: var(--space-3);
	}
	.hidden {
		margin: var(--space-1) 0;
		color: var(--ink-muted);
		font-size: 15px;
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
		.small {
			width: 44px;
			height: 44px;
		}
	}
</style>
