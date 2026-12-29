<!--
	Signing up for one event, in one page: their history (asked once), the
	event's own questions, whether the answer about teams is still true, and
	last the commitment.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import { beforeNavigate, goto } from '$app/navigation';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import type { CardOf } from '#lib/screens/perfil/cards.ts';
	import { isFilledIn } from '#lib/screens/perfil/history.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { isSettled, type Question } from '../answers.ts';
	import type { FormDraft } from '../formDraft.svelte.ts';
	import { VOLUNTEER_PATH, type Signup } from '../nextStep.ts';
	import { RulesReply, type VolunteerRules } from '../rulesReply.svelte.ts';
	import { TeamsReply, type TeamsBefore } from '../teamsReply.svelte.ts';
	import AgreementText from './AgreementText.svelte';
	import Field from './Field.svelte';
	import Questions from './Questions.svelte';
	import Rules from './Rules.svelte';
	import SignupHistory from './SignupHistory.svelte';
	import TeamsAnswer from './TeamsAnswer.svelte';

	export interface Sent {
		signup: Signup;
		warnings: string[];
	}
	let {
		draft,
		teams,
		rules,
		load,
		history: historyAtFirst,
		onsent
	}: {
		draft: FormDraft;
		/** What they answered before. */
		teams: TeamsBefore;
		/** Of the program. Null: it has none. */
		rules: VolunteerRules | null;
		/** Asks the API again for this sign-up. */
		load: () => Promise<{ rules: VolunteerRules | null }>;
		/** What they did at Baja. Asked when they never said it. Null: this person has no such card. */
		history: CardOf<'history'> | null;
		onsent: (answer: Sent) => void;
	} = $props();

	// The page makes a new one of these for another event.
	// svelte-ignore state_referenced_locally
	const reply = new TeamsReply(teams);
	// svelte-ignore state_referenced_locally
	const rulesReply = new RulesReply(rules, load);
	/** Refused, and the page does not know yet whether it was because of new rules. */
	let isAskingWhy = $state(false);
	// svelte-ignore state_referenced_locally
	let history = $state.raw(historyAtFirst);
	let historyError = $state('');
	let isAddingHistory = $state(false);
	const hasHistory = $derived(history === null || isFilledIn(history));

	let box = $state<HTMLElement>();
	let isSent = false;

	/** What they accept comes last, wherever HR wrote it. */
	const isCommitment = (question: Question) => question.type === 'aceite';
	const sections = $derived(
		draft.sections
			.map((section) => ({ ...section, questions: section.questions.filter((question) => !isCommitment(question) && !isSettled(question)) }))
			.filter((section) => section.questions.length > 0)
	);
	const commitments = $derived(draft.sections.flatMap((section) => section.questions.filter(isCommitment)));

	async function send(event: SubmitEvent) {
		event.preventDefault();
		historyError = hasHistory ? '' : 'Adicione um evento, ou marque "Nunca participei".';
		// All of them, so that everything wrong is said at once.
		const isRight = [draft.checkAll(), reply.check(), hasHistory, rulesReply.check()].every(Boolean);
		if (!isRight) return showWrong();
		isAskingWhy = true;
		const answer = await draft.send<Sent>({ teams: reply.toSend, rules_id: rulesReply.toSend });
		if (answer === null && (draft.refusal !== '' || 'rules' in draft.errors) && (await rulesReply.isOutdated())) draft.refusal = '';
		isAskingWhy = false;
		if (answer !== null) {
			isSent = true;
			return onsent(answer);
		}
		if ('teams' in draft.errors) reply.error = draft.errors.teams;
		if (Object.keys(draft.errors).length > 0 || rulesReply.error !== '') await showWrong();
	}
	async function showWrong() {
		await tick();
		const wrong = box?.querySelector<HTMLElement>('[data-wrong="true"]');
		wrong?.scrollIntoView({ block: 'center' });
		wrong?.querySelector<HTMLElement>('input, textarea, button')?.focus({ preventScroll: true });
	}

	// ---- Nothing typed is lost -----------------------------------------------

	// The answers are saved while they type. These two are not.
	const wouldLose = $derived(reply.isDirty || isAddingHistory);
	beforeNavigate(({ willUnload, cancel }) => {
		if (willUnload || isSent) return;
		if (wouldLose && !confirm('Sair sem enviar? O que você escreveu sobre equipes ou histórico será perdido.')) return cancel();
		void draft.save();
	});
	$effect(() => () => draft.stop());

	// The connection, or the session, is back: what was not saved goes now.
	const mayRetry = $derived(session.problem === null);
	$effect(() => {
		if (mayRetry) void draft.save();
	});
