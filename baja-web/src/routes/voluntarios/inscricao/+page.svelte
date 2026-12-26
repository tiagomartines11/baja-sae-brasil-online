<!--
	/voluntarios/inscricao?evento=<code>: the sign-up for one event. Once it was
	sent, the page shows it; with ?passo= it is being filled in or changed.
-->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import type { components } from '#lib/api/app-api.d.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { describe } from '#lib/screens/voluntarios/answers.ts';
	import AnswerList from '#lib/screens/voluntarios/components/AnswerList.svelte';
	import FormWizard from '#lib/screens/voluntarios/components/FormWizard.svelte';
	import PartList from '#lib/screens/voluntarios/components/PartList.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { FormDraft } from '#lib/screens/voluntarios/formDraft.svelte.ts';
	import { isRegistrationDone, REGISTRATION_PATH, VOLUNTEER_PATH, type SignupPart } from '#lib/screens/voluntarios/nextStep.ts';
	import { goWhenUnknown } from '#lib/screens/voluntarios/unknownPerson.svelte.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';

	type SignupForm = components['schemas']['VolunteerSignupForm'];
	interface Sent {
		signup: NonNullable<SignupForm['signup']>;
		warnings: string[];
	}

	const eventCode = $derived(browser ? page.url.searchParams.get('evento') : null);
	const query = $derived(`?event=${encodeURIComponent(eventCode ?? '')}`);
	const isInForm = $derived(browser && page.url.searchParams.has('passo'));
	$effect(() => {
		if (eventCode === null) void goto(VOLUNTEER_PATH, { replaceState: true });
	});

	const screen = loadScreen<SignupForm>(() => (eventCode === null ? null : `/volunteer/signup${query}`));
	goWhenUnknown(screen);

	const draft = $derived.by(() => {
		const data = screen.data;
		if (data === null || data.form === null || data.privacy === null) return null;
		return new FormDraft({ ...data, form: data.form, privacy: data.privacy }, '/volunteer/signup', query);
	});

	let sent = $state.raw<Sent | null>(null);
	/** What the open dialog is about: a part of the event, everything, or nothing (closed). */
	let leaving = $state.raw<SignupPart | 'everything' | null>(null);

	// After leaving, there is less to say. The heading and what is under it
	// keep the height they had, so that the buttons below do not jump when the
	// answer comes.
	let heading = $state<HTMLElement>();
	let status = $state<HTMLElement>();
	let held = $state.raw({ heading: 0, status: 0 });
	$effect(() => {
		if (leaving !== null) held = { heading: heading?.offsetHeight ?? 0, status: status?.offsetHeight ?? 0 };
	});

	async function onsent(answer: Sent) {
		sent = answer;
		// The answers just sent, before leaving the form for them.
		screen.data = await session.get<SignupForm>(`/volunteer/signup${query}`).catch(() => screen.data);
		await goto(`?evento=${encodeURIComponent(eventCode ?? '')}`, { replaceState: true });
	}

	async function withdraw() {
		await session.send('POST', `/volunteer/signup/withdraw${query}`, { part: leaving === 'everything' || leaving === null ? null : leaving.code });
		sent = null;
		screen.reload();
	}
</script>

<svelte:head><title>Minha inscrição - {site.name}</title></svelte:head>

