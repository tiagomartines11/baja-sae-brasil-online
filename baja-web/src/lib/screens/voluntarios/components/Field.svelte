<!--
	One question of a form, whatever its type.

	The error is read once, when the field appears: after "Enviar" the page
	goes to the section with the first one, so the field is new. While somebody
	is answering, nothing appears next to what they touch. Once they answer, the
	error goes, and its room stays.
-->
<script lang="ts">
	import { untrack } from 'svelte';
	import { daysOf, type Question } from '../answers.ts';
	import type { DayPlan } from '../availability.ts';
	import { dayLabel } from '../dates.ts';
	import type { FormDraft } from '../formDraft.svelte.ts';
	import AgreementText from './AgreementText.svelte';
	import AvailabilityField from './AvailabilityField.svelte';
	import OrderField from './OrderField.svelte';

	let { question, draft }: { question: Question; draft: FormDraft } = $props();

	const id = $derived(`q-${question.code}`);
	const field = $derived(draft.states[question.code]);
	const error = untrack(() => draft.errors[question.code]);
	const isWrong = $derived(error !== undefined && question.code in draft.errors);
	const describedBy = $derived(`${id}-help ${id}-error`);

	// An answer we have but do not show: the CPF, or a sensitive one.
	const wasKept = untrack(() => field.keepsSaved);
	let isReplacing = $state(untrack(() => !field.keepsSaved && field.value !== ''));
	const isOnFile = $derived(field.keepsSaved || (question.is_cpf && draft.cpf !== null && !isReplacing));

	/** One <input> with a <label>, or a group of them with a <legend>. */
	const isSingle = $derived(['texto_curto', 'texto_longo', 'numero', 'data'].includes(question.type) && !isOnFile);
	const chosen = $derived(field.value as string[]);
	const maxOptions = $derived(typeof question.max === 'number' ? question.max : Infinity);

	function toggle(code: string, isOn: boolean) {
		// In the order of the list, not the order of the touches.
		const all = question.type === 'dias' ? daysOf(question) : (question.options ?? []).map((option) => option.code);
		draft.set(question, all.filter((other) => (other === code ? isOn : chosen.includes(other))));
	}
	function replace() {
		isReplacing = true;
		if (field.keepsSaved) draft.keepSaved(question, false);
	}
	function keepAgain() {
		isReplacing = false;
		draft.set(question, question.type === 'varias' || question.type === 'ordem' ? [] : '');
		if (wasKept) draft.keepSaved(question, true);
	}
</script>

