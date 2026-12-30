<!--
	Início: the pages each person's roles open, in one event.

	The address chooses the event: /?evt=26BR. Without it, the server picks the
	one under way or the newest. The list is the same as the judge area's own
	start page (docs/app-api.md, "Início"); the links lead there.
-->
<script lang="ts">
	import { site } from '#site';
	import { untrack } from 'svelte';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import type { HomeAnswer } from '#lib/api/appClient.ts';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import PickerSheet from '#lib/components/PickerSheet.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { carsAddress } from '#lib/screens/carros/place.ts';
	import { registryAddress } from '#lib/screens/equipes/place.ts';
	import { eventGroups, eventLabel, homeView } from '#lib/screens/inicio/homeView.ts';
	import { VOLUNTEER_PATH } from '#lib/screens/voluntarios/nextStep.ts';
	import { OTHER_PERSON, session } from '#lib/session/session.svelte.ts';
	import { FRONT_PAGE_PATH, RESULTS_PATH } from '#lib/site/navigation.ts';
	import { ownPages } from '#lib/site/ownPages.ts';

	let home = $state.raw<HomeAnswer | null>(null);
	let error = $state.raw<ApiError | null>(null);
	/** Counts the presses on "Tentar de novo". */
	let attempt = $state(0);

	const eventId = $derived(browser ? page.url.searchParams.get('evt') : null);
	// True while the answer about the session is still on its way: both
	// questions leave together, instead of one waiting for the other.
	const mayAsk = $derived(session.status === 'loading' || session.status === 'loggedIn');

	$effect(() => {
		void attempt;
		if (!mayAsk) return;
		home = null;
		error = null;
		const cancel = new AbortController();
		session
			.get<HomeAnswer>(eventId === null ? '/home' : `/home?evt=${encodeURIComponent(eventId)}`, cancel.signal)
			.then((answer) => (home = answer))
			.catch((cause) => {
				if (!cancel.signal.aborted) error = cause instanceof ApiError ? cause : new ApiError('Não foi possível abrir o Início.', 0, null);
			});
		return () => cancel.abort();
	});

	// Refused because somebody else was logged in, and now the owner is back.
	const ownerIsBack = $derived(error?.code === OTHER_PERSON && session.problem === null);
	$effect(() => {
		if (ownerIsBack) untrack(() => attempt++);
	});

	// The pages about the volunteers are in the app and are not of one event, so they are not in the server's list.
	const ofVolunteers = $derived(ownPages(session));
	const view = $derived(homeView(session.status, home, error));

	const SECTIONS = [
		{ id: 'work', title: 'Suas páginas' },
		{ id: 'manage', title: 'Gestão' }
	] as const;

	function tryAgain() {
		if (session.status === 'unavailable') void session.ask();
		attempt++;
	}
</script>

<svelte:head><title>Início - {site.name}</title></svelte:head>

