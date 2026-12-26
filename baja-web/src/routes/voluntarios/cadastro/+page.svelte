<!-- /voluntarios/cadastro: who the person is. Sent once, and approved for all years. -->
<script lang="ts">
	import { site } from '#site';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { browser } from '$app/env';
	import type { components } from '#lib/api/app-api.d.ts';
	import Notice from '#lib/components/Notice.svelte';
	import FormWizard from '#lib/screens/voluntarios/components/FormWizard.svelte';
	import { FormDraft } from '#lib/screens/voluntarios/formDraft.svelte.ts';
	import { signupPath, VOLUNTEER_PATH, type Overview } from '#lib/screens/voluntarios/nextStep.ts';
	import { goWhenUnknown } from '#lib/screens/voluntarios/unknownPerson.svelte.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';

	type Registration = components['schemas']['VolunteerRegistrationForm'];
	interface Sent {
		state: string;
		label: string;
		warnings: string[];
	}

	const screen = loadScreen<Registration>(() => '/volunteer/registration');
	goWhenUnknown(screen);

	const draft = $derived.by(() => {
		const data = screen.data;
		if (data === null || data.form === null || data.privacy === null) return null;
		return new FormDraft({ ...data, form: data.form, privacy: data.privacy }, '/volunteer/registration');
	});

	let sent = $state.raw<Sent | null>(null);
	/** The event to sign up for next, once the answer arrives. */
	let nextEvent = $state.raw<Overview['open_events'][number] | null>(null);
	const isInForm = $derived(browser && page.url.searchParams.has('passo'));

	async function onsent(answer: Sent) {
		// Asked before showing "Recebemos", so that nothing appears there later.
		const overview = await session.get<Overview>('/volunteer').catch(() => null);
		nextEvent = overview?.open_events.find((event) => !overview.me?.signups.some((signup) => signup.event.code === event.code && signup.state !== 'draft')) ?? null;
		sent = answer;
		await goto(page.url.pathname, { replaceState: true });
	}
</script>

<svelte:head><title>Meu cadastro - {site.name}</title></svelte:head>

<div class="page">
	<h1>Meu cadastro</h1>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver o seu cadastro.">
		{#snippet children(data: Registration)}
			{#if sent !== null && !isInForm}
				<div class="done" role="status">
					<h2>Recebemos o seu cadastro</h2>
					<p>{sent.state === 'aprovado' ? 'Ele continua aprovado.' : 'Vamos olhar os seus dados. Avisamos por e-mail quando houver resposta.'}</p>
					{#each sent.warnings as warning (warning)}<Notice kind="warn" title={warning} />{/each}
					{#if nextEvent !== null}
						<p>
							<strong>Falta a inscrição.</strong> Diga do que quer participar e quando pode.
							{#if sent.state !== 'aprovado'}Você já pode enviar agora; ela só vale depois que o cadastro for aprovado.{/if}
						</p>
						<a class="button primary" href={signupPath(nextEvent.code)}>Fazer minha inscrição: {nextEvent.name}</a>
					{/if}
					<a class="button" href={VOLUNTEER_PATH}>Voltar para Voluntários</a>
				</div>
			{:else if draft === null}
				<Notice title="O seu cadastro não foi aprovado">
					{#if data.contact !== null}Se tiver dúvidas, escreva para {data.contact}.{/if}
				</Notice>
				<p class="back"><a class="button" href={VOLUNTEER_PATH}>Voltar para Voluntários</a></p>
			{:else}
				<FormWizard {draft} sendLabel="Enviar meu cadastro" {onsent}>
					{#snippet notice()}
						{#if data.status?.state === 'falta_informacao' && data.status.message !== null}
							<div class="asked"><Notice kind="warn" title="O que falta">{data.status.message}</Notice></div>
						{/if}
					{/snippet}
				</FormWizard>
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
		font: 700 26px/32px var(--font-display);
	}
	.done {
		display: grid;
		gap: var(--space-4);
	}
	.asked,
	.back {
		margin: var(--space-3) 0;
	}
	.asked :global(p) {
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
</style>
