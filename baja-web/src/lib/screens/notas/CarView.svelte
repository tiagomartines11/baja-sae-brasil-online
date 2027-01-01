<!--
	The form of one car, in a normal prova or for the typed fields of a lap
	counting one.

	It opens with the last thing this person saved, sent or not, or with what
	they had typed and not saved. The version of the car goes with the form: if
	anybody else saved the car since, the server refuses, and the person sees
	both values here before anything is replaced.
-->
<script lang="ts">
	import { onMount, untrack } from 'svelte';
	import { afterNavigate, goto } from '$app/navigation';
	import Comparison from './Comparison.svelte';
	import Dialog from './Dialog.svelte';
	import FormFields from './FormFields.svelte';
	import { FormState } from './formState.svelte.ts';
	import type { Save } from './outbox.ts';
	import { outbox } from './outbox.svelte.ts';
	import type { ProvaModel } from './prova.svelte.ts';
	import { typedFromSent, typedFromStored } from './scoreForm.ts';
	import { hourOf, laterText, problemText, problemTitle } from './texts.ts';

	let {
		model,
		number,
		solving,
		onsolving,
		address,
		news,
		onnews
	}: {
		model: ProvaModel;
		number: number;
		/** The refused save the person pressed "Abrir" for, until onsolving(): it opens once for each press. */
		solving: string | null;
		onsolving: () => void;
		address: string;
		/** What happened to the car before this one. */
		news: string;
		onnews: (text: string) => void;
	} = $props();

	/** How long to wait for the server before letting the judge go on. */
	const ANSWER_WAIT_MS = 2500;

	const car = $derived(model.car(number));
	const pending = $derived(model.pending(number));
	const place = $derived({ user: model.user, evt: model.evt, p: model.p, car: number });
	const form = new FormState(() => model.layout!);
	let fields = $state<FormFields>();
	let isSaving = $state(false);
	let isClearing = $state(false);
	let problemSave = $state.raw<Save | null>(null);
	let message = $state<{ text: string; kind: 'ok' | 'info' | 'wrong' }>(untrack(() => ({ text: news, kind: 'ok' })));

	const position = $derived(model.layout!.numbers.indexOf(number));
	const neighbour = (step: 1 | -1) => {
		for (let at = position + step; at >= 0 && at < model.layout!.numbers.length; at += step) {
			if (model.isPresent(model.layout!.numbers[at])) return model.layout!.numbers[at];
		}
		return null;
	};
	const before = $derived(neighbour(-1));
	const after = $derived(neighbour(1));

	const stored = () => typedFromStored(model.layout!, car?.values ?? {});

	// ---- What the form opens with ---------------------------------------------------

	untrack(() => {
		const draft = model.drafts[number];
		if (pending?.status === 'attention') takeUp(pending);
		else if (pending) openPending(pending);
		else form.open(stored(), car?.version ?? 0);
		if (draft) {
			form.typed = { ...draft.typed };
			// The version stays the one the typing began with, so that a
			// save made by somebody else meanwhile is noticed.
			if (!pending) form.rebase(draft.shown, draft.version);
			if (message.text === '') message = { text: 'Você tinha digitado isto e não salvou.', kind: 'info' };
		}
	});

	function openPending(save: Save) {
		form.open(save.action === 'clear' ? typedFromStored(model.layout!, {}) : typedFromSent(model.layout!, save.values), save.version);
	}

	/** A refused save comes back to the form with everything typed, to be decided. */
	function takeUp(save: Save) {
		const { stored: now, errors = {} } = save.problem ?? {};
		const typed = save.action === 'clear' ? {} : save.values;
		form.open(typedFromSent(model.layout!, typed), now?.version ?? save.version, typedFromStored(model.layout!, now?.values ?? {}));
		form.storedNow = save.problem?.conflict ? (now?.values ?? {}) : null;
		form.refuse(errors);
		problemSave = save;
	}

	// ---- What happens meanwhile --------------------------------------------------------

	$effect(() => {
		const now = car;
		if (pending || !now) return; // the answer to the person's own save decides
		untrack(() => {
			if (now.version === form.version && form.storedNow === null) return;
			if (!form.isChanged) form.open(stored(), now.version);
			else if (outbox.ownVersion(place) === now.version) form.rebase(stored(), now.version);
			else if (now.version !== form.version) {
				form.storedNow = now.values;
				message = { text: 'Outra pessoa salvou este carro enquanto você digitava. Compare com o que está gravado.', kind: 'info' };
			}
		});
	});

	// Refused after the page stopped waiting for the answer. A window that opens
	// over somebody typing would be a nuisance: the page only says it.
	$effect(() => {
		if (pending?.status !== 'attention') return;
		untrack(() => {
			if (problemSave === null && !isSaving) message = { text: 'Esta nota não foi aceita. Toque em "precisa de você", no alto, e em Abrir.', kind: 'wrong' };
		});
	});

	// "Abrir" in the list of the status bar, also when this car is already open.
	$effect(() => {
		if (solving === null) return;
		const save = pending;
		untrack(() => {
			const isThisOne = save?.id === solving && save.status === 'attention';
			// Before anything else: this runs again whenever the waiting saves are read.
			onsolving();
			if (isThisOne) takeUp(save);
			void goto(`${address}&carro=${number}`, { replace: true, shallow: true });
		});
	});

	$effect(() => {
		const typed = { ...form.typed };
		untrack(() => {
			if (form.isChanged && problemSave === null) model.keepDraft(number, typed, form.shown, form.version ?? 0);
			else if (!form.isChanged) model.dropDraft(number);
		});
	});

	/** Ready to type, unless the person already went somewhere. */
	function focusForm() {
		if (document.activeElement === document.body) void fields?.focusFirst();
	}
	onMount(focusForm);
	afterNavigate(focusForm); // opening a page takes the keyboard away from it

	// ---- Saving --------------------------------------------------------------------------

	async function save(goOn: boolean) {
		if (isSaving || !car || model.hasEnded) return;
		if (!form.check()) {
			message = { text: form.problems[''] ?? 'Nada foi salvo: falta corrigir os campos marcados.', kind: 'wrong' };
			await fields?.focusField(Object.keys(form.problems).find((code) => code !== ''));
			return;
		}
		if (!form.isChanged && (pending?.status === 'waiting' || (!pending && car.exists))) {
			if (goOn) return leave('');
			message = { text: pending ? `Já está guardada neste aparelho. ${laterText(outbox.isConnected)}` : 'Nada mudou desde a última vez que foi salva.', kind: 'info' };
			return;
		}
		await send(model.newSave({ car: number, action: 'save', version: form.version, values: form.sent }), goOn);
	}

	async function clear() {
		isClearing = false;
		if (isSaving || model.hasEnded) return;
		await send(model.newSave({ car: number, action: 'clear', version: form.version, values: form.sent }), false);
	}

	async function send(save: Save, goOn: boolean) {
		isSaving = true;
		const isClear = save.action === 'clear';
		message = { text: 'Salvando…', kind: 'info' };
		const answer = outbox.judged(save.id, ANSWER_WAIT_MS);
		await outbox.add(save);
		// It is on the device: whatever happens now, it is not lost.
		model.dropDraft(number);
		if (isClear) form.typed = typedFromStored(model.layout!, {});
		form.rebase({ ...form.typed }, save.version ?? 0);
		form.settle();
		const judged = await answer;
		isSaving = false;

		const refused = outbox.saves.find((one) => one.id === save.id && one.status === 'attention');
		if (refused) {
			message = { text: `${problemTitle(refused.problem!)}. Nada foi salvo.`, kind: 'wrong' };
			takeUp(refused);
			return;
		}
		const what = isClear ? 'nota apagada' : 'nota salva';
		const text = judged?.answer
			? `Carro ${number}: ${what} às ${hourOf(judged.answer.now)}.`
			: `Carro ${number}: guardada neste aparelho. ${laterText(outbox.isConnected)}`;
		if (goOn) leave(text);
		else message = { text, kind: judged ? 'ok' : 'info' };
	}

	function leave(text: string) {
		onnews(text || `Carro ${number}: nada mudou.`);
		void goto(after === null ? address : `${address}&carro=${after}`);
	}

	async function keepStored() {
		if (problemSave) await outbox.discard(problemSave.id);
		problemSave = null;
		model.dropDraft(number);
		form.open(stored(), car?.version ?? 0);
		message = { text: 'Ficou o que estava gravado.', kind: 'ok' };
	}

	async function tryAgain() {
		if (problemSave) await outbox.tryAgain(problemSave.id);
		problemSave = null;
	}