<div class="page">
	<h1>Início</h1>

	{#if view.kind === 'loading'}
		<!-- The same sizes as the event menu and the first links. -->
		<div class="loading" role="status" aria-label="Carregando">
			<span class="placeholder" style="height: 68px"></span>
			<span class="placeholder title-placeholder"></span>
			{#each [1, 2, 3] as row (row)}<span class="placeholder" style="height: 56px"></span>{/each}
		</div>
	{:else if view.kind === 'visitor'}
		<!-- No buttons: "Entrar" and "Resultados" are in the bar or its menu, at every width. -->
		<p>Bem-vindo ao portal {site.name}. Selecione uma opção no menu.</p>
	{:else if view.kind === 'noRoles' && ofVolunteers.length > 0}
		<!-- A small role, such as the kitchen's: there is no event to choose, and there is a page. -->
		<ul>{#each ofVolunteers as { label, path } (path)}<li><a href={path}>{label}</a></li>{/each}</ul>
	{:else if view.kind === 'noRoles'}
		<p>Olá, {session.user?.username}! Por enquanto não há nada aqui para você.</p>
		<p>Quando você receber uma função em um evento, as páginas dela aparecem aqui.</p>
		<div class="actions">
			<a class="button" href={VOLUNTEER_PATH}>Voluntários</a>
			<a class="button" href={RESULTS_PATH}>Ver os resultados</a>
		</div>
	{:else if view.kind === 'noAccess'}
		<Notice kind="warn" title="Você não tem acesso a este evento">
			Se deveria ter, fale com quem organiza o evento.
			<a href={FRONT_PAGE_PATH}>Ver os meus eventos</a>
		</Notice>
	{:else if view.kind === 'failed'}
		<Notice kind="danger" title="Não foi possível abrir o Início">{view.message}</Notice>
		<div class="actions"><button type="button" class="button" onclick={tryAgain}>Tentar de novo</button></div>
	{:else}
		{@const { event, events, items } = view.home}
		<PickerSheet
			name="event"
			label="Evento"
			selectedLabel={eventLabel(event)}
			groups={eventGroups(events)}
			selectedValue={event.id}
			addressFor={(id) => `?evt=${id}`}
		/>
		<TestMark {event} />
		{#each SECTIONS as section (section.id)}
			{@const links = items.filter((item) => item.section === section.id)}
			{@const own = ofVolunteers.filter((page) => page.section === section.id)}
			{#if links.length > 0 || own.length > 0}
				<h2>{section.title}</h2>
				<ul>
					{#each links as link (link.url)}
						<!-- Scores are typed in the app; the judge area's page stays one press away. -->
						<li>
							{#if link.scores_prova === null}
								<a href={link.url}>{link.label}</a>
							{:else}
								{@const scores = `/notas?evt=${encodeURIComponent(event.id)}&p=${encodeURIComponent(link.scores_prova)}`}
								<a href={link.counts_laps ? link.url : scores}>{link.label}</a>
								<a class="second" href={link.counts_laps ? scores : link.url}>{link.counts_laps ? 'Digitar notas' : 'Página antiga'}</a>
							{/if}
						</li>
					{/each}
					{#each own as { label, path } (path)}<li><a href={path}>{label}</a></li>{/each}
				</ul>
			{/if}
		{/each}
		{#if view.home.can_configure || view.home.can_notify || view.home.can_manage_cars || view.home.teams_program !== null}
			<h2>No aplicativo novo</h2>
			<ul>
				{#if view.home.can_configure}
					<li><a href="/configurar?evt={encodeURIComponent(event.id)}">Configurar provas, resultados e menu</a></li>
				{/if}
				{#if view.home.can_notify}
					<li><a href="/notificacoes/enviar?evt={encodeURIComponent(event.id)}">Enviar notificação</a></li>
					<li><a href="/notificacoes/enviadas?evt={encodeURIComponent(event.id)}">Notificações enviadas</a></li>
				{/if}
				{#if view.home.can_manage_cars}
					<li><a href={carsAddress(event.id)}>Carros do evento</a></li>
				{/if}
				{#if view.home.teams_program !== null}
					<li><a href={registryAddress(view.home.teams_program)}>Equipes permanentes e escolas</a></li>
				{/if}
			</ul>
		{/if}
		{#if items.length === 0 && !view.home.can_configure && !view.home.can_notify && !view.home.can_manage_cars && view.home.teams_program === null && ofVolunteers.length === 0}
			<p class="nothing">Neste evento, suas funções não têm páginas nesta lista.</p>
		{/if}
	{/if}
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	h2 {
		margin: var(--space-6) 0 var(--space-2);
		font: 600 18px/24px var(--font-data);
	}
	p + p {
		margin-top: var(--space-2);
	}
	.nothing {
		margin-top: var(--space-6);
		color: var(--ink-muted);
	}
	.loading {
		display: grid;
		gap: var(--space-2);
	}
	.title-placeholder {
		width: 140px;
		height: 24px;
		margin-top: var(--space-4);
	}
	ul {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		gap: var(--space-2);
	}
	li a {
		display: flex;
		flex: 1;
		align-items: center;
		min-height: 56px;
		padding: var(--space-2) var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 600 17px/24px var(--font-data);
		text-decoration: none;
	}
	li .second {
		flex: none;
		color: var(--link);
		font-size: 15px;
	}
	li a:hover {
		border-color: var(--action);
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		margin-top: var(--space-6);
	}
	.page :global(.notice a) {
		color: var(--link);
	}
</style>
