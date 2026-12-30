<!-- "Classificação": who comes first, what separates a tie, and which cars are in the table. -->
<script lang="ts">
	import type { Problem } from './configApi.ts';
	import type { JsonDocument, Path } from './jsonEdit.ts';
	import { keyOf, valueAt } from './provaModel.ts';
	import { hiddenOfResultado, namesFor, setOptional, type ColumnItem, type ResultadoPreview } from './resultadoModel.ts';
	import SlotInput from './SlotInput.svelte';

	let {
		json,
		items,
		problems,
		checkedJson,
		preview,
		provas,
		onchange,
		online
	}: {
		json: JsonDocument;
		items: ColumnItem[];
		problems: Problem[];
		/** The text the problems are about. */
		checkedJson: JsonDocument | null;
		preview: ResultadoPreview | null;
		/** The names of the event's provas. */
		provas: Map<string, string>;
		/** The whole new text, and which box changed it. */
		onchange: (text: string, mark: string) => void;
		/** Goes to a part in the JSON. */
		online: (path: Path) => void;
	} = $props();

	const TIEBREAK: Path = ['tiebreak'];
	const id = $props.id();
	let tiebreak = $state<SlotInput>();

	const at = (from: JsonDocument | null, key: string) => {
		const value = from === null ? null : valueAt(from, [key]);
		return typeof value === 'string' || typeof value === 'number' ? String(value) : '';
	};
	const by = $derived(at(json, 'pos'));
	const filter = $derived(at(json, 'filter'));
	const headers = $derived([...new Set(items.map((item) => item.header).filter((header) => header !== ''))]);
	const given = $derived((preview?.names ?? []).filter((one) => preview?.filters.includes(one.name)));
	const saidOf = (key: string) => problems.find((problem) => problem.paths.some((path) => keyOf(path) === key));

	const setText = (key: string, value: string) => onchange(value === '' ? json.remove([key]) : json.setKey([], key, JSON.stringify(value)), '');
	export const insert = (what: string) => tiebreak?.insert(what);
	export const goToError = () => tiebreak?.goToError();
</script>

{#snippet said(key: string, help: string)}
	{@const problem = saidOf(key)}
	<p class="help {problem?.severity ?? ''}" id="{id}-{key}-help">{problem?.message ?? help}</p>
{/snippet}

<label for="{id}-pos">Classificar pela coluna</label>
<select id="{id}-pos" value={by} onchange={(event) => setText('pos', event.currentTarget.value)} aria-describedby="{id}-pos-help">
	<option value="">Não classificar</option>
	{#each headers as header (header)}<option value={header}>{header}</option>{/each}
	{#if by !== '' && !headers.includes(by)}<option value={by}>{by} (não existe)</option>{/if}
</select>
{@render said('pos', 'Quem não tem valor nesta coluna fica no fim, sem posição.')}

<label for="{id}-order">Quem vem primeiro</label>
<select id="{id}-order" value={at(json, 'pos_order').toLowerCase() === 'asc' ? 'asc' : 'desc'} onchange={(event) => setText('pos_order', event.currentTarget.value)} aria-describedby="{id}-pos_order-help">
	<option value="desc">O maior valor</option>
	<option value="asc">O menor valor</option>
</select>
{@render said('pos_order', '')}

<SlotInput
	bind:this={tiebreak}
	label="Desempate"
	help="Vazio: não desempata. Vale o mesmo sentido: o maior, ou o menor, vem primeiro."
	path={TIEBREAK}
	value={at(json, 'tiebreak')}
	{problems}
	checkedValue={at(checkedJson, 'tiebreak')}
	names={namesFor(preview, TIEBREAK, provas)}
	onchange={(formula) => onchange(setOptional(json, TIEBREAK, formula), 'tiebreak')}
	onuse={() => {}}
/>

<label for="{id}-filter">Só mostrar os carros que têm</label>
<select id="{id}-filter" value={filter} onchange={(event) => setText('filter', event.currentTarget.value)} aria-describedby="{id}-filter-help">
	<option value="">Mostrar todos</option>
	{#each given as { name, help, provas: from } (name)}<option value={name}>{name} · {help || from.at(-1)}</option>{/each}
	{#if filter !== '' && !given.some((one) => one.name === filter)}<option value={filter}>{filter}</option>{/if}
</select>
{@render said('filter', 'Aparece quem tem este valor, e não zero. Só servem valores calculados da 1ª prova.')}

{#each hiddenOfResultado(json) as { path, what } (keyOf(path))}
	<p class="hidden">{what} <button type="button" class="link" onclick={() => online(path)}>Ver no JSON</button></p>
{/each}

<style>
	label {
		font: 600 15px/20px var(--font-data);
	}
	select {
		display: block;
		flex: none;
		width: 100%;
		min-width: 0;
		height: 44px;
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	/* Two lines, always there. */
	.help {
		flex: none;
		height: 44px;
		overflow: hidden auto;
		padding-top: 2px;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	.error {
		color: var(--danger);
	}
	.warning {
		color: var(--warn);
	}
	.hidden {
		margin-top: var(--space-1);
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
</style>
