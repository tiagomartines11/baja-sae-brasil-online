<!--
	/voluntarios: for a visitor, what volunteers do and which events are open.
	For somebody we know, where they stand and the one thing to do now.
-->
<script lang="ts">
	import { untrack } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import Arrival from '#lib/screens/voluntarios/components/Arrival.svelte';
	import EventInvitation from '#lib/screens/voluntarios/components/EventInvitation.svelte';
	import PartList from '#lib/screens/voluntarios/components/PartList.svelte';
	import { nextStep, registrationText, signupPath, VOLUNTEER_PATH, type Overview } from '#lib/screens/voluntarios/nextStep.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { loginAddress } from '#lib/session/loginTrip.ts';
	import { session } from '#lib/session/session.svelte.ts';

	const screen = loadScreen<Overview>(() => '/volunteer', { isPublic: true });

	/** What "arrive" said about an account not connected to anybody. */
	let arrival = $state<'notAsked' | 'asking' | 'unknown' | 'found' | 'failed'>('notAsked');
	let arrivalError = $state('');

	// Logged in and not connected: perhaps the forum confirmed an address we
	// have on file, and the person needs to do nothing.
	const mustArrive = $derived(session.status === 'loggedIn' && screen.data !== null && screen.data.me === null && arrival === 'notAsked');
	$effect(() => {
		if (mustArrive) untrack(arrive);
	});
	async function arrive() {
		arrival = 'asking';
		try {
			const { first_name } = await session.send<{ first_name: string | null }>('POST', '/volunteer/arrive', {});
			arrival = first_name === null ? 'unknown' : 'found';
			if (first_name !== null) screen.reload();
		} catch (cause) {
			arrivalError = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
			arrival = 'failed';
		}
	}
</script>

<svelte:head>
	<title>Voluntários - Baja SAE BRASIL</title>
	<meta name="description" content="Seja voluntário nas competições Baja SAE BRASIL: veja as inscrições abertas e participe." />
</svelte:head>

