<!--
	/perfil/email#<secret>: the link we send to an address somebody added to
	their profile. Opening it, with the account that asked, is all it takes:
	for any other account the server refuses.
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { PROFILE_PATH } from '#lib/screens/perfil/cards.ts';
	import { forgetSecret, keepSecret, keptSecret, takeSecretFromAddress } from '#lib/screens/voluntarios/linkSecret.ts';
	import { loginAddress } from '#lib/session/loginTrip.ts';
	import { session } from '#lib/session/session.svelte.ts';

	const HERE = '/perfil/email';
	let secret = $state<string | null>(null);
	let step = $state<'opening' | 'confirming' | 'done' | 'failed'>('opening');
	let problem = $state.raw<{ text: string; isLink: boolean } | null>(null);

	function readAddress() {
		const inAddress = takeSecretFromAddress();
		if (inAddress !== null) keepSecret(inAddress, 'email');
		else if (secret !== null) return; // The address was only cleaned.
		secret = inAddress ?? keptSecret('email');
		step = 'confirming';
	}
	onMount(readAddress);

	const mustConfirm = $derived(session.status === 'loggedIn' && secret !== null && step === 'confirming');
	$effect(() => {
		if (mustConfirm) void confirm();
	});

	async function confirm() {
		try {
			await session.send('POST', '/profile/email/confirm', { secret });
			forgetSecret('email');
			step = 'done';
		} catch (cause) {
			// The secret stays in this tab: with the right account the link still works.
			problem = { text: cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.', isLink: cause instanceof ApiError && cause.code === 'invalid_link' };
			step = 'failed';
		}
	}
</script>

<svelte:window onhashchange={readAddress} />
<svelte:head>
	<title>Confirmar e-mail - {site.name}</title>
	<meta name="robots" content="noindex" />
</svelte:head>

<div class="page">
	{#if step === 'done'}
		<h1>E-mail confirmado</h1>
		<p>Ele já está no seu perfil.</p>
		<p class="actions"><a class="button primary" href={PROFILE_PATH}>Ir para o meu perfil</a></p>
	{:else if step === 'failed' && problem !== null}
		<h1>Não foi possível confirmar o e-mail</h1>
		<Notice kind="danger" title={problem.text} />
		{#if problem.isLink}<p>Você está usando a conta do fórum <strong>{session.user?.username}</strong>.</p>{/if}
		<div class="actions">
			{#if problem.isLink}
				<a class="button primary" href="{loginAddress(HERE)}&trocar=1">Usar outra conta</a>
			{:else}
				<button type="button" class="button primary" onclick={() => (step = 'confirming')}>Tentar de novo</button>
			{/if}
			<a class="button" href={PROFILE_PATH}>Ir para o meu perfil</a>
		</div>
	{:else if step === 'confirming' && secret === null}
		<h1>Este link está incompleto</h1>
		<p>Abra de novo o link do e-mail, ou peça outro no seu perfil.</p>
		<p class="actions"><a class="button" href={PROFILE_PATH}>Ir para o meu perfil</a></p>
	{:else if session.status === 'loggedOut'}
		<h1>Falta entrar na sua conta</h1>
		<p>Entre com a conta do fórum em que você pediu para adicionar este e-mail.</p>
		<p class="actions"><a class="button primary" href={loginAddress(HERE)}>Entrar</a></p>
	{:else if session.status === 'unavailable'}
		<h1>Sem conexão com o servidor</h1>
		<p class="actions"><button type="button" class="button" onclick={() => session.ask()}>Tentar de novo</button></p>
	{:else}
		<p class="waiting" role="status">Confirmando o seu e-mail…</p>
	{/if}
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-3);
		font: 700 28px/34px var(--font-display);
	}
	strong {
		overflow-wrap: anywhere;
	}
	.waiting {
		color: var(--ink-muted);
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		margin: var(--space-6) 0 var(--space-3);
	}
</style>
