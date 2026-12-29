<!-- The text about the use of one or more sensitive answers, and the box to agree. Its room for a message is always there. -->
<script lang="ts">
	import { lacksConsent, sharesConsent, type Question } from '../answers.ts';
	import type { FormDraft } from '../formDraft.svelte.ts';
	import AgreementText from './AgreementText.svelte';

	let { questions, draft }: { /** The ones on the screen that it is for. */ questions: Question[]; draft: FormDraft } = $props();

	const last = $derived(questions[questions.length - 1]);
	const id = $derived(`consent-${last.code}`);
	const asked = $derived(questions.filter(({ code }) => !draft.states[code].keepsSaved));
	const error = $derived(asked.filter((question) => lacksConsent(question, draft.states[question.code])).map(({ code }) => draft.errors[code]).find(Boolean) ?? '');
	/** Of the form, and not of the screen: the words do not change while they answer. */
	const isAboutMany = $derived(sharesConsent(draft.form, last).length > 1);
</script>

<!-- data-wrong: where the page goes for the first error. -->
<div class="consent" data-wrong={error !== ''} data-consent={last.code}>
	{#if last.agreement}<AgreementText agreement={last.agreement} />{/if}
	<label class="choice agree">
		<input type="checkbox" aria-describedby="{id}-error" checked={asked.every(({ code }) => draft.states[code].consent)} onchange={(event) => draft.setConsent(last, event.currentTarget.checked)} />
		Concordo com este uso {isAboutMany ? 'das minhas respostas' : 'da minha resposta'}
	</label>
	<p id="{id}-error" class="error" role="status">{error}</p>
</div>

<style>
	.consent {
		scroll-margin: var(--space-4);
	}
	.agree {
		margin-top: var(--space-2);
	}
	.error {
		/* Two lines, whatever it holds. */
		min-height: 48px;
		padding-top: var(--space-1);
		color: var(--danger);
		font-size: 15px;
		font-weight: 600;
		line-height: 20px;
	}
</style>
