<!--
	Where the forum sends the browser after a login, always this one page.
	/entrar kept what the person wanted (loginTrip.ts).

	  logged in           on to the page they wanted
	  in a second window  "Pronto", they can close it
	  ?error=<code>       the form again, saying what went wrong
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount } from 'svelte';
	import { goto } from '$app/navigation';
	import NewcomerSteps from '#lib/screens/voluntarios/components/NewcomerSteps.svelte';
	import LoginForm from '#lib/session/LoginForm.svelte';
	import { COOKIES_REFUSED, loginMessage } from '#lib/session/loginMessages.ts';
	import { currentTrip, forgetTrip, isForVolunteers, type LoginTrip } from '#lib/session/loginTrip.ts';
	import { session } from '#lib/session/session.svelte.ts';

	let errorCode = $state<string | null>(null);
	let trip = $state.raw<LoginTrip | null>(null);
	let isRead = $state(false);

	onMount(() => {
		errorCode = new URLSearchParams(location.search).get('error');
		trip = currentTrip();
		isRead = true;
	});

	const isIn = $derived(isRead && errorCode === null && session.status === 'loggedIn');
	const isSecondWindow = $derived(trip?.isSecondWindow === true);

	$effect(() => {
		if (!isIn) return;
		session.announceLogin();
		if (isSecondWindow) return;
		const wanted = trip?.wanted ?? '/';
		forgetTrip();
		goto(wanted, { replaceState: true });
	});

	const message = $derived.by(() => {
		if (errorCode !== null) return loginMessage(errorCode);
		// Sent back without an error, and still nobody: the browser threw the
		// forum's cookies away.
		return trip !== null && session.status === 'loggedOut' ? COOKIES_REFUSED : null;
	});
	// Until it is known who came back, neither the form nor "Pronto" is right.
	const showsForm = $derived(isRead && (errorCode !== null || session.status === 'loggedOut' || session.status === 'unavailable'));
</script>

<svelte:head><title>Entrar - {site.name}</title></svelte:head>

{#if showsForm}
	<LoginForm {message} intro="Use o mesmo usuário e senha do fórum.">{#if isForVolunteers(trip)}<NewcomerSteps />{/if}</LoginForm>
{:else if isIn && isSecondWindow}
	<section role="status">
		<h1>Pronto, {session.user?.username}</h1>
		<p>Você já pode fechar esta janela e continuar na outra.</p>
	</section>
{:else}
	<p class="waiting" role="status">Entrando…</p>
{/if}

<style>
	section,
	.waiting {
		width: min(400px, 100%);
		margin: var(--space-12) auto 0;
	}
	h1 {
		margin-bottom: var(--space-2);
		overflow-wrap: anywhere;
		font: 700 32px/40px var(--font-display);
	}
	.waiting {
		color: var(--ink-muted);
	}
</style>
