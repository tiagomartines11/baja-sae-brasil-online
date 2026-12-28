<!--
	/voluntarios/inscricao?evento=<code>: the sign-up for one event. What is
	missing from the profile comes first; most people have nothing missing.
	Once it was sent, the page shows it; with ?mudar it is being changed.
-->
<script lang="ts">
	import { site } from '#site';
	import { tick } from 'svelte';
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import type { components } from '#lib/api/app-api.d.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import MissingFirst from '#lib/screens/perfil/components/MissingFirst.svelte';
	import { MissingData } from '#lib/screens/perfil/missingData.svelte.ts';
	import { describe } from '#lib/screens/voluntarios/answers.ts';
	import AnswerList from '#lib/screens/voluntarios/components/AnswerList.svelte';
	import PartList from '#lib/screens/voluntarios/components/PartList.svelte';
	import SignupForm, { type Sent } from '#lib/screens/voluntarios/components/SignupForm.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { FormDraft } from '#lib/screens/voluntarios/formDraft.svelte.ts';
	import { hasPlace, maySignUp, REGISTRATION_PATH, VOLUNTEER_PATH, type SignupPart } from '#lib/screens/voluntarios/nextStep.ts';
	import { goWhenUnknown } from '#lib/screens/voluntarios/unknownPerson.svelte.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';

	type SignupScreen = components['schemas']['VolunteerSignupForm'];

	const eventCode = $derived(browser ? page.url.searchParams.get('evento') : null);
	const query = $derived(`?event=${encodeURIComponent(eventCode ?? '')}`);
	const isInForm = $derived(browser && page.url.searchParams.has('mudar'));
	$effect(() => {
		if (eventCode === null) void goto(VOLUNTEER_PATH, { replaceState: true });
	});

	const screen = loadScreen<SignupScreen>(() => (eventCode === null ? null : `/volunteer/signup${query}`));
	goWhenUnknown(screen);

	const draft = $derived.by(() => {
		const data = screen.data;
		if (data === null || data.form === null || data.privacy === null) return null;
		return new FormDraft({ ...data, form: data.form, privacy: data.privacy }, '/volunteer/signup', query);
	});

	/** Their history and what they answered about teams are asked in the form itself. */
	const ASKED_IN_THE_FORM = ['history', 'teams'];
	const asked = $derived(screen.data === null ? null : new MissingData(screen.data.cards, screen.data.missing.filter(({ card }) => !ASKED_IN_THE_FORM.includes(card))));
	const history = $derived(screen.data?.history?.code === 'history' ? screen.data.history : null);

	let sent = $state.raw<Sent | null>(null);
	/** What the open dialog is about: a part of the event, everything, or nothing (closed). */
	let leaving = $state.raw<SignupPart | 'everything' | null>(null);

	// After leaving, there is less to say, and what they cannot eat is deleted
	// from their answers. The heading, what is under it and the answers keep
	// the height they had, so that the buttons below do not jump.
	let heading = $state<HTMLElement>();
	let status = $state<HTMLElement>();
	let answers = $state<HTMLElement>();
	let held = $state.raw({ heading: 0, status: 0, answers: 0 });
	$effect(() => {
		if (leaving !== null) held = { heading: heading?.offsetHeight ?? 0, status: status?.offsetHeight ?? 0, answers: answers?.offsetHeight ?? 0 };
	});

	async function onsent(answer: Sent) {
		sent = answer;
		// The answers just sent, before leaving the form for them.
		screen.data = await session.get<SignupScreen>(`/volunteer/signup${query}`).catch(() => screen.data);
		if (isInForm) await goto(`?evento=${encodeURIComponent(eventCode ?? '')}`, { replaceState: true });
		await toTheTop();
	}

	async function goOn() {
		// Refused or not, the page then says what comes next.
		screen.data = await session.get<SignupScreen>(`/volunteer/signup${query}`).catch(() => screen.data);
		await toTheTop();
	}
	/** Another page now, without a new address: a screen reader hears its title. */
	async function toTheTop() {
		scrollTo(0, 0);
		await tick();
		heading?.focus({ preventScroll: true });
	}

	async function confirm(part: SignupPart) {
		const { signup } = await session.send<{ signup: SignupScreen['signup'] }>('POST', `/volunteer/signup/confirm${query}`, { part: part.code });
		if (screen.data !== null) screen.data = { ...screen.data, signup };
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
		{#snippet children(data: SignupScreen)}
			{@const signup = data.signup}
			{@const wasSent = signup !== null && signup.state !== 'draft'}
			{#if draft !== null && asked !== null && maySignUp(data.registration) && (isInForm || !wasSent)}
				<h2 bind:this={heading} tabindex="-1">{data.event.name}</h2>
				{#if data.event.closes_at !== null}<p class="event">Inscrições até {momentLabel(data.event.closes_at)}</p>{/if}
				{#if asked.groups.length > 0}
					<p class="first">Antes, o que falta no seu perfil. Pedimos uma vez, e vale para os próximos anos.</p>
					<MissingFirst {asked} privacy={data.profile_privacy} onsaved={goOn} />
				{:else}
					{#key draft}<SignupForm {draft} teams={data.teams} rules={data.rules} load={() => session.get<SignupScreen>(`/volunteer/signup${query}`)} {history} {onsent} />{/key}
				{/if}
			{:else if !wasSent && data.not_for_them !== null}
				<Notice title="Esta inscrição não é para você">{data.not_for_them}</Notice>
				<div class="actions"><a class="button primary" href={VOLUNTEER_PATH}>Ver as que são para você</a></div>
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
				<h2 bind:this={heading} tabindex="-1" style:min-height="{held.heading}px">{sent === null ? data.event.name : `Recebemos a sua inscrição: ${data.event.name}`}</h2>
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
						<PartList parts={signup.parts} event={data.event.code} onwithdraw={(part) => (leaving = part)} onconfirm={confirm} />
					{/if}
				</div>

				<div class="actions">
					{#if draft !== null}
						<a class="button change" href="?evento={encodeURIComponent(data.event.code)}&mudar">{signup.state === 'withdrawn' ? 'Fazer a inscrição de novo' : 'Mudar minhas respostas'}</a>
					{/if}
					<a class="button" href={VOLUNTEER_PATH}>Voltar para Voluntários</a>
				</div>
				{#if data.event.closes_at !== null && draft !== null}<p class="event">Você pode mudar até {momentLabel(data.event.closes_at)}.</p>{/if}

				{#if signup.state !== 'withdrawn'}
					<h3>O que você respondeu</h3>
					<div bind:this={answers} style:min-height="{held.answers}px">
						<AnswerList rows={data.sent_answers.map((answer, index) => ({ key: String(index), question: answer.text, lines: describe(answer.type, answer.value) }))} />
					</div>
					<button type="button" class="as-link" onclick={() => (leaving = 'everything')}>Desistir de toda a inscrição</button>
				{/if}
			{/if}

			{#if leaving !== null}
				{@const givesUpPlace = leaving !== 'everything' && hasPlace(leaving)}
				<ConfirmDialog
					title={leaving === 'everything' ? `Desistir de ${data.event.name}?` : givesUpPlace ? `Não vai poder participar de ${leaving.name}?` : `Desistir de ${leaving.name}?`}
					confirmLabel={givesUpPlace ? 'Não vou poder ir' : 'Desistir'}
					confirm={withdraw}
					onclose={() => (leaving = null)}
				>
					<p>
						{givesUpPlace ? 'A sua vaga fica livre para outra pessoa.' : ''}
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
	h2:focus {
		outline: none;
	}
	.first {
		margin-top: var(--space-3);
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