{#snippet title()}
	{question.text}
	{#if !question.required && question.type !== 'aceite'}<span class="optional">(opcional)</span>{/if}
{/snippet}

{#snippet help()}
	<p id="{id}-help" class="help">
		{question.help ?? ''}
		{#if (question.type === 'varias' || question.type === 'ordem') && maxOptions !== Infinity}Escolha até {maxOptions}.{/if}
	</p>
{/snippet}

{#snippet answer()}
	{#if isOnFile}
		<div class="on-file">
			<span>{question.is_cpf && draft.cpf !== null ? `Já informado: ${draft.cpf}` : 'Já informado. Por segurança, a resposta não aparece aqui.'}</span>
			<button type="button" class="as-link" onclick={replace}>Trocar</button>
		</div>
	{:else if question.type === 'texto_longo'}
		<textarea
			{id}
			class="input"
			rows="4"
			maxlength={Number(question.max)}
			aria-describedby={describedBy}
			aria-invalid={isWrong}
			value={field.value as string}
			oninput={(event) => draft.set(question, event.currentTarget.value)}
		></textarea>
	{:else if question.type === 'texto_curto' || question.type === 'numero'}
		<input
			{id}
			class="input"
			type="text"
			inputmode={question.is_cpf ? 'numeric' : question.type === 'numero' ? 'decimal' : undefined}
			autocomplete="off"
			maxlength={question.type === 'numero' ? 12 : Number(question.max)}
			aria-describedby={describedBy}
			aria-invalid={isWrong}
			value={field.value as string}
			oninput={(event) => draft.set(question, event.currentTarget.value)}
		/>
	{:else if question.type === 'data'}
		<input
			{id}
			class="input"
			type="date"
			min={question.min}
			max={question.max}
			aria-describedby={describedBy}
			aria-invalid={isWrong}
			value={field.value as string}
			oninput={(event) => draft.set(question, event.currentTarget.value)}
		/>
	{:else if question.type === 'escolha' || question.type === 'sim_nao'}
		{@const options =
			question.type === 'sim_nao'
				? [
						{ value: true, label: 'Sim' },
						{ value: false, label: 'Não' }
					]
				: (question.options ?? []).map(({ code, label }) => ({ value: code, label }))}
		<div class="choices" class:side-by-side={question.type === 'sim_nao'}>
			{#each options as option (option.value)}
				<label class="choice">
					<input type="radio" name={id} aria-describedby={describedBy} checked={field.value === option.value} onchange={() => draft.set(question, option.value)} />
					{option.label}
				</label>
			{/each}
		</div>
		{#if !question.required}
			<button
				type="button"
				class="as-link"
				class:unused={field.value === '' || field.value === null}
				onclick={() => draft.set(question, question.type === 'sim_nao' ? null : '')}>Limpar</button
			>
		{/if}
	{:else if question.type === 'varias' || question.type === 'dias'}
		{@const options = question.type === 'dias' ? daysOf(question).map((day) => ({ code: day, label: dayLabel(day) })) : (question.options ?? [])}
		<div class="choices">
			{#each options as option (option.code)}
				{@const isOn = chosen.includes(option.code)}
				<label class="choice">
					<input
						type="checkbox"
						aria-describedby={describedBy}
						checked={isOn}
						disabled={!isOn && chosen.length >= maxOptions}
						onchange={(event) => toggle(option.code, event.currentTarget.checked)}
					/>
					{option.label}
				</label>
			{/each}
		</div>
	{:else if question.type === 'ordem'}
		<OrderField
			options={question.options ?? []}
			value={chosen}
			max={Math.min(maxOptions, question.options?.length ?? 0)}
			{describedBy}
			onchange={(value) => draft.set(question, value)}
		/>
	{:else if question.type === 'disponibilidade'}
		<AvailabilityField {id} days={daysOf(question)} value={field.value as DayPlan[]} onchange={(value) => draft.set(question, value)} />
	{:else if question.type === 'aceite'}
		{#if question.agreement}<AgreementText agreement={question.agreement} />{/if}
		<label class="choice agree">
			<input type="checkbox" aria-describedby={describedBy} checked={field.value === true} onchange={(event) => draft.set(question, event.currentTarget.checked)} />
			{question.text}
		</label>
	{/if}

	{#if isReplacing && (wasKept || (question.is_cpf && draft.cpf !== null))}
		<button type="button" class="as-link" onclick={keepAgain}>Manter o que já informei</button>
	{/if}
	{#if question.sensitive && !field.keepsSaved}
		{#if question.agreement}<div class="consent"><AgreementText agreement={question.agreement} /></div>{/if}
		<label class="choice agree">
			<input type="checkbox" checked={field.consent} onchange={(event) => draft.setConsent(question, event.currentTarget.checked)} />
			Concordo com este uso da minha resposta
		</label>
	{/if}
	{#if error !== undefined}
		<p id="{id}-error" class="error" class:unused={!isWrong}>{error}</p>
	{/if}
{/snippet}

<!-- data-question: where the page goes for the first error. -->
{#if isSingle}
	<div class="question" class:had-error={error !== undefined} class:wrong={isWrong} data-question={question.code}>
		<label class="title" for={id}>{@render title()}</label>
		{@render help()}
		{@render answer()}
	</div>
{:else}
	<fieldset class="question" class:had-error={error !== undefined} class:wrong={isWrong} data-question={question.code}>
		<legend class="title" class:visually-hidden={question.type === 'aceite'}>{@render title()}</legend>
		{@render help()}
		{@render answer()}
	</fieldset>
{/if}

<style>
	.question {
		min-width: 0;
		margin: 0 0 var(--space-6);
		padding: 0;
		border: 0;
		/* The bar with "Continuar" covers the foot of the window. */
		scroll-margin: var(--space-4) 0 140px;
	}
	.title {
		display: block;
		padding: 0;
		font: 600 18px/24px var(--font-data);
	}
	.optional {
		color: var(--ink-muted);
		font-weight: 500;
	}
	.help {
		margin-bottom: var(--space-2);
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.choices {
		display: grid;
		gap: var(--space-2);
	}
	.side-by-side {
		grid-template-columns: 1fr 1fr;
	}
	.choice:has(:disabled) {
		color: var(--ink-faint);
		cursor: default;
	}
	.agree,
	.consent {
		margin-top: var(--space-2);
	}
	.on-file {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		min-height: var(--size-touch);
		padding: 0 var(--space-3);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	/* The room of the line stays when the line goes. */
	.had-error {
		padding-left: var(--space-3);
		border-left: 3px solid transparent;
	}
	.wrong {
		border-color: var(--danger);
	}
	.error {
		margin-top: var(--space-2);
		color: var(--danger);
		font-weight: 600;
	}
	.unused {
		visibility: hidden;
	}
</style>
