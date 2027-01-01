<!--
	A rolling prova: choose the car, fill in, "Lançar", and the form is ready
	for the next one. Below, the last entries, each with "Corrigir" and
	"Remover".

	The list stays as it is while others add entries: a button says how many
	are new. What was entered here appears at once.
-->
<script lang="ts">
	import { onMount, untrack } from 'svelte';
	import { afterNavigate, goto } from '$app/navigation';
	import { addedEntry, findEntry, newestFirst, type EntryPlace } from './entries.ts';
	import EntryDialog, { type EntryChange } from './EntryDialog.svelte';
	import FormFields from './FormFields.svelte';
	import { FormState } from './formState.svelte.ts';
	import type { Save } from './outbox.ts';
	import { outbox } from './outbox.svelte.ts';
	import type { ProvaModel } from './prova.svelte.ts';
	import { displayValue, typedFields, typedFromSent, typedFromStored, type ScoreEntry } from './scoreForm.ts';
	import { count, dayAndHourOf, hourOf, hourOnDevice, problemText } from './texts.ts';

	let {
		model,
		onlyCar,
		solving,
		onsolving,
		address
	}: {
		model: ProvaModel;
		/** Show every entry of this car, instead of the last ones of all. */
		onlyCar: number | null;
		/** The refused save the person pressed "Abrir" for, until onsolving(): it opens once for each press. */
		solving: string | null;
		onsolving: () => void;
		address: string;
	} = $props();

	const ENTRIES_SHOWN = 20;

	// ---- The form ----------------------------------------------------------------

	const layout = $derived(model.layout!);
	const form = new FormState(() => model.layout!);
	const emptyForm = () => typedFromStored(model.layout!, {});
	untrack(() => form.open(emptyForm(), null));
	let carText = $state(untrack(() => (onlyCar === null ? '' : String(onlyCar))));
	let hasLeftCar = $state(false);
	let message = $state<{ text: string; kind: 'ok' | 'wrong' }>({ text: '', kind: 'ok' });
	let carInput = $state<HTMLInputElement>();
	let fields = $state<FormFields>();
	/** The refused entry that is in the form again. */
	let replaces = $state<string | null>(null);

	const carNumber = $derived(/^\s*\d{1,6}\s*$/.test(carText) ? Number(carText) : null);
	const car = $derived(carNumber !== null && model.isPresent(carNumber) ? model.car(carNumber) : undefined);
	const carProblem = $derived.by(() => {
		if (car || !hasLeftCar) return '';
		return carText.trim() === '' ? 'Digite o número do carro.' : `O carro ${carText.trim()} não está presente nesta prova.`;
	});

	async function add(event: SubmitEvent) {
		event.preventDefault();
		if (model.hasEnded) return;
		hasLeftCar = true;
		const isFormRight = form.check();
		if (!car) {
			carInput?.focus();
			return;
		}
		if (!isFormRight) {
			message = { text: 'Falta corrigir os campos marcados.', kind: 'wrong' };
			await fields?.focusField(Object.keys(form.problems)[0]);
			return;
		}
		const save = model.newSave({ car: car.number, action: 'add', version: null, values: form.sent });
		const solved = replaces;
		// Emptied at once, for the next entry: this one is in the list and on the device.
		rows = [{ kind: 'save', save }, ...rows];
		message = { text: `Carro ${car.number}: lançamento guardado.`, kind: 'ok' };
		replaces = null;
		form.open(emptyForm(), null);
		carText = '';
		hasLeftCar = false;
		carInput?.focus();
		await outbox.add(save, solved);
	}

	// ---- The list --------------------------------------------------------------------

	type Row = { kind: 'entry'; place: EntryPlace } | { kind: 'save'; save: Save };

	const all = $derived(newestFirst(model.cars).filter((place) => onlyCar === null || place.car === onlyCar));
	let rows = $state.raw<Row[]>(untrack(newRows));

	function newRows(): Row[] {
		const unsent = model.saves.filter((save) => save.action === 'add' && (onlyCar === null || save.car === onlyCar)).reverse();
		const places = onlyCar === null ? all.slice(0, ENTRIES_SHOWN) : all;
		return [...unsent.map((save): Row => ({ kind: 'save', save })), ...places.map((place): Row => ({ kind: 'entry', place }))];
	}

	/** Each row as things are now, in the place it had. */
	const shown = $derived(
		rows.map((row) => {
			if (row.kind === 'save') {
				const save = model.saves.find((one) => one.id === row.save.id);
				const tag = save === undefined ? 'descartado' : save.status === 'attention' ? 'precisa de você' : model.isStuck(save.car) ? 'envio parado' : 'não enviado';
				return { key: row.save.id, car: row.save.car, at: hourOnDevice(row.save.createdAt), values: row.save.values, entry: null, save, tag };
			}
			const { place } = row;
			const entry = findEntry(place.entry.id, model.car(place.car)?.entries ?? []);
			const own = model.saves.find((save) => save.car === place.car && (save.action === 'correct' || save.action === 'remove'));
			const isThisOne = own !== undefined && own.entry === entry?.id;
			const tag = entry === null ? 'removido' : !isThisOne ? '' : own.status === 'attention' ? 'precisa de você' : own.action === 'correct' ? 'correção não enviada' : 'remoção não enviada';
			return { key: `${place.car}:${place.entry.id}`, car: place.car, at: dayAndHourOf(place.entry.at), values: (entry ?? place.entry).values, entry, save: isThisOne ? own : undefined, tag, isBusy: own !== undefined };
		})
	);
	const newOnes = $derived.by(() => {
		const seen = shown.filter((row) => row.entry !== null).map((row) => `${row.car}:${row.entry!.id}`);
		const newestShown = rows.find((row) => row.kind === 'entry')?.place.entry.at ?? '';
		return all.filter(({ car: number, entry }) => !seen.includes(`${number}:${entry.id}`) && (entry.at ?? '') >= newestShown).length;
	});
	const isListOld = $derived(newOnes > 0 || shown.some((row) => row.tag === 'removido'));

	function valuesText(values: Record<string, string | string[]>): string {
		return typedFields(layout)
			.map((field) => {
				const value = values[field.code] ?? '';
				return displayValue(field, Array.isArray(value) ? value.join(',') : value);
			})
			.filter((text) => text !== '')
			.join(' · ');
	}

	// ---- Correcting and removing --------------------------------------------------------

	let change = $state.raw<EntryChange | null>(null);
	/** Raised for each opening: the window starts from scratch. */
	let opened = $state(0);

	function open(next: EntryChange) {
		change = next;
		opened++;
	}

	function ask(action: EntryChange['action'], number: number, entry: ScoreEntry) {
		open({ action, car: number, entry, version: model.car(number)!.version, refused: null });
	}

	/** Shows a refused save again, with everything typed, to be decided. */
	function solve(save: Save) {
		if (save.action === 'add') {
			replaces = save.id;
			carText = String(save.car);
			form.open(typedFromSent(layout, save.values), null, emptyForm());
			const { '': whole, team, ...errors } = save.problem?.errors ?? {};
			form.refuse(errors);
			hasLeftCar = true;
			message = { text: [save.problem ? problemText({ ...save.problem, errors: {} }) : '', whole, team].filter(Boolean).join(' '), kind: 'wrong' };
			return;
		}
		if (save.action !== 'correct' && save.action !== 'remove') return;
		const { stored, conflict } = save.problem ?? {};
		const entry = stored?.entries.find((one) => one.id === (conflict ? conflict.entry : save.entry));
		if (stored && entry) return open({ action: save.action, car: save.car, entry, version: stored.version, refused: save });
		change = null;
		// Nothing left to correct: the entry is gone. What was typed can be entered anew.
		if (save.action === 'correct') {
			replaces = save.id;
			carText = String(save.car);
			form.open(typedFromSent(layout, save.values), null, emptyForm());
			message = { text: `${save.problem ? problemText(save.problem) : ''} O lançamento não existe mais. Para lançar de novo o que você digitou, toque em Lançar.`, kind: 'wrong' };
		} else {
			void outbox.discard(save.id);
			message = { text: `O lançamento do carro ${save.car} já tinha sido removido.`, kind: 'ok' };
		}
	}

	$effect(() => {
		if (solving === null) return;
		const save = model.saves.find((one) => one.id === solving);
		if (!save) return;
		untrack(() => {
			// Before anything else: this runs again whenever the waiting saves are read.
			onsolving();
			solve(save);
			// Solved or left for later, the address must not open it again.
			void goto(address, { replace: true, shallow: true });
		});
	});

	/** Ready to type, unless the person already went somewhere. */
	function focusCar() {
		if (replaces === null && change === null && document.activeElement === document.body) carInput?.focus({ preventScroll: true });
	}
	afterNavigate(focusCar);

	onMount(() => {
		focusCar();
		return outbox.onJudged(({ save, answer }) => {
			const index = rows.findIndex((row) => row.kind === 'save' && row.save.id === save.id);
			if (index === -1) return;
			const entry = answer && answer.version !== null ? addedEntry(answer.stored.entries, save.values) : undefined;
			if (entry && answer) {
				rows = rows.with(index, { kind: 'entry', place: { car: save.car, entry } });
				message = { text: `Carro ${save.car}: lançamento salvo às ${hourOf(answer.now)}.`, kind: 'ok' };
			} else if (outbox.saves.some((one) => one.id === save.id && one.status === 'attention')) {
				message = { text: `O lançamento do carro ${save.car} não foi aceito. Toque em "Resolver" na lista.`, kind: 'wrong' };
			}
		});
	});