</script>

<nav aria-label="Carros">
	<a class="button" href={address}>Todos os carros</a>
	<span class="neighbours">
		{#if before !== null}<a class="button" href="{address}&carro={before}" aria-label="Carro anterior: {before}">‹ {before}</a>{:else}<span></span>{/if}
		{#if after !== null}<a class="button" href="{address}&carro={after}" aria-label="Próximo carro: {after}">{after} ›</a>{:else}<span></span>{/if}
	</span>
</nav>

{#if !car}
	<p>O carro {number} não está presente nesta prova.</p>
{:else}
	<header>
		<h2><span class="visually-hidden">Carro </span>{number}</h2>
		<div class="who">
			<strong>{car.team}</strong>
			<span>{car.school}</span>
		</div>
	</header>

	<form
		novalidate
		onsubmit={(event) => {
			event.preventDefault();
			void save(event.submitter?.dataset.goOn !== undefined);
		}}
	>
		<!-- What is there can be read; the buttons come back if the event is reopened. -->
		<fieldset disabled={model.hasEnded}><FormFields bind:this={fields} state={form} counted={car.values} /></fieldset>
		<div class="bar">
			<p class={message.kind} role="status" title={message.text}>{message.text}</p>
			{#if !model.hasEnded}
				<div class="buttons">
					<button type="button" class="button quiet" disabled={isSaving || (!car.exists && !pending)} onclick={() => (isClearing = true)}>Limpar</button>
					<button type="submit" class="button" disabled={isSaving}>Salvar</button>
					<button type="submit" class="button primary" data-go-on disabled={isSaving}>Salvar e avançar</button>
				</div>
			{/if}
		</div>
	</form>

	<Dialog isOpen={isClearing} title="Limpar a nota do carro {number}?" onclose={() => (isClearing = false)}>
		<p><strong>Carro {number}, {car.team}.</strong> Tudo o que foi digitado nesta prova para este carro será apagado.</p>
		<div class="actions">
			<button type="button" class="button" onclick={clear}>Limpar o carro {number}</button>
			<button type="button" class="button quiet" onclick={() => (isClearing = false)}>Voltar</button>
		</div>
	</Dialog>

	<Dialog isOpen={problemSave !== null} title={problemSave ? `Carro ${number}: ${problemTitle(problemSave.problem!)}` : ''} onclose={() => (problemSave = null)}>
		{#if problemSave}
			{@const { problem, action, summary } = problemSave}
			<p>{problemText(problem!)}</p>
			{#if problem?.conflict}
				<Comparison conflict={problem.conflict} fields={model.layout!.fields} />
				{#if action === 'clear'}<p>Você tinha pedido para limpar a nota.</p>{/if}
			{:else if summary.length > 0}
				<p class="typed"><strong>Você digitou:</strong> {summary.map(({ name, value }) => `${name}: ${value}`).join(' · ')}</p>
			{/if}
			<div class="actions">
				{#if problem?.reason === 'refused'}<button type="button" class="button" onclick={tryAgain}>Tentar de novo</button>{/if}
				<button
					type="button"
					class="button"
					onclick={() => {
						if (problem?.reason === 'form_changed') model.adopt();
						problemSave = null;
						message = { text: 'O que você digitou está no formulário. Só troca o que está gravado se você salvar de novo.', kind: 'info' };
					}}>Voltar ao formulário com o que eu digitei</button
				>
				<button type="button" class="button" onclick={keepStored}>Deixar como está gravado</button>
			</div>
		{/if}
	</Dialog>
{/if}

<style>
	fieldset {
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
	nav,
	.neighbours {
		display: flex;
		gap: var(--space-2);
	}
	nav {
		justify-content: space-between;
	}
	.neighbours > * {
		width: 76px;
		white-space: nowrap;
	}
	header {
		display: grid;
		grid-template-columns: auto minmax(0, 1fr);
		gap: var(--space-4);
		align-items: center;
		margin: var(--space-4) 0;
	}
	h2 {
		min-width: 104px;
		padding: var(--space-1) var(--space-3);
		border-radius: var(--radius-plate);
		background: var(--plate);
		color: var(--on-plate);
		font: 700 64px/72px var(--font-display);
		text-align: center;
	}
	.who strong,
	.who span {
		display: block;
		overflow-wrap: anywhere;
	}
	.who strong {
		font: 600 20px/24px var(--font-data);
	}
	.who span {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
	}
	.bar {
		position: sticky;
		bottom: 0;
		z-index: 5;
		margin: var(--space-3) calc(-1 * var(--space-4)) 0;
		padding: var(--space-2) var(--space-4) var(--space-3);
		padding-bottom: max(var(--space-3), env(safe-area-inset-bottom));
		border-top: 1px solid var(--line);
		background: var(--bg);
	}
	.bar p {
		/* Two lines, always. */
		height: 40px;
		overflow: hidden;
		font: 600 15px/20px var(--font-data);
	}
	.ok {
		color: var(--ok);
	}
	.info {
		color: var(--ink-muted);
	}
	.wrong {
		color: var(--danger);
	}
	.buttons {
		display: grid;
		grid-template-columns: auto auto 1fr;
		gap: var(--space-2);
		margin-top: var(--space-1);
	}
	.buttons .button {
		min-height: 52px;
		padding: 0 var(--space-3);
	}
	.typed {
		margin-top: var(--space-3);
	}
	@media (min-width: 600px) {
		.bar {
			margin-right: 0;
			margin-left: 0;
			padding-right: 0;
			padding-left: 0;
		}
		.buttons {
			max-width: 560px;
		}
	}
</style>
