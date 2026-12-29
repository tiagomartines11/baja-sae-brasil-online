<!-- The questions of a section, in order, with the consent of the sensitive ones after the last that shares it. -->
<script lang="ts">
	import { consentsAfter, type Question } from '../answers.ts';
	import type { FormDraft } from '../formDraft.svelte.ts';
	import Consent from './Consent.svelte';
	import Field from './Field.svelte';

	let { questions, draft }: { questions: Question[]; draft: FormDraft } = $props();
	const consents = $derived(consentsAfter(draft.form, draft.states, questions));
</script>

{#each questions as question (question.code)}
	<Field {question} {draft} />
	{@const together = consents.get(question.code)}
	{#if together !== undefined}<Consent questions={together} {draft} />{/if}
{/each}
