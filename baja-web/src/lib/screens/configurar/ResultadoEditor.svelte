<!--
	A resultado's config, seen in three ways: its columns, how it ranks, and
	its JSON. As in ProvaEditor.svelte there is ONE text, and each change
	replaces a piece of it (resultadoModel.ts). Here the ticked provas count
	too: another one gives other names and other numbers.

	Below them, over the whole width: the table as the site draws it, and what
	is wrong. The server answers both while somebody types.
-->
<script lang="ts">
	import { onDestroy, tick, untrack } from 'svelte';
	import { Changes } from './changes.svelte.ts';
	import ColumnDialog, { type ColumnChange } from './ColumnDialog.svelte';
	import ColumnList from './ColumnList.svelte';
	import ColumnSettings from './ColumnSettings.svelte';
	import type { Problem } from './configApi.ts';
	import EditorFrame from './EditorFrame.svelte';
	import { readJson, type Path } from './jsonEdit.ts';
	import { isSameConfig, LiveCheck, type Ask, type Checked } from './liveCheck.svelte.ts';
	import NamesToUse from './NamesToUse.svelte';
	import Problems from './Problems.svelte';
	import { canMove, isName, keyOf, moveItem } from './provaModel.ts';
	import RankingSettings from './RankingSettings.svelte';
	import ReadyColumnDialog from './ReadyColumnDialog.svelte';
	import type { ReadyColumn } from './readyColumns.ts';
	import {
		awardsReading,
		columnItems,
		columnsCanBeDrawn,
		duplicateColumn,
		hiddenOfResultado,
		insertColumn,
		isBracket,
		isInColumn,
		namesFor,
		newColumn,
		renameColumn,
		type ColumnItem,
		type ColumnUse,
		type ResultadoPreview
	} from './resultadoModel.ts';
	import TablePreview from './TablePreview.svelte';
	import { columnUseText } from './texts.ts';
	import ViewButtons from './ViewButtons.svelte';

	let {
		event,
		text = $bindable(),
		provas = $bindable(),
		eventProvas,
		problems,
		checked,
		note,
		preview,
		summaryId,
		ask,
		onlive
	}: {
		event: string;
		text: string;
		/** Those it reads. */
		provas: string[];
		eventProvas: { id: string; name: string }[];
		/** Of the last check, whoever asked for it; null before the first. */
		problems: Problem[] | null;
		/** What they are about. */
		checked: Checked | null;
		note: string;
		/** Of what it opens with, when the server already sent it. */
		preview: ResultadoPreview | null;
		summaryId: string;
		ask: Ask;
		/** What was found while somebody types, and in what. */
		onlive: (problems: Problem[], about: Checked) => void;
	} = $props();

	type Drawn = 'colunas' | 'classificacao';
	type View = Drawn | 'json';
	type Panel = 'site' | 'problemas';
	const VIEWS: [Drawn, string][] = [
		['colunas', 'Colunas'],
		['classificacao', 'Classificação']
	];

	const json = $derived(readJson(text));
	const isDrawn = $derived(columnsCanBeDrawn(json));
	const items = $derived(columnItems(json));
	const found = $derived(problems ?? []);
	const provaNames = $derived(new Map(eventProvas.map((prova) => [prova.id, prova.name])));
	const notThis = $derived(
		isBracket(json)
			? 'Este resultado é um chaveamento: ele mostra as partidas de um torneio, e não tem colunas. Ele só pode ser mudado no JSON.'
			: 'O texto não é a configuração de um resultado: ela começa com {, termina com }, e "colunas" é uma lista. "Colunas" e "Classificação" voltam quando isso for corrigido.'
	);

	let view = $state<View>(untrack(() => (isDrawn ? 'colunas' : 'json')));
	/** Each view remembers what was open below it. */
	let panels = $state<Record<View, Panel>>({ colunas: 'site', classificacao: 'site', json: 'problemas' });
	const panel = $derived(panels[view]);

	// ---- Changes, and "Desfazer" ----------------------------------------------

	const changes = untrack(() => new Changes<Checked>({ text, provas }, isSameConfig));

	function change(next: string, mark: string) {
		if (next === text) return;
		changes.remember({ text, provas }, { text: next, provas }, mark);
		text = next;
	}
	$effect.pre(() => changes.see({ text, provas }));
	function undoLast() {
		const before = changes.undo();
		if (before === null) return;
		const chosen = selected;
		({ text, provas } = before);
		// The same one stays chosen, also when it was somewhere else.
		const same = chosen && columnItems(readJson(before.text)).find((item) => item.header === chosen.header);
		if (same) choose(same.path);
	}

	// ---- What is chosen ---------------------------------------------------------

	let columnPath = $state.raw<Path | null>(null);
	const selected = $derived(items.find((item) => columnPath !== null && keyOf(item.path) === keyOf(columnPath)) ?? items[0]);
	const selectedKey = $derived(selected ? keyOf(selected.path) : '');
	let headerError = $state('');

	function choose(path: Path) {
		columnPath = path;
		headerError = '';
	}

	let frame = $state<ReturnType<typeof EditorFrame<Drawn>>>();
	let columnList = $state<ColumnList>();
	let columnSettings = $state<ColumnSettings>();
	let ranking = $state<RankingSettings>();

	export async function goToLine(line: number) {
		await frame?.goToLine(line);
	}
	const goToPart = (path: Path) => goToLine(json.line(path) ?? 1);
	/** To what is marked inside a formula. */
	async function goToMark(problem: Problem) {
		const path = problem.paths[0];
		const column = items.find((item) => path !== undefined && isInColumn(path, item));
		const isTiebreak = path !== undefined && keyOf(path) === 'tiebreak';
		if (!isDrawn || (!column && !isTiebreak)) return problem.line === null ? undefined : goToLine(problem.line);
		view = column ? 'colunas' : 'classificacao';
		if (column) choose(column.path);
		await tick();
		if (column) columnSettings?.goToError(path);
		else ranking?.goToError();
	}

	/** To what stopped a save: in the view that is open, when it shows it. */
	export function goToProblem(problem: Problem) {
		panels[view] = 'problemas';
		const column = items.find((item) => problem.paths.some((path) => isInColumn(path, item)));
		if (view === 'json' || !isDrawn || !column) {
			if (problem.line !== null) void goToLine(problem.line);
			return;
		}
		view = 'colunas';
		panels.colunas = 'problemas';
		choose(column.path);
		if (problem.marks.length > 0) void goToMark(problem);
		else void focusText();
	}
	export async function focusText() {
		await tick();
		if (view === 'json') frame?.focusJson();
		else columnList?.focus();
	}

	// ---- What the server says meanwhile -------------------------------------------

	const live = untrack(() => new LiveCheck<ResultadoPreview>((question) => ask(question), (all, question) => onlive(all, question), preview, preview === null ? null : { text, provas, asked: {} }));
	onDestroy(() => live.stop());
	$effect(() => {
		const question = { text, provas, asked: {} };
		const isShown = checked !== null && isSameConfig(checked, question);
		untrack(() => {
			live.want(question, isShown, changes.isPress ? 0 : undefined);
			changes.isPress = false;
		});
	});
	const isOld = $derived(live.about === null || !isSameConfig(live.about, { text, provas }));
	const checkedJson = $derived(checked === null ? null : readJson(checked.text));
	const useOf = (path: Path): ColumnUse | null => live.preview?.uses.find((use) => keyOf(use.path) === keyOf(path)) ?? null;
	const awardsOf = (header: string) => (header === '' ? [] : awardsReading(live.preview?.awards ?? [], header));
	const used = $derived.by(() => {
		const use = selected ? useOf(selected.path) : null;
		return use === null ? '' : columnUseText(use, awardsOf(selected!.header).length);
	});

	// ---- Titles and removing: first, who uses it -------------------------------------

	let asking = false;
	let pending = $state.raw<ColumnChange | null>(null);
	const NOT_ASKED = 'Não foi possível ver quem usa esta coluna. Tente de novo.';

	/** @returns undefined when it could not be asked, or something changed meanwhile */
	async function freshUse(path: Path): Promise<ColumnUse | null | undefined> {
		if (asking) return undefined;
		asking = true;
		const about = { text, provas };
		const isKnown = await live.now({ ...about, asked: {} });
		asking = false;
		if (!isKnown || !isSameConfig(about, { text, provas })) return undefined;
		return live.isPreviewOfText ? useOf(path) : null;
	}
	const isUsed = (use: ColumnUse | null, header: string) => use === null || use.formulas.length > 0 || use.ranking || awardsOf(header).length > 0;

	function placesOf(use: ColumnUse | null): string[] {
		if (use === null) return [];
		const formulas = use.formulas.map(({ path }) => {
			const column = items.find((item) => isInColumn(path, item));
			return column ? `Coluna ${column.header === '' ? 'sem título' : `"${column.header}"`}` : 'Desempate';
		});
		return [...formulas, ...(use.ranking ? ['Classificação: a tabela é ordenada por ela'] : [])];
	}
	/** Why the formulas cannot get the new title in the place of the old one. */
	function onlyTheTitle(use: ColumnUse | null, to: string): string {
		if (use === null || use.formulas.length === 0) return '';
		if (!isName(to)) return 'As fórmulas não podem ser trocadas junto: elas só leem títulos sem espaço e sem acento.';
		if (live.preview?.names.some((one) => one.name === to)) return `As fórmulas não podem ser trocadas junto: as provas já têm $${to}, e os dois ficariam misturados.`;
		return '';
	}

	async function changeHeader(item: ColumnItem, to: string) {
		headerError = '';
		const box = columnSettings;
		if (to === item.header) return box?.resetHeader();
		if (to !== '' && items.some((other) => other.header === to && keyOf(other.path) !== keyOf(item.path))) return void (headerError = 'Outra coluna já tem este título.');
		const use = await freshUse(item.path);
		if (use === undefined) {
			box?.resetHeader();
			headerError = NOT_ASKED;
			return;
		}
		const go = (alsoHere: boolean) => change(renameColumn(json, item, to, use, alsoHere), '');
		if (!isUsed(use, item.header)) go(false);
		else pending = { from: item.header, to, use, awards: awardsOf(item.header), places: placesOf(use), onlyTheTitle: onlyTheTitle(use, to), keep: () => box?.resetHeader(), go };
	}

	async function remove(item: ColumnItem) {
		headerError = '';
		const use = await freshUse(item.path);
		if (use === undefined) return void (headerError = NOT_ASKED);
		const go = () => {
			const index = Number(item.path[1]);
			const isLast = index === items.length - 1;
			change(json.remove(item.path), '');
			if (selectedKey === keyOf(item.path) || isLast) columnPath = ['colunas', Math.max(isLast ? index - 1 : index, 0)];
		};
		if (!isUsed(use, item.header)) go();
		else pending = { from: item.header, to: null, use, awards: awardsOf(item.header), places: placesOf(use), onlyTheTitle: '', keep: () => {}, go };
	}

	// ---- The other buttons ----------------------------------------------------------

	function put({ text: next, path }: { text: string; path: Path }) {
		change(next, '');
		choose(path);
	}
	async function addColumn() {
		put(insertColumn(json, selected?.path ?? null, newColumn(items)));
		await tick();
		columnSettings?.focusHeader();
	}
	let isReadyOpen = $state(false);
	/** All of it is undone in one go. Position, number and team go first, as in every resultado. */
	function useReady(ready: ReadyColumn, columns: string[]) {
		let at: Path | null = ready === 'identity' ? null : (selected?.path ?? null);
		let next = json;
		let first: Path | null = null;
		columns.forEach((column, index) => {
			const added = ready === 'identity' && items.length > 0 ? { text: next.insertItem(['colunas'], index, column), path: ['colunas', index] as Path } : insertColumn(next, at, column);
			next = readJson(added.text);
			at = added.path;
			first ??= added.path;
		});
		if (first !== null) put({ text: next.text, path: first });
	}
