<!--
	Entering scores. The address chooses the prova, and the car:

	  /notas?evt=26BR&p=AVF             the cars of the prova
	  /notas?evt=26BR&p=AVF&carro=14    one car

	docs/notas.md explains how a save travels from here to the results.
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount } from 'svelte';
	import { browser } from '$app/env';
	import { afterNavigate } from '$app/navigation';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import { lastUser } from '#lib/screens/notas/device.ts';
	import { startOffline } from '#lib/screens/notas/offline.ts';
	import ProvaPage from '#lib/screens/notas/ProvaPage.svelte';
	import StatusBar from '#lib/screens/notas/StatusBar.svelte';
	import { loginAddress } from '#lib/session/loginTrip.ts';
	import { session } from '#lib/session/session.svelte.ts';

	const parameters = $derived(browser ? page.url.searchParams : null);
	const evt = $derived(parameters?.get('evt') ?? null);
	const p = $derived(parameters?.get('p') ?? null);
	const car = $derived(/^\d{1,6}$/.test(parameters?.get('carro') ?? '') ? Number(parameters?.get('carro')) : null);

	/** The refused save somebody pressed "Abrir" for. Null as soon as it is open: each press opens it once. */
	let solving = $state.raw<string | null>(null);
	// From the browser's own address: page.url goes on asking for it after the
	// screen has cleaned the address, and says nothing new when the same one is pressed again.
	afterNavigate(() => (solving = new URLSearchParams(location.search).get('resolver')));

	/** Whoever used this device last: without signal, nobody can say who it is now. */
	let remembered = $state<string | null>(null);
	onMount(() => {
		remembered = lastUser.get();
		void startOffline();
	});
	const user = $derived(session.user?.username ?? (session.status === 'loggedOut' ? null : remembered));
	$effect(() => {
		if (session.user) lastUser.set(session.user.username);
	});
</script>

<!-- A prova that is open names itself (ProvaPage.svelte). -->
<svelte:head><title>Notas - {site.name}</title></svelte:head>

{#if evt === null || p === null}
	<h1>Notas</h1>
	{#if browser}<p>Escolha a prova no <a href="/">Início</a>.</p>{/if}
{:else if user !== null}
	{#key `${user}|${evt}|${p}`}
		<ProvaPage {user} {evt} {p} {car} {solving} onsolving={() => (solving = null)} />
	{/key}
{:else if session.status === 'loggedOut'}
	<StatusBar user={null} />
	<h1>Notas</h1>
	<p>Entre com a sua conta do fórum para lançar as notas.</p>
	<p class="actions"><a class="button primary" href={loginAddress(page.url.pathname + page.url.search)}>Entrar</a></p>
{:else if session.status === 'unavailable'}
	<Notice kind="danger" title="Sem conexão com o servidor">
		Este aparelho ainda não abriu esta prova, então ela não abre sem conexão. <button type="button" class="button" onclick={() => session.ask()}>Tentar de novo</button>
	</Notice>
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	a:not(.button) {
		color: var(--link);
	}
	.actions {
		margin-top: var(--space-4);
	}
</style>
