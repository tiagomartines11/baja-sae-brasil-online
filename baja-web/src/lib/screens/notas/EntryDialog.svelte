<!--
	Correcting or removing one entry of a rolling prova.

	The same window shows a refused correction again: what the person typed is
	still in the fields, with what is stored now under each one.
-->
<script lang="ts" module>
	import type { ScoreEntry as Entry } from './scoreForm.ts';

	/** The entry somebody asked to change. */
	export interface EntryChange {
		action: 'correct' | 'remove';
		car: number;
		entry: Entry;
		/** The car's version when the entry was seen. */
		version: number;
		/** The refused save this one solves. */
		refused: import('./outbox.ts').Save | null;
	}
</script>

<script lang="ts">
	import { untrack } from 'svelte';
	import Comparison from './Comparison.svelte';
	import Dialog from './Dialog.svelte';
	import FormFields from './FormFields.svelte';
	import { FormState } from './formState.svelte.ts';
	import type { Save } from './outbox.ts';
	import { outbox } from './outbox.svelte.ts';
	import type { ProvaModel } from './prova.svelte.ts';
	import { displayValue, typedFields, typedFromSent, typedFromStored } from './scoreForm.ts';
	import { laterText, problemText, problemTitle } from './texts.ts';

	let { model, change, onclose, onrefused }: { model: ProvaModel; change: EntryChange; onclose: (message?: string) => void; onrefused: (save: Save) => void } = $props();

	/** How long to wait for the server before letting the person go on. */
	const ANSWER_WAIT_MS = 2500;

	const layout = $derived(model.layout!);
	const refused = $derived(change.refused);
	const conflict = $derived(refused?.problem?.conflict ?? null);
	const isRemoving = $derived(change.action === 'remove');
	const form = new FormState(() => model.layout!);
	untrack(() => {
		const stored = typedFromStored(layout, change.entry.values);
		if (change.refused && change.action === 'correct') {
			form.open(typedFromSent(layout, change.refused.values), change.version, stored);
			form.storedNow = change.entry.values;
			form.refuse(change.refused.problem?.errors ?? {});
		} else form.open(stored, change.version);
	});
	let fields = $state<FormFields>();
	let isSaving = $state(false);
	let message = $state('');

	const title = $derived(isRemoving ? `Remover o lançamento do carro ${change.car}?` : `Corrigir o lançamento do carro ${change.car}`);

	async function save(event: SubmitEvent) {
		event.preventDefault();
		if (isSaving) return;
		if (!isRemoving && !form.check()) {
			message = 'Falta corrigir os campos marcados.';
			await fields?.focusField(Object.keys(form.problems)[0]);
			return;
		}
		if (!isRemoving && !form.isChanged && !refused) return onclose();
		isSaving = true;
		const { car, entry, version, action } = change;
		const save = model.newSave({ car, action, version, entry: entry.id, values: isRemoving ? {} : form.sent });
		const answer = outbox.judged(save.id, ANSWER_WAIT_MS);
		await outbox.add(save, refused?.id ?? null);
		const judged = await answer;
		const kept = outbox.saves.find((one) => one.id === save.id && one.status === 'attention');
		if (kept) return onrefused(kept);
		const done = isRemoving ? 'removido' : 'corrigido';
		onclose(judged ? `Lançamento do carro ${car} ${done}.` : `Carro ${car}: guardado neste aparelho, lançamento ainda não ${done}. ${laterText(outbox.isConnected)}`);
	}

	async function keepStored() {
		if (refused) await outbox.discard(refused.id);
		onclose();
	}
</script>

<Dialog isOpen {title} onclose={() => onclose()}>
	{#if refused}
		<p class="problem"><strong>{problemTitle(refused.problem!)}.</strong> {problemText(refused.problem!)}</p>
		{#if conflict && !isRemoving}<Comparison {conflict} fields={layout.fields} />{/if}
	{/if}
	<form onsubmit={save} novalidate>
		{#if isRemoving}
			<dl>
				{#each typedFields(layout) as field (field.code)}
					<div><dt>{field.name}</dt><dd>{displayValue(field, change.entry.values[field.code]) || 'vazio'}</dd></div>
				{/each}
			</dl>
		{:else}
			<div class="form"><FormFields bind:this={fields} state={form} /></div>
		{/if}
		<p class="message" role="status">{message}</p>
		<div class="buttons">
			<button type="submit" class="button primary" class:danger={isRemoving} disabled={isSaving || model.hasEnded}>{isRemoving ? 'Remover' : 'Salvar correção'}</button>
			{#if refused}
				<button type="button" class="button" disabled={isSaving} onclick={keepStored}>Deixar como está gravado</button>
			{/if}
			<button type="button" class="button quiet" disabled={isSaving} onclick={() => onclose()}>Voltar</button>
		</div>
	</form>
</Dialog>

<style>
	.form {
		margin-top: var(--space-4);
	}
	.problem {
		padding: var(--space-3);
		border-radius: var(--radius-control);
		background: var(--warn-soft);
	}
	dl {
		margin: var(--space-3) 0 0;
	}
	dl div {
		display: flex;
		justify-content: space-between;
		gap: var(--space-4);
		padding: var(--space-2) 0;
		border-bottom: 1px solid var(--line);
		font: 600 18px/24px var(--font-data);
	}
	dt {
		color: var(--ink-muted);
	}
	dd {
		margin: 0;
		overflow-wrap: anywhere;
		text-align: right;
	}
	.message {
		min-height: 24px;
		color: var(--danger);
	}
	.buttons {
		display: grid;
		gap: var(--space-2);
	}
	.danger {
		border-color: var(--danger);
		background: var(--danger);
		color: var(--bg);
	}
</style>
