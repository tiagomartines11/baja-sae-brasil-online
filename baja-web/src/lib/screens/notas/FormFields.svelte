<!--
	The fields of a prova, for a whole score or for one entry of a rolling
	prova. A repeated group shows one repetition at a time, chosen with numbered
	buttons, so that a prova with ten attempts still fits on a phone.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import FieldInput from './FieldInput.svelte';
	import type { FormState } from './formState.svelte.ts';
	import { displayValue, formParts, lockedFields, repetitionStates, type RepetitionState, type ScoreField } from './scoreForm.ts';

	let {
		state: form,
		counted = {}
	}: {
		state: FormState;
		/** The values of the fields the lap counting writes. */
		counted?: Record<string, string>;
	} = $props();

	let box = $state<HTMLElement>();
	const parts = $derived(formParts(form.form()));
	const sent = $derived(form.sent);
	const locked = $derived(lockedFields(form.form(), sent));

	/** Repeated group to the repetition shown, counted from 1. Until chosen: the first not complete. */
	let shownRepetition = $state<Record<number, number>>({});
	function repetitionShown(group: number, states: RepetitionState[]): number {
		return shownRepetition[group] ?? openingRepetition(states);
	}
	function openingRepetition(states: RepetitionState[]): number {
		const next = states.findIndex((state) => state !== 'complete');
		return next === -1 ? states.length : next + 1;
	}
	// Decided once: a repetition that becomes complete while the judge types
	// must not make the form jump to the next.
	$effect.pre(() => {
		for (const part of parts) if (part.kind === 'group') shownRepetition[part.group] ??= openingRepetition(repetitionStates(form.form(), sent, part.group));
	});

	const STATE_NAMES: Record<RepetitionState, string> = { complete: 'completa', partial: 'incompleta', empty: 'vazia', locked: 'complete a anterior primeiro' };

	function storedNow(field: ScoreField): string | undefined {
		if (form.storedNow === null || field.counted) return undefined;
		const now = form.storedNow[field.code] ?? '';
		const typed = sent[field.code] ?? '';
		if (now === (Array.isArray(typed) ? typed.join(',') : typed)) return undefined;
		return now === '' ? 'Gravado agora: vazio' : `Gravado agora: ${displayValue(field, now)}`;
	}

	/** Puts the keyboard in a field, showing its repetition first. */
	export async function focusField(code: string | undefined): Promise<void> {
		const place = form.form().fields.find((field) => field.code === code)?.repetition;
		if (place) shownRepetition[place.group] = place.number;
		await tick();
		box?.querySelector<HTMLElement>(`[data-field="${CSS.escape(code ?? '')}"]`)?.focus();
	}

	/** The first field that can be filled in. */
	export async function focusFirst(): Promise<void> {
		await tick();
		box?.querySelector<HTMLElement>('[data-field]:not(:disabled)')?.focus({ preventScroll: true });
	}

	/** "Enter" goes to the next field, as a keypad's "next" key promises. Never saves by itself. */
	function goToNext(event: KeyboardEvent) {
		if (event.key !== 'Enter' || !(event.target instanceof HTMLInputElement) || event.target.type === 'checkbox') return;
		event.preventDefault();
		const all = [...(event.target.closest('form') ?? box!).querySelectorAll<HTMLElement>('[data-field]:not(:disabled), button.primary:not(:disabled)')];
		all[all.indexOf(event.target) + 1]?.focus();
	}
</script>

{#snippet input(field: ScoreField)}
	{#if field.counted}
		<FieldInput {field} value={counted[field.code] ?? ''} onleave={() => {}} />
	{:else}
		<FieldInput
			{field}
			bind:value={() => form.typed[field.code] ?? '', (value) => (form.typed[field.code] = value)}
			problem={form.problems[field.code]}
			locked={locked[field.code]}
			stored={storedNow(field)}
			onleave={() => form.leave(field.code)}
		/>
	{/if}
{/snippet}

<!-- The keys are pressed in the fields inside; the box only listens. -->
<!-- svelte-ignore a11y_no_static_element_interactions -->
<div class="fields" bind:this={box} onkeydown={goToNext}>
	{#each parts as part (part.kind === 'field' ? part.field.code : `group ${part.group}`)}
		{#if part.kind === 'field'}
			{@render input(part.field)}
		{:else}
			{@const states = repetitionStates(form.form(), sent, part.group)}
			{@const shown = repetitionShown(part.group, states)}
			<section class="group">
				<h3>{part.repetitions[shown - 1][0]?.repetition?.title}</h3>
				<div class="numbers">
					{#each states as state, index (index)}
						{@const title = part.repetitions[index][0]?.repetition?.title}
						{@const isWrong = part.repetitions[index].some((field) => form.problems[field.code] !== undefined)}
						<button
							type="button"
							class="number {state}"
							class:wrong={isWrong}
							aria-pressed={shown === index + 1}
							aria-label="{title}: {isWrong ? 'com problema' : STATE_NAMES[state]}"
							onclick={() => (shownRepetition[part.group] = index + 1)}
						>
							{index + 1}<span class="mark" aria-hidden="true">{isWrong ? '!' : state === 'complete' ? '✓' : state === 'partial' ? '…' : ''}</span>
						</button>
					{/each}
				</div>
				{#key shown}
					<div class="fields">
						{#each part.repetitions[shown - 1] as field (field.code)}{@render input(field)}{/each}
					</div>
				{/key}
			</section>
		{/if}
	{/each}
</div>

<style>
	.fields {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(min(240px, 100%), 1fr));
		gap: var(--space-2) var(--space-4);
		align-items: start;
	}
	.group {
		grid-column: 1 / -1;
		padding: var(--space-3) var(--space-4) 0;
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
	}
	h3 {
		margin: 0 0 var(--space-2);
		font: 600 18px/24px var(--font-data);
	}
	.numbers {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-bottom: var(--space-3);
	}
	.number {
		position: relative;
		width: 52px;
		height: 44px;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink);
		font: 600 18px/24px var(--font-data);
		cursor: pointer;
	}
	.number.locked {
		border-style: dashed;
		color: var(--ink-faint);
	}
	.number[aria-pressed='true'] {
		border-color: var(--action);
		box-shadow: inset 0 0 0 1px var(--action);
	}
	.number.wrong {
		color: var(--danger);
	}
	.mark {
		position: absolute;
		top: 1px;
		right: 5px;
		color: var(--ok);
		font-size: 13px;
		line-height: 16px;
	}
	.partial .mark {
		color: var(--warn);
	}
	.wrong .mark {
		color: var(--danger);
	}
</style>
