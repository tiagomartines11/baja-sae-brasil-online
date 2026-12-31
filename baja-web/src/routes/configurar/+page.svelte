<!--
	Configuring an event: its provas, resultados, menu and links. The address says what:

	  /configurar?evt=26BR                              what there is
	  /configurar?evt=26BR&tipo=prova&id=AVF            one config
	  /configurar?evt=26BR&tipo=prova&novo=1            a new one
	  /configurar?evt=26BR&tipo=prova&novo=1&de=25BR_AVF  a new one, as a copy
	  /configurar?evt=26BR&tipo=links                   the links of the event's page
	  /configurar?evt=26BR&tipo=finalizar               ending the event, or opening it again

	docs/configuracao.md explains what a save checks and what it sets in motion.
-->
<script lang="ts">
	import { site } from '#site';
	import { untrack } from 'svelte';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { configPath, listPath, screenOf, type ConfigList, type ConfigPage } from '#lib/screens/configurar/configApi.ts';
	import ConfigEditor from '#lib/screens/configurar/ConfigEditor.svelte';
	import ConfigListView from '#lib/screens/configurar/ConfigListView.svelte';
	import { finishPath, type FinishPage } from '#lib/screens/configurar/finalizar/finishApi.ts';
	import FinishScreen from '#lib/screens/configurar/finalizar/FinishScreen.svelte';
	import LinksEditor from '#lib/screens/configurar/links/LinksEditor.svelte';
	import { linksPath, type EventLinksPage } from '#lib/screens/configurar/links/linksApi.ts';
	import NewConfig from '#lib/screens/configurar/NewConfig.svelte';
	import { loginAddress } from '#lib/session/loginTrip.ts';
	import { OTHER_PERSON, session } from '#lib/session/session.svelte.ts';

	const search = $derived(browser ? page.url.search : '');
	const evt = $derived(new URLSearchParams(search).get('evt'));
	const screen = $derived(screenOf(new URLSearchParams(search)));

	/** What was loaded, and the address it is for. */
	let loaded = $state.raw<{ search: string; list?: ConfigList; config?: ConfigPage; links?: EventLinksPage; finish?: FinishPage } | null>(null);
	let error = $state.raw<ApiError | null>(null);
	/** Counts the presses on "Tentar de novo". */
	let attempt = $state(0);
	const mayAsk = $derived(session.status === 'loading' || session.status === 'loggedIn');

	$effect(() => {
		void attempt;
		if (!mayAsk || evt === null || screen.name === 'unknown') return;
		const asked = search;
		loaded = null;
		error = null;
		const cancel = new AbortController();
		const answer =
			screen.name === 'edit'
				? session.get<ConfigPage>(configPath(evt, screen.kind, screen.id), cancel.signal).then((config) => ({ search: asked, config }))
				: screen.name === 'links'
					? session.get<EventLinksPage>(linksPath(evt), cancel.signal).then((links) => ({ search: asked, links }))
					: screen.name === 'finish'
						? session.get<FinishPage>(finishPath(evt), cancel.signal).then((finish) => ({ search: asked, finish }))
						: session.get<ConfigList>(listPath(evt), cancel.signal).then((list) => ({ search: asked, list }));
		answer
			.then((all) => {
				if (!cancel.signal.aborted) loaded = all;
			})
			.catch((cause) => {
				if (!cancel.signal.aborted) error = cause instanceof ApiError ? cause : new ApiError('Não foi possível abrir esta página.', 0, null);
			});
		return () => cancel.abort();
	});

	// Refused because somebody else was logged in, and now the owner is back.
	const ownerIsBack = $derived(error?.code === OTHER_PERSON && session.problem === null);
	$effect(() => {
		if (ownerIsBack) untrack(() => attempt++);
	});

	function tryAgain() {
		if (session.status === 'unavailable') void session.ask();
		attempt++;
	}
</script>

<!-- What is open names itself. -->
<svelte:head><title>Configurar - {site.name}</title></svelte:head>

{#if browser && (evt === null || screen.name === 'unknown')}
	<h1>Configurar</h1>
	<p>Este endereço está incompleto. Escolha o evento no <a href="/">Início</a>.</p>
{:else if session.status === 'loggedOut'}
	<h1>Configurar</h1>
	<p>Entre com a sua conta do fórum para configurar um evento.</p>
	<p class="actions"><a class="button primary" href={loginAddress(page.url.pathname + search)}>Entrar</a></p>
{:else if error?.code === 'forbidden' || error?.code === 'not_found'}
	<Notice kind="warn" title="Não há nada aqui para você">
		Esta configuração não existe, ou você não pode mudá-la. Se deveria poder, fale com quem organiza o evento. <a href="/">Ir para o Início</a>
	</Notice>
{:else if error !== null || session.status === 'unavailable'}
	<Notice kind="danger" title="Não foi possível abrir">{error?.message ?? 'Sem conexão com o servidor.'}</Notice>
	<p class="actions"><button type="button" class="button" onclick={tryAgain}>Tentar de novo</button></p>
{:else if (loaded === null || loaded.search !== search) && screen.name === 'finish'}
	<div class="loading">
		<h1>Finalizar evento</h1>
		<p role="status">Conferindo o evento. Pode levar até 10 segundos.</p>
		<span class="placeholder" style="height: 60svh"></span>
	</div>
{:else if loaded === null || loaded.search !== search}
	<div class="loading" role="status" aria-label="Carregando">
		<span class="placeholder" style="width: 260px; height: 40px"></span>
		<span class="placeholder" style="height: 60svh"></span>
	</div>
{:else}
	<!-- Another address, another component: nothing typed in one shows up in the next. -->
	{#key search}
		{#if loaded.config !== undefined && screen.name === 'edit'}
			<ConfigEditor opened={loaded.config} kind={screen.kind} />
		{:else if loaded.links !== undefined}
			<LinksEditor opened={loaded.links} />
		{:else if loaded.finish !== undefined}
			<FinishScreen opened={loaded.finish} />
		{:else if loaded.list !== undefined && screen.name === 'new'}
			<NewConfig list={loaded.list} kind={screen.kind} from={screen.from} />
		{:else if loaded.list !== undefined}
			<ConfigListView list={loaded.list} />
		{/if}
	{/key}
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	p a:not(.button),
	:global(.notice a) {
		color: var(--link);
	}
	.actions {
		margin-top: var(--space-4);
	}
	.loading {
		display: grid;
		gap: var(--space-4);
	}
</style>