</script>

<svelte:window
	ononline={() => void draft.save()}
	onbeforeunload={(event) => {
		if (!isSent && (draft.hasUnsaved || wouldLose)) event.preventDefault();
	}}
/>
<svelte:document
	onvisibilitychange={() => {
		if (document.hidden) void draft.save();
	}}
/>

<div bind:this={box}>
	{#if history !== null}
		<div class="history" data-wrong={historyError !== ''}>
			<SignupHistory
				card={history}
				onsaved={(saved) => {
					history = saved;
					historyError = '';
				}}
				ondirty={(isDirty) => (isAddingHistory = isDirty)}
			/>
			<p class="message" role="status">{historyError}</p>
		</div>
	{/if}

	<form novalidate onsubmit={send}>
		{#each sections as section (section.number)}
			<section>
				<h3>{section.title}</h3>
				{#if section.help}<p class="help">{section.help}</p>{/if}
				<div class="questions">
					<Questions questions={section.questions} {draft} />
				</div>
			</section>
		{/each}
		<section><TeamsAnswer {reply} /></section>
		<Rules reply={rulesReply} />
		{#each commitments as question (question.code)}<Field {question} {draft} />{/each}

		{#if draft.privacy !== null}<AgreementText agreement={draft.privacy} />{/if}
		<!-- Always as tall, whatever it says. -->
		<p class="status" class:bad={draft.status.kind === 'failed' || draft.status.kind === 'outdated'} role="status">
			<span>{draft.statusText}</span>
			{#if draft.status.kind === 'outdated'}<button type="button" class="as-link" onclick={() => location.reload()}>Abrir a versão mais nova</button>{/if}
		</p>
		<div class="actions">
			<button type="submit" class="button primary" disabled={draft.isSending || draft.status.kind === 'outdated'}>Enviar minha inscrição</button>
			<a class="button quiet" href={VOLUNTEER_PATH}>Voltar para Voluntários</a>
		</div>
	</form>
</div>

{#if draft.refusal !== '' && !isAskingWhy}
	<ConfirmDialog
		title="A inscrição não foi enviada"
		confirmLabel="Ver minhas inscrições"
		cancelLabel="Fechar"
		confirm={async () => void goto(VOLUNTEER_PATH)}
		onclose={() => (draft.refusal = '')}
	>
		<p>{draft.refusal}</p>
	</ConfirmDialog>
{/if}

<style>
	h3 {
		margin: var(--space-3) 0 var(--space-1);
		font: 700 22px/28px var(--font-display);
	}
	.help {
		color: var(--ink-muted);
	}
	.questions {
		margin-top: var(--space-3);
	}
	.history {
		margin-top: var(--space-3);
	}
	.message {
		min-height: 32px;
		padding-top: var(--space-1);
		color: var(--danger);
		font-size: 15px;
		font-weight: 600;
		line-height: 20px;
	}
	.status {
		display: flex;
		align-items: start;
		justify-content: space-between;
		gap: var(--space-3);
		height: 44px;
		margin-top: var(--space-4);
		overflow: hidden;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
	}
	.status.bad {
		color: var(--danger);
	}
	.status button {
		flex: none;
		max-width: 40%;
	}
	.actions {
		display: grid;
		gap: var(--space-2);
	}
	.actions .button {
		min-height: 52px;
	}
	@media (min-width: 600px) {
		.actions {
			display: flex;
		}
	}
</style>