<div class="page">
	<h1>Voluntários</h1>
	<LoadedPage {screen} visitorText="">
		{#snippet children(overview: Overview)}
			{#if session.status !== 'loggedIn'}
				{@render visitor(overview)}
			{:else if overview.me !== null}
				{@render known(overview, overview.me)}
			{:else if arrival === 'unknown'}
				<Arrival />
			{:else if arrival === 'failed'}
				<Notice kind="danger" title="Não foi possível continuar">{arrivalError}</Notice>
				<p class="actions"><button type="button" class="button" onclick={() => (arrival = 'notAsked')}>Tentar de novo</button></p>
			{:else}
				<p role="status">Procurando o seu cadastro…</p>
			{/if}
		{/snippet}
	</LoadedPage>
</div>

{#snippet visitor(overview: Overview)}
	<p class="lead">O Baja SAE BRASIL acontece graças a quem é voluntário. São eles que avaliam os projetos, cuidam das provas e fazem o evento andar.</p>
	<ul class="what">
		<li><strong>No evento:</strong> você ajuda nas provas e avaliações, nos dias em que puder.</li>
		<li><strong>De casa:</strong> você lê e avalia os relatórios das equipes.</li>
	</ul>
	{#if overview.open_events.length > 0}
		<div class="events">
			{#each overview.open_events as event (event.code)}<EventInvitation {event} />{/each}
		</div>
	{:else}
		<Notice title="Nenhuma inscrição aberta agora">Você já pode fazer o seu cadastro. Quando as inscrições abrirem, falta só dizer quando pode ajudar.</Notice>
	{/if}
	<p class="actions"><a class="button primary" href={loginAddress(VOLUNTEER_PATH)}>Quero ser voluntário</a></p>
	<p class="note">Já é voluntário? Use o mesmo botão para entrar.</p>
	{@render contact(overview)}
{/snippet}

{#snippet known(overview: Overview, me: NonNullable<Overview['me']>)}
	{@const step = nextStep(me, overview.open_events)}
	{@const about = registrationText(me.registration)}
	<p class="lead">Olá, {me.first_name}.{#if arrival === 'found'}&nbsp;Encontramos o seu cadastro.{/if}</p>

	{#if me.registration !== null && about !== null}
		<section class="card">
			<h2>Meu cadastro</h2>
			<p class="state" class:good={me.registration.state === 'aprovado'}>{me.registration.label}</p>
			<p>{about}</p>
			{#if me.registration.message !== null}<blockquote>{me.registration.message}</blockquote>{/if}
			{#if me.registration.state === 'recusado' && overview.contact !== null}<p>Se tiver dúvidas, escreva para {overview.contact}.</p>{/if}
		</section>
	{/if}

	{#if step !== null}
		<section class="next">
			<p>{step.reason}</p>
			<a class="button primary" href={step.address}>{step.label}</a>
		</section>
	{:else if me.registration?.state !== 'recusado'}
		<p class="next">
			{overview.open_events.length === 0 ? 'Nenhuma inscrição aberta agora. Quando abrir, ela aparece aqui.' : 'Tudo certo. Você não precisa fazer nada agora.'}
		</p>
	{/if}

	{#each me.signups.filter((signup) => signup.state !== 'draft') as signup (signup.event.code)}
		<section class="card">
			<h2>{signup.event.name}</h2>
			{#if signup.state === 'withdrawn'}<p>Você desistiu desta inscrição.</p>{:else}<PartList parts={signup.parts} />{/if}
			{#if signup.state === 'sent' && me.registration?.state !== 'aprovado' && me.registration?.state !== 'recusado'}
				<p class="note">A inscrição só vale depois que o seu cadastro for aprovado.</p>
			{/if}
			<a class="link" href={signupPath(signup.event.code)}>Ver ou mudar minha inscrição</a>
		</section>
	{/each}
	{#if me.registration?.state !== 'recusado'}
		<!-- Open events that are not the next thing to do. -->
		{#each overview.open_events.filter((event) => !me.signups.some((signup) => signup.event.code === event.code)) as event (event.code)}
			<EventInvitation {event} />
		{/each}
	{/if}
	<p class="foot">
		{#if me.registration?.state === 'aprovado' || me.registration?.state === 'em_analise'}<a class="link" href="/voluntarios/cadastro">Mudar meu cadastro</a>{/if}
		<a class="link" href="/meus-dados">Meus dados</a>
	</p>
	{@render contact(overview)}
{/snippet}

{#snippet contact(overview: Overview)}
	{#if overview.contact !== null}<p class="note">Dúvidas? Escreva para <a href="mailto:{overview.contact}">{overview.contact}</a>.</p>{/if}
{/snippet}

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-3);
		font: 700 32px/40px var(--font-display);
	}
	.lead {
		font-size: 18px;
		line-height: 27px;
	}
	.what {
		display: grid;
		gap: var(--space-2);
		margin: var(--space-3) 0 var(--space-6);
		padding-left: var(--space-6);
	}
	.events {
		display: grid;
		gap: var(--space-3);
	}
	.actions,
	.next,
	.card {
		margin: var(--space-6) 0;
	}
	.actions .button,
	.next .button {
		width: 100%;
		min-height: 52px;
	}
	.next {
		display: grid;
		gap: var(--space-3);
	}
	.card {
		padding: var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	.card h2 {
		font: 700 24px/28px var(--font-display);
	}
	.state {
		font: 600 18px/28px var(--font-data);
	}
	.state.good {
		color: var(--ok);
	}
	blockquote {
		margin: var(--space-3) 0 0;
		padding: var(--space-2) var(--space-4);
		border-left: 3px solid var(--warn);
		background: var(--warn-soft);
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
	.note {
		margin-top: var(--space-3);
		color: var(--ink-muted);
		font-size: 15px;
	}
	.note a,
	.link {
		color: var(--link);
	}
	.link {
		display: inline-block;
		padding: 10px 0;
	}
	.foot {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-6);
		margin-top: var(--space-6);
	}
	@media (min-width: 600px) {
		.actions .button,
		.next .button {
			width: auto;
			justify-self: start;
		}
	}
</style>
