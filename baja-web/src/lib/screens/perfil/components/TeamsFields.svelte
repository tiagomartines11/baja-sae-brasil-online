<!-- "Do you have a tie with a team?": yes or no, and with yes, which. HR reads the words. -->
<script lang="ts">
	import type { CardDraft } from '../cardDraft.svelte.ts';
	import { TEAMS_QUESTION } from '../cards.ts';
	import FieldFrame from './FieldFrame.svelte';
	import TeamsChoice from './TeamsChoice.svelte';

	let { draft }: { draft: CardDraft } = $props();
	const hasTie = $derived(draft.read('has_tie') as boolean | null);
</script>

<FieldFrame {draft} path="has_tie" label={TEAMS_QUESTION.title} why={TEAMS_QUESTION.help} isGroup>
	{#snippet children({ id, describedBy })}
		<TeamsChoice name={id} {describedBy} {hasTie} onanswer={(answer) => draft.write('has_tie', answer)} />
	{/snippet}
</FieldFrame>
{#if hasTie === true}
	<FieldFrame {draft} path="text" label={TEAMS_QUESTION.text}>
		{#snippet children({ id, describedBy, isWrong })}
			<textarea
				{id}
				class="input"
				rows="4"
				maxlength="2000"
				aria-describedby={describedBy}
				aria-invalid={isWrong}
				value={draft.read('text') as string}
				oninput={(event) => draft.write('text', event.currentTarget.value)}
				onblur={() => draft.leave('text')}
			></textarea>
		{/snippet}
	</FieldFrame>
{/if}
