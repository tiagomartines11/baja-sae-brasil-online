<!--
	A prova's config, seen in three ways: its fields, its formulas and its JSON.

	There is ONE text, `text`. "Campos" and "Fórmulas" are drawn from it, and
	each change in them replaces a piece of it (provaModel.ts). So a change
	made in one view is in the others at once, "Desfazer" works for all three,
	and what the first two do not show stays as it was.

	Next to it: what the judge will see, one car's calculation, and what is
	wrong. The server answers all three while somebody types (liveCheck.svelte.ts).
-->
<script lang="ts">
	import { onDestroy, tick, untrack } from 'svelte';
	import FormFields from '#lib/screens/notas/FormFields.svelte';
	import { FormState } from '#lib/screens/notas/formState.svelte.ts';
	import { displayValue, typedFromStored, valueProblem, type Form } from '#lib/screens/notas/scoreForm.ts';
	import CarSteps from './CarSteps.svelte';
	import { Changes } from './changes.svelte.ts';
	import type { PreviewAsked, Problem } from './configApi.ts';
	import EditorFrame from './EditorFrame.svelte';
	import FieldList from './FieldList.svelte';
	import FieldSettings from './FieldSettings.svelte';
	import FormulaList from './FormulaList.svelte';
	import FormulaSettings from './FormulaSettings.svelte';
	import { readJson, type Path } from './jsonEdit.ts';
	import { isSameConfig, LiveCheck, type Ask, type Checked } from './liveCheck.svelte.ts';
	import Problems from './Problems.svelte';
	import {
		addFormula,
		canBeDrawn,
		canMove,
		codesOf,
		duplicate,
		fieldItems,
		formulaItems,
		hiddenParts,
		insertAfter,
		isAbout,
		isName,
		keyOf,
		moveItem,
		newField,
		newGroup,
		provaType,
		rename,
		setFormula,
		setSetting,
		usableNames,
		valueAt,
		valuesFor,
		type FieldItem,
		type FormulaGroup,
		type FormulaItem,
		type Preview,
		type Use
	} from './provaModel.ts';
	import ReadyDialog from './ReadyDialog.svelte';
	import { sourcesFor, type Built, type ReadyFormula } from './readyFormulas.ts';
	import RenameDialog, { type Change } from './RenameDialog.svelte';
	import { count, useText } from './texts.ts';
	import ViewButtons from './ViewButtons.svelte';

	let {
		text = $bindable(),
		problems,
		checked,
		note,
		preview,
		countingPage,
		summaryId,
		ask,
		onlive
	}: {
		text: string;
		/** Of the last check, whoever asked for it; null before the first. */
		problems: Problem[] | null;
		/** What they are about. */
		checked: Checked | null;
		note: string;
		/** Of the text it opens with, when the server already sent it. */
		preview: Preview | null;
		/** The address of the lap counting's own page; null for a prova that does not exist yet. */
		countingPage: string | null;
		summaryId: string;
		ask: Ask;
		/** What was found while somebody types, and in what. */
		onlive: (problems: Problem[], about: Checked) => void;
	} = $props();

	type Drawn = 'campos' | 'formulas';
	type View = Drawn | 'json';
	type Panel = 'juiz' | 'conta' | 'problemas';
	const VIEWS: [Drawn, string][] = [
		['campos', 'Campos'],
		['formulas', 'Fórmulas']
	];

	const json = $derived(readJson(text));
	const isDrawn = $derived(canBeDrawn(json));
	const fields = $derived(fieldItems(json));
	const formulas = $derived(formulaItems(json));
	const found = $derived(problems ?? []);

	// A bracket has next to nothing to show in "Campos".
	let view = $state<View>(untrack(() => (isDrawn && !json.has(['seeding']) ? 'campos' : 'json')));
	/** Each view remembers what was open next to it. */
	let panels = $state<Record<View, Panel>>({ campos: 'juiz', formulas: 'conta', json: 'problemas' });
	const panel = $derived(panels[view]);

	// ---- Changes, and "Desfazer" ----------------------------------------------

	const changes = untrack(() => new Changes(text, (a, b) => a === b));

	function change(next: string, mark: string) {
		if (next === text) return;
		changes.remember(text, next, mark);
		text = next;
	}
	$effect.pre(() => changes.see(text));
	function undoLast() {
		const before = changes.undo();
		if (before === null) return;
		const [field, formula] = [chosenField, chosenFormula];
		text = before;
		// The same one stays chosen, also when it was somewhere else.
		if (field) chooseField(fieldItems(readJson(before)).find((one) => one.kind === field.kind && one.code === field.code && one.name === field.name)?.path ?? field.path);
		if (formula) formulaPath = formula.path;
	}

	// ---- What is chosen ---------------------------------------------------------

	let fieldPath = $state.raw<Path | null>(null);
	let formulaPath = $state.raw<Path | null>(null);
	const chosenField = $derived(fields.find((item) => fieldPath !== null && keyOf(item.path) === keyOf(fieldPath)) ?? fields[0]);
	const chosenFormula = $derived(formulas.find((item) => formulaPath !== null && keyOf(item.path) === keyOf(formulaPath)) ?? formulas[0]);
	const fieldKey = $derived(chosenField ? keyOf(chosenField.path) : '');
	const formulaKey = $derived(chosenFormula ? keyOf(chosenFormula.path) : '');
	let codeError = $state('');
	let nameError = $state('');

	function chooseField(path: Path) {
		fieldPath = path;
		codeError = '';
	}
	function chooseFormula(path: Path) {
		formulaPath = path;
		nameError = '';
	}

	let frame = $state<ReturnType<typeof EditorFrame<Drawn>>>();
	let fieldList = $state<FieldList>();
	let formulaList = $state<FormulaList>();
	let fieldSettings = $state<FieldSettings>();
	let formulaSettings = $state<FormulaSettings>();

	export async function goToLine(line: number) {
		await frame?.goToLine(line);
	}
	const goToPart = (path: Path) => goToLine(json.line(path) ?? 1);
	/** To what is marked inside a formula. */
	async function goToMark(problem: Problem) {
		const formula = formulas.find((item) => problem.paths.some((path) => keyOf(item.path) === keyOf(path)));
		if (!formula || !isDrawn) return problem.line === null ? undefined : goToLine(problem.line);
		view = 'formulas';
		chooseFormula(formula.path);
		await tick();
		formulaSettings?.goToError();
	}

	/** To what stopped a save: in the view that is open, when it shows it. */
	export function goToProblem(problem: Problem) {
		panels[view] = 'problemas';
		for (const path of problem.paths) {
			const field = fields.find((item) => isAbout(path, item));
			const formula = formulas.find((item) => keyOf(item.path) === keyOf(path));
			if (view === 'json' || (!field && !formula)) continue;
			view = field ? 'campos' : 'formulas';
			panels[view] = 'problemas';
			if (field) chooseField(field.path);
			if (formula && problem.marks.length > 0) void goToMark(problem);
			else {
				if (formula) chooseFormula(formula.path);
				void focusText();
			}
			return;
		}
		if (problem.line !== null) void goToLine(problem.line);
	}
	export async function focusText() {
		await tick();
		if (view === 'json') frame?.focusJson();
		else if (view === 'campos') fieldList?.focus();
		else formulaList?.focus();
	}

	// ---- What the server says meanwhile -------------------------------------------

	const live = untrack(
		() =>
			new LiveCheck<Preview>(
				(question) => ask(question),
				(all, question) => {
					onlive(all, question);
					showCar(question.asked);
				},
				preview,
				preview === null ? null : { text, provas: [], asked: { car: null, values: null } }
			)
	);
	onDestroy(() => live.stop());

	const NO_FORM: Form = { kind: 'normal', fields: [], passes: [] };
	const form = $derived<Form>(live.preview?.form ?? NO_FORM);
	const judge = new FormState(() => form);
	/** The car the person chose; null for the first one with a score. */
	let chosenCar = $state<number | null>(null);
	const car = $derived(live.preview?.car ?? null);
	const isTrying = $derived(judge.isChanged);

	/** Only what the judge's screen would accept. */
	const tried = $derived(Object.fromEntries(Object.entries(judge.sent).filter(([code, value]) => valueProblem(form.fields.find((field) => field.code === code)!, value) === null)));
	const asked = $derived<PreviewAsked>({ car: chosenCar, values: isTrying ? tried : null });

	/** Puts the car's own numbers in the judge's form, unless somebody is typing there. */
	function showCar(about: PreviewAsked) {
		if (judge.isChanged || (about.values ?? null) !== null) return;
		judge.open(typedFromStored(form, form.kind === 'rolling' ? {} : (car?.values ?? {})), null);
	}
	untrack(() => showCar({}));

	$effect(() => {
		const question = { text, provas: [], asked };
		const isShown = checked !== null && isSameConfig(checked, question);
		untrack(() => {
			live.want(question, isShown, changes.isPress ? 0 : undefined);
			changes.isPress = false;
		});
	});
	function chooseCar(number: number) {
		chosenCar = number;
		stopTrying();
	}
	/** One of these, in "Conta"; pressed again, the next one. */
	function showOneOf(numbers: number[]) {
		chooseCar(numbers.find((number) => number > (car?.number ?? 0)) ?? numbers[0]);
		panels[view] = 'conta';
	}
	function stopTrying() {
		judge.open(judge.shown, null);
		changes.isPress = true;
	}

	const countedValues = $derived(Object.fromEntries(form.fields.filter((field) => field.counted).map((field) => [field.code, displayValue(field, car?.values[field.code])])));
	const countedKeys = $derived.by(() => {
		const codes = form.fields.filter((field) => field.counted).map((field) => field.code);
		return new Set(fields.filter((item) => codesOf(item, fields).some((code) => codes.includes(code))).map((item) => keyOf(item.path)));
	});
	const useOf = (path: Path) => live.preview?.uses.find((use) => keyOf(use.path) === keyOf(path)) ?? null;
	const usedText = (path: Path, isField: boolean) => {
		const use = useOf(path);
		return use === null ? '' : useText(use, isField);
	};
	const ofFormula = $derived(live.preview?.formulas.find((one) => keyOf(one.path) === formulaKey) ?? null);
	const names = $derived(chosenFormula ? usableNames(ofFormula?.names ?? [], fields, formulas, valuesFor(car, chosenFormula)) : []);
	const checkedJson = $derived(checked === null ? null : readJson(checked.text));
	const checkedFormula = $derived.by(() => {
		const formula = checkedJson === null || !chosenFormula ? null : valueAt(checkedJson, chosenFormula.path);
		return typeof formula === 'string' ? formula : '';
	});

	// ---- Codes, names and removing: first, who uses it -------------------------------

	let asking = false;
	let pending = $state.raw<Change | null>(null);

	const isUsed = (use: Use | null) => use === null || use.formulas.length > 0 || use.elsewhere.length > 0 || use.cars > 0;

	/** @returns undefined when it could not be asked, or the text changed meanwhile */
	async function freshUse(path: Path): Promise<Use | null | undefined> {
		if (asking) return undefined;
		asking = true;
		const about = text;
		const isKnown = await live.now({ text: about, provas: [], asked });
		asking = false;
		if (!isKnown || text !== about) return undefined;
		return live.isPreviewOfText ? useOf(path) : null;
	}

	const NOT_ASKED = 'Não foi possível ver quem usa este nome. Tente de novo.';
	const BAD_NAME = 'Só letras sem acento, números e _, sem começar com número.';

	/** The names of this prova that formulas would confuse with the new one. */
	function clash(use: Use | null, from: string, to: string): string {
		const taken = new Set([...(live.preview?.formulas.flatMap((one) => one.names) ?? []), ...formulas.map((one) => one.name)]);
		const mixed = use?.formulas.flatMap((one) => one.names.map((name) => to + name.slice(from.length))).find((name) => taken.has(name));
		return mixed === undefined ? '' : `As fórmulas não podem ser trocadas junto: já existe $${mixed} nesta prova, e os dois ficariam misturados.`;
	}

	async function changeCode(item: FieldItem, code: string) {
		codeError = '';
		if (code === item.code) return fieldSettings?.resetCode();
		if (!isName(code)) return void (codeError = BAD_NAME);
		const own = codesOf({ ...item, code }, fields);
		if (fields.some((other) => other !== item && codesOf(other, fields).some((one) => own.includes(one)))) return void (codeError = 'Outro campo já tem este código.');
		const settings = fieldSettings;
		const use = item.code === '' ? null : await freshUse(item.path);
		if (use === undefined) {
			settings?.resetCode();
			codeError = NOT_ASKED;
			return;
		}
		const go = (alsoFormulas: boolean) => change(rename(json, item.path, item.code, code, use, alsoFormulas), '');
		if (item.code === '' || !isUsed(use)) go(false);
		else pending = { what: 'field', from: item.code, to: code, use, onlyTheCode: clash(use, item.code, code), keep: () => settings?.resetCode(), go };
	}

	async function changeName(item: FormulaItem, name: string) {
		nameError = '';
		if (name === item.name) return formulaSettings?.resetName();
		if (!isName(name)) return void (nameError = BAD_NAME);
		if (json.has([item.group, name])) return void (nameError = 'Já existe uma fórmula com este nome aqui.');
		const settings = formulaSettings;
		const use = await freshUse(item.path);
		if (use === undefined) {
			settings?.resetName();
			nameError = NOT_ASKED;
			return;
		}
		const go = (alsoFormulas: boolean) => {
			const isChosen = formulaKey === keyOf(item.path);
			change(rename(json, item.path, item.name, name, use, alsoFormulas), '');
			if (isChosen) formulaPath = [item.group, name];
		};
		if (isUsed(use)) pending = { what: 'formula', from: item.name, to: name, use, onlyTheCode: clash(use, item.name, name), keep: () => settings?.resetName(), go };
		else go(false);
	}

	async function remove(what: 'field' | 'group' | 'formula', path: Path, name: string) {
		const use = await freshUse(path);
		if (use === undefined) {
			if (what === 'formula') nameError = NOT_ASKED;
			else codeError = NOT_ASKED;
			return;
		}
		const go = () => {
			const [list, chosen] = what === 'formula' ? [formulas, formulaKey] : [fields.filter((item) => item.path.length === path.length), fieldKey];
			const at = list.findIndex((item) => keyOf(item.path) === keyOf(path));
			const next = what === 'formula' ? list[at + 1] : list[at + 1] ? { path } : undefined;
			change(json.remove(path), '');
			if (chosen !== keyOf(path)) return;
			const after = (next ?? list[at - 1])?.path ?? null;
			if (what === 'formula') formulaPath = after;
			else fieldPath = after ?? path.slice(0, 2);
		};
		if (isUsed(use)) pending = { what, from: name, to: null, use, onlyTheCode: '', keep: () => {}, go };
		else go();
	}

	/** Fewer repetitions leave the scores of the last ones behind. */
	async function repeat(item: FieldItem, times: number) {
		const go = () => change(setSetting(json, item.path, 'repetir', String(times)), '');
		const before = Number(item.values.repetir) || 0;
		if (times >= before) return go();
		const all = await freshUse(item.path);
		if (all === undefined) return void (codeError = NOT_ASKED);
		if (all === null) return go();
		const left = new Set(
			fields.filter((one) => one.isInner && one.path[1] === item.path[1]).flatMap((one) => Array.from({ length: before - times }, (_, index) => `${one.code}_${times + index + 1}`))
		);
		const places = <Place extends { names: string[] }>(list: Place[]) => list.map((place) => ({ ...place, names: place.names.filter((name) => left.has(name)) })).filter((place) => place.names.length > 0);
		const scores = Object.fromEntries(Object.entries(all.scores).filter(([name]) => left.has(name)));
		const use: Use = {
			path: all.path,
			formulas: places(all.formulas),
			elsewhere: all.elsewhere.map((one) => ({ ...one, places: places(one.places) })).filter((one) => one.places.length > 0),
			cars: Math.max(0, ...Object.values(scores)),
			scores
		};
		if (isUsed(use)) pending = { what: 'repetitions', from: item.name || 'grupo', to: null, use, onlyTheCode: '', keep: () => {}, go };
		else go();
	}

	// ---- The other buttons ----------------------------------------------------------

	function put({ text: next, path }: { text: string; path: Path }) {
		change(next, '');
		if (path[0] === 'inputs') chooseField(path);
		else chooseFormula(path);
	}
	function addField() {
		const isEmptyGroup = chosenField?.kind === 'group' && Array.isArray(chosenField.values.inputs) && chosenField.values.inputs.length === 0;
		if (!isEmptyGroup) return put(insertAfter(json, chosenField?.path ?? null, newField(fields)));
		const list = [...chosenField.path, 'inputs'];
		put({ text: json.insertItem(list, 0, newField(fields)), path: [...list, 0] });
	}
	/** A group cannot be inside another. */
	const addGroup = () => put(insertAfter(json, chosenField?.path.slice(0, 2) ?? null, newGroup(fields)));
	async function addNewFormula(group: FormulaGroup) {
		put(addFormula(json, group, { vars: 'CONTA', min_max: 'VALOR', pontos: 'PTS' }[group], ''));
		await tick();
		formulaSettings?.focus();
	}

	let isReadyOpen = $state(false);
	/** In the chosen formula when it is still empty; otherwise a new one. All of it is undone in one go. */
	function useReady({ group, name }: ReadyFormula, { formula, compare }: Built) {
		const empty = chosenFormula?.group === group && chosenFormula.formula === '' ? chosenFormula.path : null;
		const before = compare === null ? json : readJson(addFormula(json, 'min_max', compare, `$${compare}`).text);
		put(empty ? { text: setFormula(before, empty, formula), path: empty } : addFormula(before, group, name, formula));
	}
