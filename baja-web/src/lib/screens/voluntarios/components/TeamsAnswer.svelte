<!--
	What they answered about teams, once a year: "Continua igual" or "Mudou".
	Who never answered chooses "Não" or "Sim", and with "Sim" writes which tie.
-->
<script lang="ts">
	import { TEAMS_QUESTION, teamsAnswer } from '#lib/screens/perfil/cards.ts';
	import TeamsChoice from '#lib/screens/perfil/components/TeamsChoice.svelte';
	import type { TeamsReply } from '../teamsReply.svelte.ts';

	let { reply }: { reply: TeamsReply } = $props();
	const isWrong = $derived(reply.error !== '');
</script>

<h3 id="teams-title">{TEAMS_QUESTION.title}</h3>
<p class="why">{TEAMS_QUESTION.help}</p>
{#if reply.before !== null}
	<blockquote>{teamsAnswer(reply.before)}</blockquote>
	<fieldset data-wrong={isWrong && reply.isSame === null}>
		<legend class="visually-hidden">A sua ligação com equipes</legend>
		{#each [{ isSame: true, label: 'Continua igual' }, { isSame: false, label: 'Mudou' }] as { isSame, label } (label)}
			<label class="choice">
				<input type="radio" name="teams-same" aria-describedby="teams-message" checked={reply.isSame === isSame} onchange={() => reply.answer(isSame)} />
				{label}
			</label>
		{/each}
	</fieldset>
{/if}
{#if reply.isSame === false}
	<div class="new" role="group" aria-labelledby="teams-title" data-wrong={isWrong && reply.hasTie === null}>
		<TeamsChoice name="teams-tie" describedBy="teams-message" hasTie={reply.hasTie} onanswer={(hasTie) => reply.choose(hasTie)} />
	</div>
{/if}
{#if reply.isSame === false && reply.hasTie === true}
	<div class="text" data-wrong={isWrong}>
		<label for="teams-text">{TEAMS_QUESTION.text}</label>
		<textarea id="teams-text" class="input" rows="3" maxlength="1000" aria-describedby="teams-message" aria-invalid={isWrong} bind:value={reply.text} oninput={() => (reply.error = '')}></textarea>
	</div>
{/if}
<p id="teams-message" class="message" role="status">{reply.error}</p>

<style>
	h3 {
		margin: var(--space-3) 0 0;
		font: 700 22px/28px var(--font-display);
	}
	.why {
		color: var(--ink-muted);
	}
	blockquote {
		margin: var(--space-3) 0;
		padding: var(--space-2) var(--space-4);
		border-left: 3px solid var(--line-strong);
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
	fieldset {
		display: grid;
		grid-template-columns: repeat(2, minmax(0, 1fr));
		gap: var(--space-2);
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
	.new,
	.text {
		margin-top: var(--space-3);
	}
	.text label {
		display: block;
		margin-bottom: var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	.message {
		min-height: 48px;
		padding-top: var(--space-1);
		color: var(--danger);
		font-size: 15px;
		font-weight: 600;
		line-height: 20px;
	}
</style>
