<!--
	/voluntarios/parar#<secret>: "stop inviting me", from an e-mail, without
	logging in. Opening the page changes nothing: mail programs open links by
	themselves to check them. Only the button does.
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount } from 'svelte';
	import { callApp } from '#lib/api/appClient.ts';
	import { ApiError } from '#lib/api/client.ts';
	import { takeSecretFromAddress } from '#lib/screens/voluntarios/linkSecret.ts';

	let secret = $state<string | null>(null);
	let step = $state<'reading' | 'asking' | 'sending' | 'done'>('reading');
	let error = $state('');

	function readAddress() {
		const inAddress = takeSecretFromAddress();
		if (inAddress === null && step !== 'reading') return;
		secret = inAddress;
		step = 'asking';
		error = '';
	}
	onMount(readAddress);

	async function stop() {
		step = 'sending';
		error = '';
		try {
			await callApp('/volunteer/stop', { method: 'POST', body: { secret } });
			step = 'done';
		} catch (cause) {
			error = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
			step = 'asking';
		}
	}
</script>

<svelte:window onhashchange={readAddress} />
<svelte:head>
	<title>Parar de receber convites - {site.name}</title>
	<meta name="robots" content="noindex" />
</svelte:head>

<div class="page">
	{#if step === 'done'}
		<h1>Pronto</h1>
		<p role="status">Você não recebe mais convites para ser voluntário. Se tiver uma vaga em um evento, as mensagens sobre ela continuam chegando.</p>
		<p>Mudou de ideia? Volte a receber em <a href="/meus-dados">Meus dados</a>.</p>
	{:else if step !== 'reading' && secret === null}
		<h1>Este link está incompleto</h1>
		<p>Abra de novo o link do e-mail. Se tiver uma conta, você também pode parar em <a href="/meus-dados">Meus dados</a>.</p>
	{:else if step !== 'reading'}
		<h1>Parar de receber convites?</h1>
		<p>Não vamos mais convidar você por e-mail para ser voluntário. O seu cadastro continua como está.</p>
		<!-- Always the same height, so that a message does not push the button. -->
		<p class="error" role="alert">{error}</p>
		<button type="button" class="button primary" disabled={step === 'sending'} onclick={stop}>Parar de receber</button>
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
	p + p {
		margin-top: var(--space-2);
	}
	a {
		color: var(--link);
	}
	.error {
		min-height: 48px;
		color: var(--danger);
	}
</style>
