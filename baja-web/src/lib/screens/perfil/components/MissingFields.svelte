<!-- The fields of MissingData, one block for each subject. Whoever uses it has the <form> and the button. -->
<script lang="ts">
	import AnswerList from '#lib/screens/voluntarios/components/AnswerList.svelte';
	import { CARD_TEXTS, cardRows, type Profile } from '../cards.ts';
	import type { MissingData } from '../missingData.svelte.ts';
	import CardFields from './CardFields.svelte';
	import NewerVersion from './NewerVersion.svelte';

	let { asked, privacy }: { asked: MissingData; privacy: Profile['privacy'] } = $props();
</script>

{#each asked.groups as group (group.code)}
	{@const { draft, code } = group}
	<section aria-labelledby="missing-{code}" data-card={code}>
		<h2 id="missing-{code}">{CARD_TEXTS[code].title}</h2>
		{#if group.question !== null}
			<AnswerList rows={cardRows(draft.card)} />
			<fieldset class="question">
				<legend>{group.question}</legend>
				<div class="choices">
					{#each [{ isSame: true, label: 'Continua igual' }, { isSame: false, label: 'Mudou' }] as { isSame, label } (label)}
						<label class="choice">
							<input type="radio" name="same-{code}" aria-describedby="same-{code}-message" checked={group.isSame === isSame} onchange={() => group.answer(isSame)} />
							{label}
						</label>
					{/each}
				</div>
				<p id="same-{code}-message" class="message" role="status">{group.questionError}</p>
			</fieldset>
		{/if}
		{#if group.isOpen}<CardFields {draft} {privacy} only={group.only} />{/if}
		<NewerVersion {draft} mineLabel="Usar o que escrevi aqui" onmine={() => draft.keepMine()} onnewer={() => draft.takeNewer()} />
	</section>
{/each}

<style>
	section {
		margin-top: var(--space-6);
	}
	h2 {
		margin-bottom: var(--space-2);
		font: 700 22px/28px var(--font-display);
	}
	.question {
		min-width: 0;
		margin: var(--space-3) 0 0;
		padding: 0;
		border: 0;
	}
	legend {
		padding: 0;
		font: 600 16px/24px var(--font-data);
	}
	.choices {
		display: grid;
		grid-template-columns: repeat(2, minmax(0, 1fr));
		gap: var(--space-2);
		margin-top: var(--space-2);
	}
	.message {
		min-height: 28px;
		padding-top: var(--space-1);
		color: var(--danger);
		font-size: 15px;
		font-weight: 600;
		line-height: 20px;
	}
</style>