</script>

<form class="entry-form" onsubmit={add} novalidate hidden={model.hasEnded}>
	<div class="car">
		<label for="rolling-car">Carro</label>
		<input
			id="rolling-car"
			bind:this={carInput}
			bind:value={carText}
			data-field=""
			inputmode="numeric"
			autocomplete="off"
			enterkeyhint="next"
			aria-describedby="rolling-car-note"
			aria-invalid={carProblem !== ''}
			onblur={() => (hasLeftCar = carText.trim() !== '')}
			onkeydown={(event) => {
				if (event.key !== 'Enter') return;
				event.preventDefault();
				void fields?.focusFirst();
			}}
		/>
		<p id="rolling-car-note" class:wrong={carProblem !== ''}>
			{#if car}
				<strong>{car.team}</strong><br />
				{#if car.entries.length > 0}
					<a href="{address}&carro={car.number}">{count(car.entries.length, 'lançamento', 'lançamentos')}</a>
				{:else}Nenhum lançamento ainda{/if}
			{:else}{carProblem}{/if}
		</p>
	</div>
	<FormFields bind:this={fields} state={form} />
	<p class="message {message.kind}" role="status" title={message.text}>{message.text}</p>
	<button type="submit" class="button primary">Lançar</button>
</form>

<section>
	<div class="list-title">
		<h2>{onlyCar === null ? 'Últimos lançamentos' : `Lançamentos do carro ${onlyCar}`}</h2>
		<button type="button" class="button" class:hidden={!isListOld} disabled={!isListOld} onclick={() => (rows = newRows())}>
			{newOnes > 0 ? `Mostrar ${count(newOnes, 'novo', 'novos')}` : 'Atualizar lista'}
		</button>
	</div>
	{#if onlyCar !== null}<p class="back"><a href={address}>Ver os últimos de todos os carros</a></p>{/if}
	{#if shown.length === 0}
		<p class="empty">Nenhum lançamento{newOnes > 0 ? ' na lista: toque em Mostrar' : ' ainda'}.</p>
	{:else}
		<ul>
			{#each shown as row (row.key)}
				<li class:gone={row.tag === 'removido'}>
					<span class="number">{row.car}</span>
					<span class="values" title={valuesText(row.values)}>{valuesText(row.values)}</span>
					<span class="about">{row.at}{#if row.tag !== ''}<b class:alarm={row.tag === 'precisa de você'}>{row.tag}</b>{/if}</span>
					<span class="buttons">
						{#if row.save?.status === 'attention' && !model.hasEnded}
							<button type="button" class="button" onclick={() => solve(row.save!)}>Resolver</button>
						{:else if row.entry && !row.isBusy && !model.hasEnded}
							<button type="button" class="button" aria-label="Corrigir o lançamento do carro {row.car}, {valuesText(row.values)}" onclick={() => ask('correct', row.car, row.entry!)}>Corrigir</button>
							<button type="button" class="button" aria-label="Remover o lançamento do carro {row.car}, {valuesText(row.values)}" onclick={() => ask('remove', row.car, row.entry!)}>Remover</button>
						{:else if row.save?.action === 'add' && row.save.tries === 0}
							<button type="button" class="button" onclick={() => row.save && outbox.discard(row.save.id).then(() => (rows = rows.filter((one) => one.kind !== 'save' || one.save.id !== row.key)))}>Desfazer</button>
						{/if}
					</span>
				</li>
			{/each}
		</ul>
	{/if}
</section>

{#if change}
	{#key opened}
		<EntryDialog
			{model}
			{change}
			onrefused={solve}
			onclose={(text) => {
				change = null;
				if (text) message = { text, kind: 'ok' };
			}}
		/>
	{/key}
{/if}

<style>
	.entry-form {
		max-width: 720px;
		padding: var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		background: var(--surface);
	}
	.car {
		display: grid;
		grid-template-columns: 120px 1fr;
		column-gap: var(--space-4);
		margin-bottom: var(--space-3);
	}
	.car label {
		grid-column: 1 / -1;
		margin-bottom: var(--space-1);
		font: 600 16px/20px var(--font-data);
	}
	.car input {
		width: 100%;
		height: 56px;
		padding: 0 var(--space-3);
		border: 2px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 700 34px/40px var(--font-display);
	}
	.car p {
		height: 56px;
		overflow: hidden;
		font: 500 16px/28px var(--font-data);
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	.car p.wrong {
		color: var(--danger);
		line-height: 22px;
		white-space: normal;
	}
	.message {
		height: 66px;
		overflow-y: auto;
		padding: var(--space-2) 0;
		font: 600 16px/22px var(--font-data);
	}
	.message.ok {
		color: var(--ok);
	}
	.message.wrong {
		color: var(--danger);
	}
	.entry-form > .button {
		width: 100%;
		min-height: 52px;
	}
	section {
		max-width: 720px;
		margin-top: var(--space-6);
	}
	.list-title {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		height: 48px;
	}
	h2 {
		font: 600 18px/24px var(--font-data);
	}
	.hidden {
		visibility: hidden;
	}
	a {
		color: var(--link);
	}
	.empty {
		color: var(--ink-muted);
	}
	ul {
		margin: 0;
		padding: 0;
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		background: var(--surface);
		list-style: none;
	}
	li {
		display: grid;
		grid-template-columns: 72px minmax(0, 1fr);
		column-gap: var(--space-3);
		align-items: center;
		/* The same for every row, whatever its state. */
		height: 104px;
		padding: var(--space-2) var(--space-3);
	}
	li + li {
		border-top: 1px solid var(--line);
	}
	.number {
		grid-row: 1 / span 2;
		padding: var(--space-1) 0;
		border-radius: var(--radius-plate);
		background: var(--plate);
		color: var(--on-plate);
		font: 700 26px/32px var(--font-display);
		text-align: center;
	}
	.values,
	.about {
		overflow: hidden;
		font: 600 17px/22px var(--font-data);
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.about {
		color: var(--ink-muted);
		font-weight: 500;
		font-size: 15px;
	}
	.about b {
		margin-left: var(--space-2);
		color: var(--warn);
	}
	.about .alarm {
		color: var(--danger);
	}
	.gone .values {
		text-decoration: line-through;
		opacity: 0.6;
	}
	.buttons {
		display: flex;
		grid-column: 2;
		gap: var(--space-2);
		height: 44px;
	}
	.buttons .button {
		padding: 0 var(--space-3);
	}
	@media (min-width: 600px) {
		li {
			grid-template-columns: 72px minmax(0, 1fr) auto;
			height: 64px;
		}
		.buttons {
			grid-row: 1 / span 2;
			grid-column: 3;
			align-self: center;
		}
	}
</style>