<div class="page">
	<h1>Minha inscrição</h1>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver a sua inscrição.">
		{#snippet children(data: SignupForm)}
			{@const signup = data.signup}
			{@const wasSent = signup !== null && signup.state !== 'draft'}
			{#if draft !== null && isRegistrationDone(data.registration) && (isInForm || !wasSent)}
				<FormWizard {draft} sendLabel="Enviar minha inscrição" {onsent}>
					{#snippet notice()}<p class="event">{data.event.name}{data.event.closes_at === null ? '' : `. Até ${momentLabel(data.event.closes_at)}`}</p>{/snippet}
				</FormWizard>
			{:else if !wasSent}
				{#if data.form === null}
					<Notice title="As inscrições para {data.event.name} estão encerradas">Você pode deixar o seu cadastro pronto para a próxima.</Notice>
				{:else}
					<Notice title={data.registration?.state === 'recusado' ? 'O seu cadastro não foi aprovado' : 'Primeiro, o seu cadastro'}>
						{data.registration?.state === 'recusado' ? 'Sem ele, não dá para se inscrever.' : 'Envie o seu cadastro, e depois faça a inscrição.'}
					</Notice>
				{/if}
				<div class="actions">
					{#if data.registration?.state !== 'recusado'}<a class="button primary" href={REGISTRATION_PATH}>Meu cadastro</a>{/if}
					<a class="button" href={VOLUNTEER_PATH}>Voltar para Voluntários</a>
				</div>
			{:else}
				<h2 bind:this={heading} style:min-height="{held.heading}px">{sent === null ? data.event.name : `Recebemos a sua inscrição: ${data.event.name}`}</h2>
				<div bind:this={status} style:min-height="{held.status}px">
					{#each sent?.warnings ?? [] as warning (warning)}<Notice kind="warn" title={warning} />{/each}
					{#if signup.state === 'withdrawn'}
						<p>Você desistiu desta inscrição.</p>
					{:else}
						{#if data.registration?.state !== 'aprovado'}
							<Notice title="Falta a aprovação do seu cadastro">A inscrição só vale depois disso. Avisamos por e-mail.</Notice>
						{/if}
						{#if signup.has_unsent_changes}
							<Notice kind="warn" title="Há mudanças que você não enviou">Abaixo estão as respostas que recebemos.</Notice>
						{/if}
						<PartList parts={signup.parts} onwithdraw={(part) => (leaving = part)} />
					{/if}
				</div>

				<div class="actions">
					{#if draft !== null}
						<a class="button change" href="?evento={encodeURIComponent(data.event.code)}&passo=1">{signup.state === 'withdrawn' ? 'Fazer a inscrição de novo' : 'Mudar minhas respostas'}</a>
					{/if}
					<a class="button" href={VOLUNTEER_PATH}>Voltar para Voluntários</a>
				</div>
				{#if data.event.closes_at !== null && draft !== null}<p class="event">Você pode mudar até {momentLabel(data.event.closes_at)}.</p>{/if}

				{#if signup.state !== 'withdrawn'}
					<h3>O que você respondeu</h3>
					<AnswerList rows={data.sent_answers.map((answer, index) => ({ key: String(index), question: answer.text, lines: describe(answer.type, answer.value) }))} />
					<button type="button" class="as-link" onclick={() => (leaving = 'everything')}>Desistir de toda a inscrição</button>
				{/if}
			{/if}

			{#if leaving !== null}
				<ConfirmDialog
					title={leaving === 'everything' ? `Desistir de ${data.event.name}?` : `Desistir de ${leaving.name}?`}
					confirmLabel="Desistir"
					confirm={withdraw}
					onclose={() => (leaving = null)}
				>
					<p>
						{data.form === null
							? 'As inscrições estão encerradas: se desistir, você não consegue voltar atrás por aqui.'
							: 'Enquanto as inscrições estiverem abertas, você pode se inscrever de novo.'}
					</p>
				</ConfirmDialog>
			{/if}
		{/snippet}
	</LoadedPage>
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-3);
		color: var(--ink-muted);
		font: 600 18px/24px var(--font-data);
	}
	h2 {
		margin-bottom: var(--space-3);
		font: 700 26px/32px var(--font-display);
	}
	h3 {
		margin: var(--space-6) 0 0;
		font: 600 18px/24px var(--font-data);
	}
	.event {
		color: var(--ink-muted);
	}
	/* As wide with one text as with the other. */
	.change {
		min-width: 210px;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		margin: var(--space-6) 0 var(--space-3);
	}
</style>
