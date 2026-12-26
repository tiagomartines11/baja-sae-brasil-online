<!--
	A form, one section at a time: "2 de 4", then a page to review everything
	and "Enviar".

	The section is in the address (?passo=2, ?passo=revisar), so the phone's
	"back" goes to the one before instead of leaving the form. The number is the
	section's place in the whole form; the "2 de 4" counts only those that apply
	to this person.
-->
<script lang="ts" generics="Sent">
	import { tick, type Snippet } from 'svelte';
	import { beforeNavigate, goto } from '$app/navigation';
	import { page } from '$app/state';
	import { session } from '#lib/session/session.svelte.ts';
	import { answerLines } from '../answers.ts';
	import type { FormDraft } from '../formDraft.svelte.ts';
	import { VOLUNTEER_PATH } from '../nextStep.ts';
	import AgreementText from './AgreementText.svelte';
	import AnswerList from './AnswerList.svelte';
	import Field from './Field.svelte';

	let {
		draft,
		sendLabel,
		notice,
		onsent
	}: {
		draft: FormDraft;
		/** On the last button: "Enviar meu cadastro". */
		sendLabel: string;
		/** Above every section: what was asked of the person, for instance. */
		notice?: Snippet;
		onsent: (answer: Sent) => void;
	} = $props();

	const REVIEW = 'revisar';

	const sections = $derived(draft.sections);
	const wanted = $derived(page.url.searchParams.get('passo'));
	const isReview = $derived(wanted === REVIEW);
	/** Where they are among the sections that apply. An address with a wrong number opens the first. */
	const index = $derived(isReview ? sections.length : Math.max(0, sections.findIndex((section) => String(section.number) === wanted)));
	const section = $derived(isReview ? null : sections[index]);
	const stepKey = $derived(section?.number ?? REVIEW);

	let heading = $state<HTMLHeadingElement>();
	let isLeaving = $state(false);

	function addressOf(step: string): string {
		const event = page.url.searchParams.get('evento');
		return `?${event === null ? '' : `evento=${encodeURIComponent(event)}&`}passo=${step}`;
	}

	async function open(step: string, question?: string) {
		await goto(addressOf(step));
		await tick();
		// To the first error, or to the top. Also tells a screen reader that the page changed.
		const field = question === undefined ? null : document.querySelector<HTMLElement>(`[data-question="${CSS.escape(question)}"]`);
		field?.scrollIntoView({ block: 'center' });
		(field?.querySelector<HTMLElement>('input, textarea, button') ?? heading)?.focus({ preventScroll: field !== null });
	}

	async function next() {
		const following = sections[index + 1];
		if (following === undefined) {
			// The review shows what the server thinks of the answers too. With no
			// connection it opens all the same.
			isLeaving = true;
			await draft.save();
			isLeaving = false;
			await open(REVIEW);
		} else {
			void draft.save();
			await open(String(following.number));
		}
	}

	async function send() {
		const answer = await draft.send<Sent>();
		if (answer !== null) return onsent(answer);
		const problems = draft.problems;
		for (const { number, questions } of draft.sections) {
			const first = questions.find((question) => question.code in problems);
			if (first) return open(String(number), first.code);
		}
	}

	// ---- Nothing typed is lost -----------------------------------------------

	beforeNavigate(({ willUnload }) => {
		if (!willUnload) void draft.save();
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
		if (draft.hasUnsaved) event.preventDefault();
	}}
/>
<svelte:document
	onvisibilitychange={() => {
		if (document.hidden) void draft.save();
	}}
/>

<form
	novalidate
	onsubmit={(event) => {
		event.preventDefault();
		void (isReview ? send() : next());
	}}
>
	{#key stepKey}
		<p class="progress">{isReview ? 'Confira antes de enviar' : `${index + 1} de ${sections.length}`}</p>
		<h2 bind:this={heading} tabindex="-1">{section?.title ?? 'Suas respostas'}</h2>
		{#if notice}{@render notice()}{/if}

		{#if section}
			{#if section.help}<p class="help">{section.help}</p>{/if}
			<div class="questions">
				{#each section.questions as question (question.code)}<Field {question} {draft} />{/each}
			</div>
		{:else}
			{#each sections as answered (answered.number)}
				<div class="answered">
					<h3>{answered.title}</h3>
					<a href={addressOf(String(answered.number))}>Mudar<span class="visually-hidden"> {answered.title}</span></a>
				</div>
				<AnswerList
					rows={answered.questions.map((question) => {
						const isKnownCpf = question.is_cpf && draft.cpf !== null && !draft.isAnswered(question);
						return {
							key: question.code,
							question: question.text,
							lines: isKnownCpf ? [draft.cpf ?? ''] : answerLines(question, draft.states[question.code]),
							problem: draft.problems[question.code]
						};
					})}
				/>
			{/each}
			<div class="privacy"><AgreementText agreement={draft.privacy} /></div>
		{/if}
	{/key}

	<!-- Always in the same place, over the foot of the window, and always as tall. -->
	<div class="bar">
		<p class="status" class:bad={draft.status.kind === 'failed' || draft.status.kind === 'outdated'} role="status">
			<span>{draft.statusText}</span>
			{#if draft.status.kind === 'outdated'}<button type="button" class="as-link" onclick={() => location.reload()}>Abrir a versão mais nova</button>{/if}
		</p>
		<div class="buttons">
			{#if index === 0}
				<a class="button" href={VOLUNTEER_PATH}>Voltar</a>
			{:else}
				<button type="button" class="button" onclick={() => open(String(sections[index - 1].number))}>Voltar</button>
			{/if}
			<button type="submit" class="button primary" disabled={isLeaving || draft.isSending || draft.status.kind === 'outdated'}>
				{isReview ? sendLabel : 'Continuar'}
			</button>
		</div>
	</div>
</form>

<style>
	.progress {
		color: var(--ink-muted);
		font: 600 15px/20px var(--font-data);
	}
	h2 {
		margin-bottom: var(--space-3);
		font: 700 26px/32px var(--font-display);
	}
	h2:focus {
		outline: none;
	}
	h3 {
		margin: 0;
		font: 600 18px/24px var(--font-data);
	}
	.help {
		color: var(--ink-muted);
	}
	.questions {
		margin-top: var(--space-4);
	}
	.answered {
		display: flex;
		align-items: center;
		justify-content: space-between;
		margin-top: var(--space-4);
	}
	.answered a {
		padding: 10px 0;
		color: var(--link);
	}
	.privacy {
		margin: var(--space-6) 0;
	}
	.bar {
		position: sticky;
		bottom: 0;
		z-index: 10;
		margin: 0 calc(-1 * var(--space-4));
		padding: var(--space-2) var(--space-4) var(--space-3);
		border-top: 1px solid var(--line);
		background: var(--bg);
	}
	.status {
		display: flex;
		/* From the top: a second line, or the button, does not move the first. */
		align-items: start;
		justify-content: space-between;
		gap: var(--space-3);
		height: 40px;
		overflow: hidden;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 18px;
	}
	.status.bad {
		color: var(--danger);
	}
	.status button {
		flex: none;
		min-height: 36px;
		max-width: 40%;
	}
	.buttons {
		display: grid;
		grid-template-columns: auto 1fr;
		gap: var(--space-3);
	}
	.buttons .button {
		min-height: var(--size-touch);
	}
</style>