</script>

<EditorFrame
	bind:this={frame}
	views={VIEWS}
	bind:view
	{json}
	{isDrawn}
	{notThis}
	problems={found}
	{summaryId}
	canUndo={changes.length > 0}
	listLabel={view === 'colunas' ? 'Lista de colunas' : 'Classificação'}
	settingsLabel={view === 'colunas' ? 'Ajustes da coluna' : 'O que o desempate pode usar'}
	ontext={(next) => change(next, 'json')}
	onundo={undoLast}
>
	{#snippet list()}
		{#if view === 'colunas'}
			<ColumnList
				bind:this={columnList}
				{items}
				selected={selectedKey}
				problems={found}
				ranking={typeof (json.value as { pos?: unknown }).pos === 'object' ? '' : String((json.value as { pos?: unknown }).pos ?? '')}
				canMoveUp={selected !== undefined && canMove(json, selected.path, -1)}
				canMoveDown={selected !== undefined && canMove(json, selected.path, 1)}
				onselect={choose}
				onmove={(by) => selected && put(moveItem(json, selected.path, by))}
				onnew={addColumn}
				onready={() => (isReadyOpen = true)}
				onduplicate={() => selected && put(duplicateColumn(json, selected, items))}
				onremove={() => selected && remove(selected)}
			/>
			{@const hidden = hiddenOfResultado(json)}
			{#if hidden.length > 0}
				<ul class="hidden">
					{#each hidden as { path, what } (keyOf(path))}<li>{what} <button type="button" class="link" onclick={() => goToPart(path)}>Ver no JSON</button></li>{/each}
				</ul>
			{/if}
		{:else}
			<div class="ranking">
				<RankingSettings bind:this={ranking} {json} {items} problems={found} {checkedJson} preview={live.preview} provas={provaNames} onchange={change} online={goToPart} />
			</div>
		{/if}
	{/snippet}
	{#snippet settings()}
		{#if view === 'classificacao'}
			<NamesToUse names={namesFor(live.preview, ['tiebreak'], provaNames)} oninsert={(what) => ranking?.insert(what)} />
		{:else if selected}
			{#key selectedKey}
				<ColumnSettings
					bind:this={columnSettings}
					{json}
					item={selected}
					problems={found}
					{checkedJson}
					preview={live.preview}
					provas={provaNames}
					{headerError}
					{used}
					onchange={change}
					onheader={(header) => changeHeader(selected, header)}
					online={goToPart}
				/>
			{/key}
		{/if}
	{/snippet}
</EditorFrame>

<div class="below">
	<ViewButtons
		label="Abaixo da configuração"
		views={[
			{ key: 'site', name: 'Como fica no site' },
			{ key: 'problemas', name: 'Problemas', count: problems === null ? '' : `(${problems.length})` }
		]}
		chosen={panel}
		onchoose={(key) => (panels[view] = key)}
	/>
	<div class="panel">
		{#if panel === 'site'}
			<TablePreview table={live.preview?.table ?? null} {event} {isOld} nothing={isBracket(json) ? 'O chaveamento não aparece aqui.' : frame?.lockText() || 'Ainda não há o que mostrar.'} />
		{:else}
			<Problems {problems} {note} {summaryId} online={goToLine} onmark={goToMark} />
		{/if}
	</div>
</div>

<ReadyColumnDialog isOpen={isReadyOpen} {items} names={live.preview?.names ?? []} onuse={useReady} onclose={() => (isReadyOpen = false)} />
<ColumnDialog change={pending} onclose={() => (pending = null)} />

<style>
	.below {
		margin-top: var(--space-4);
	}
	/* The same for both: choosing the other one moves nothing. */
	.panel {
		height: max(448px, 60svh);
		margin-top: var(--space-2);
	}
	.ranking {
		height: 100%;
		padding: 2px var(--space-2) var(--space-4) 2px;
		overflow-y: auto;
		scrollbar-gutter: stable;
	}
	.hidden {
		flex: none;
		margin: var(--space-2) 0 0;
		padding: 0;
		color: var(--ink-muted);
		font-size: 15px;
		list-style: none;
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
