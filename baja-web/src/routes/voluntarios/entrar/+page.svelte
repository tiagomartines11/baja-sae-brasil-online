<!--
	/voluntarios/entrar#<secret>: a link we e-mailed, an invitation or the one
	somebody asked for. It connects a forum account to a person on file, so the
	page first says whom it was sent to and which account is logged in: an
	invitation may have been forwarded, and on a shared computer the account may
	be somebody else's.

	Whoever already has a record with this account says that the other one is
	theirs too. If HR said the same, the two are joined now; if not, HR decides.
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount } from 'svelte';
	import { goto } from '$app/navigation';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { forgetSecret, keepSecret, keptSecret, takeSecretFromAddress } from '#lib/screens/voluntarios/linkSecret.ts';
	import { VOLUNTEER_PATH } from '#lib/screens/voluntarios/nextStep.ts';
	import { loginAddress } from '#lib/session/loginTrip.ts';
	import { session } from '#lib/session/session.svelte.ts';

	interface Link {
		first_name: string;
		already_connected: boolean;
		has_record: boolean;
		event_name: string | null;
	}
	const HERE = '/voluntarios/entrar';

	let secret = $state<string | null>(null);
	let isRead = $state(false);
	let link = $state.raw<Link | null>(null);
	let problem = $state.raw<{ text: string; mayRetry: boolean } | null>(null);
	let isBusy = $state(false);
	let isForHr = $state(false);

	function readAddress() {
		const inAddress = takeSecretFromAddress();
		if (inAddress !== null) keepSecret(inAddress);
		if (inAddress !== null || !isRead) {
			secret = inAddress ?? keptSecret();
			link = null;
			problem = null;
		}
		isRead = true;
	}
	onMount(readAddress);

	const mustAsk = $derived(session.status === 'loggedIn' && secret !== null && link === null && problem === null);
	$effect(() => {
		if (mustAsk) void ask();
	});

	async function ask() {
		await attempt(async () => {
			const answer = await session.send<Link>('POST', '/volunteer/read-link', { secret });
			if (answer.already_connected) return leave();
			link = answer;
		});
	}
	async function accept() {
		await attempt(async () => {
			const answer = await session.send<{ waits_for_hr: boolean }>('POST', '/volunteer/use-link', { secret });
			if (!answer.waits_for_hr) return leave();
			forgetSecret();
			isForHr = true;
		});
	}
	async function leave() {
		forgetSecret();
		await goto(VOLUNTEER_PATH, { replaceState: true });
	}

	async function attempt(action: () => Promise<void>) {
		if (isBusy) return;
		isBusy = true;
		problem = null;
		try {
			await action();
		} catch (cause) {
			const isOver = cause instanceof ApiError && ['invalid_link', 'account_in_use'].includes(cause.code ?? '');
			if (isOver) forgetSecret();
			problem = { text: cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.', mayRetry: !isOver };
		} finally {
			isBusy = false;
		}
	}
</script>

<svelte:window onhashchange={readAddress} />
<svelte:head>
	<title>Seu link - {site.name}</title>
	<meta name="robots" content="noindex" />
</svelte:head>

<div class="page">
	{#if !isRead || (secret !== null && (session.status === 'loading' || (session.status === 'loggedIn' && link === null && problem === null)))}
		<p class="waiting" role="status">Abrindo o seu link…</p>
	{:else if secret === null}
		<h1>Este link está incompleto</h1>
		<p>Abra de novo o link do e-mail, ou continue sem ele.</p>
		<p class="actions"><a class="button" href={VOLUNTEER_PATH}>Ir para Voluntários</a></p>
	{:else if session.status === 'loggedOut'}
		<h1>Falta entrar na sua conta</h1>
		<p>O seu link está guardado nesta aba. Entre com a sua conta do fórum, ou crie uma, para continuar.</p>
		<p class="actions"><a class="button primary" href={loginAddress(HERE)}>Entrar</a></p>
	{:else if session.status === 'unavailable'}
		<h1>Sem conexão com o servidor</h1>
		<p class="actions"><button type="button" class="button" onclick={() => session.ask()}>Tentar de novo</button></p>
	{:else if problem !== null}
		<h1>Não foi possível usar este link</h1>
		<Notice kind="danger" title={problem.text} />
		<div class="actions">
			{#if problem.mayRetry}<button type="button" class="button primary" onclick={() => (link === null ? ask() : accept())}>Tentar de novo</button>{/if}
			<a class="button" href={VOLUNTEER_PATH}>Ir para Voluntários</a>
		</div>
		{#if !problem.mayRetry}<p class="note">Lá você pode pedir um link novo, em "Já fui voluntário".</p>{/if}
	{:else if isForHr}
		<h1>Obrigado, ficou anotado</h1>
		<p>Você tem dois cadastros. O RH de voluntários vai conferir e juntar os dois. Até lá, continue usando este.</p>
		<p class="actions"><a class="button primary" href={VOLUNTEER_PATH}>Ir para Voluntários</a></p>
	{:else if link !== null}
		<h1>{link.event_name === null ? 'Este link' : 'Este convite'} foi enviado para {link.first_name}</h1>
		{#if link.event_name !== null}<p>É um convite para ser voluntário em: {link.event_name}.</p>{/if}
		<p>
			Você está usando a conta do fórum <strong>{session.user?.username}</strong>.
			{#if link.has_record}Ela já tem um cadastro. Se o de {link.first_name} também é seu, continue: os dois viram um só.{:else}Se continuar, esta conta fica ligada ao cadastro de {link.first_name}.{/if}
		</p>
		<div class="actions">
			<button type="button" class="button primary" disabled={isBusy} onclick={accept}>Sou eu, continuar</button>
			<a class="button" href="{loginAddress(HERE)}&trocar=1">Usar outra conta</a>
			<button type="button" class="button quiet" disabled={isBusy} onclick={leave}>Não sou eu</button>
		</div>
	{/if}
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-3);
		overflow-wrap: anywhere;
		font: 700 28px/34px var(--font-display);
	}
	p + p {
		margin-top: var(--space-2);
	}
	strong {
		overflow-wrap: anywhere;
	}
	.waiting,
	.note {
		color: var(--ink-muted);
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		margin: var(--space-6) 0 var(--space-3);
	}
</style>