</script>

<EditorFrame
	bind:this={frame}
	views={VIEWS}
	bind:view
	{json}
	{isDrawn}
	notThis={'O texto não é a configuração de uma prova: ela começa com { e termina com }. "Campos" e "Fórmulas" voltam quando isso for corrigido.'}
	problems={found}
	{summaryId}
	canUndo={changes.length > 0}
	listLabel={view === 'campos' ? 'Lista de campos' : 'Lista de fórmulas'}
	settingsLabel={view === 'campos' ? 'Ajustes do campo' : 'Ajustes da fórmula'}
	ontext={(next) => change(next, 'json')}
	onundo={undoLast}
>
	{#snippet extra()}
		<p class="type">Tipo: {provaType(json)} <button type="button" class="link" aria-label="Ver o tipo no JSON" onclick={() => goToPart(['type'])}>Ver no JSON</button></p>
	{/snippet}
	{#snippet list()}
		{#if view === 'campos'}
			<FieldList
				bind:this={fieldList}
				items={fields}
				selected={fieldKey}
				problems={found}
				countedCodes={countedKeys}
				canMoveUp={chosenField !== undefined && canMove(json, chosenField.path, -1)}
				canMoveDown={chosenField !== undefined && canMove(json, chosenField.path, 1)}
				onselect={chooseField}
				onmove={(by) => chosenField && put(moveItem(json, chosenField.path, by))}
				onnew={addField}
				onnewgroup={addGroup}
				onduplicate={() => chosenField && put(duplicate(json, chosenField, fields))}
				onremove={() => chosenField && remove(chosenField.kind === 'group' ? 'group' : 'field', chosenField.path, chosenField.code || chosenField.name || 'este campo')}
			/>
			{@render elsewhere()}
		{:else}
			<FormulaList
				bind:this={formulaList}
				items={formulas}
				selected={formulaKey}
				problems={found}
				onselect={chooseFormula}
				onnew={addNewFormula}
				onready={() => (isReadyOpen = true)}
				onremove={() => chosenFormula && remove('formula', chosenFormula.path, chosenFormula.name)}
			/>
			{@render elsewhere()}
		{/if}
	{/snippet}
	{#snippet settings()}
		{#if view === 'campos'}
			{#if chosenField}
				{#key fieldKey}
					<FieldSettings
						bind:this={fieldSettings}
						{json}
						item={chosenField}
						items={fields}
						isCounted={countedKeys.has(fieldKey)}
						used={usedText(chosenField.path, true)}
						{codeError}
						onchange={change}
						oncode={(code) => changeCode(chosenField, code)}
						onrepeat={(times) => repeat(chosenField, times)}
						online={goToPart}
					/>
				{/key}
			{/if}
		{:else}
			{#if chosenFormula}
				{#key formulaKey}
					<FormulaSettings
						bind:this={formulaSettings}
						item={chosenFormula}
						problems={found}
						{checkedFormula}
						{car}
						results={ofFormula?.results ?? null}
						oncars={showOneOf}
						isWaiting={live.about?.text !== text}
						hasFailed={live.hasFailed}
						{names}
						{nameError}
						used={usedText(chosenFormula.path, false)}
						onformula={(formula) => change(setFormula(json, chosenFormula.path, formula), formulaKey)}
						onname={(name) => changeName(chosenFormula, name)}
						online={() => goToPart(chosenFormula.path)}
					/>
				{/key}
			{/if}
		{/if}
	{/snippet}
	{#snippet side()}
		<ViewButtons
			label="Ao lado da configuração"
			isEven
			views={[
				{ key: 'juiz', name: 'Tela do juiz' },
				{ key: 'conta', name: 'Conta' },
				{ key: 'problemas', name: 'Problemas', count: problems === null ? '' : `(${problems.length})` }
			]}
			chosen={panel}
			onchoose={(key) => (panels[view] = key)}
		/>
		{#if panel === 'problemas'}
			<div class="fill"><Problems {problems} {note} {summaryId} online={goToLine} onmark={goToMark} /></div>
		{:else}
			<div class="car">
				<label for="{summaryId}-car">Carro</label>
				<select id="{summaryId}-car" value={String(car?.number ?? '')} disabled={(live.preview?.cars.length ?? 0) === 0} onchange={(event) => chooseCar(Number(event.currentTarget.value))}>
					{#each live.preview?.cars ?? [] as { number, team, has_score } (number)}<option value={String(number)}>{number} · {team}{has_score ? '' : ' (sem nota)'}</option>{/each}
				</select>
				<button type="button" class="button" disabled={!isTrying} onclick={stopTrying}>Notas do carro</button>
			</div>
			<p class="nothing">Nada daqui é salvo.{isTrying ? ' A conta usa os números que você digitou.' : ''}</p>
			<div class="fill panel" role="group" aria-label={panel === 'juiz' ? 'Tela do juiz' : 'Conta'}>
				<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
				<div class="scrolls" tabindex="0">
					{#if live.preview === null}
						<p>{frame?.lockText() || 'Ainda não há o que mostrar.'}</p>
					{:else if live.preview.form === null}
						<p>A tela do juiz aparece quando cada campo tiver código, nome e tipo, e os de escolha tiverem opções.</p>
					{:else if panel === 'juiz'}
						{#if form.fields.length === 0}<p>Esta prova ainda não tem campos.</p>{/if}
						<FormFields state={judge} counted={countedValues} />
					{:else if car === null}
						<p>Nenhum carro está presente neste evento.</p>
					{:else}
						<CarSteps {car} selected={view === 'formulas' ? formulaKey : ''} />
					{/if}
				</div>
				<!-- Below the fields: it comes with the server's answer, after the person stopped, and must not push them. -->
				{#if panel === 'juiz' && form.kind === 'rolling'}
					<div class="entries">
						<p>{car === null || car.entries.length === 0 ? 'Este carro não tem lançamentos.' : `Este carro tem ${count(car.entries.length, 'lançamento', 'lançamentos')}.`}</p>
						<p>O que você digitar aqui conta como mais um.</p>
					</div>
				{/if}
			</div>
		{/if}
	{/snippet}
</EditorFrame>

{#snippet elsewhere()}
	{@const hidden = hiddenParts(json)}
	{#if hidden.length > 0 || json.has(['contagem'])}
		<ul class="hidden">
			{#each hidden as { path, what } (path[0])}<li>{what} <button type="button" class="link" onclick={() => goToPart(path)}>Ver no JSON</button></li>{/each}
			{#if json.has(['contagem'])}
				<li>A contagem de voltas é configurada na página dela. {#if countingPage}<a href={countingPage} target="_blank" rel="noopener">Abrir em outra aba</a>{/if}</li>
			{/if}
		</ul>
	{/if}
{/snippet}

<ReadyDialog isOpen={isReadyOpen} sourcesOf={(group) => sourcesFor(group, fields, formulas, json.names(['posicoes']))} onuse={useReady} onclose={() => (isReadyOpen = false)} />
<RenameDialog change={pending} onclose={() => (pending = null)} />

<style>
	.type {
		min-height: 24px;
		overflow-wrap: anywhere;
	}
	.scrolls {
		overflow-y: auto;
		scrollbar-gutter: stable;
	}
	.fill {
		flex: 1;
		min-height: 0;
	}
	.panel {
		display: flex;
		flex-direction: column;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	.panel .scrolls {
		position: relative;
		flex: 1;
		min-height: 0;
		padding: var(--space-3);
	}
	.entries {
		flex: none;
		padding: var(--space-2) var(--space-3);
		border-top: 1px solid var(--line);
	}
	.car {
		display: flex;
		align-items: center;
		gap: var(--space-2);
	}
	.car label {
		font: 600 15px/20px var(--font-data);
	}
	.car select {
		flex: 1;
		min-width: 0;
		height: 44px;
		padding: 0 var(--space-2);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	.car .button {
		flex: none;
		padding: var(--space-1) var(--space-2);
		font-size: 15px;
	}
	.nothing {
		height: 28px;
		align-content: center;
		overflow: hidden;
		color: var(--ink-muted);
		font-size: 14px;
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	.hidden {
		flex: none;
		margin: var(--space-2) 0 0;
		padding: 0;
		color: var(--ink-muted);
		font-size: 15px;
		list-style: none;
	}
	.link,
	.hidden a {
		padding: 0;
		border: 0;
		background: none;
		color: var(--link);
		font: inherit;
		text-decoration: underline;
		cursor: pointer;
	}
</style>
