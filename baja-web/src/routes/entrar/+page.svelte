<!--
	The login page.

	  ?para=/resultados?evt=26BR   where to go afterwards (a page of the app)
	  ?janela=1                    this is the second window, opened over a page
	                               whose session ended (SessionDialog.svelte)
	  ?trocar=1                    show the form although somebody is logged in
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount } from 'svelte';
	import { goto } from '$app/navigation';
	import NewcomerSteps from '#lib/screens/voluntarios/components/NewcomerSteps.svelte';
	import LoginForm from '#lib/session/LoginForm.svelte';
	import { isForVolunteers, rememberTrip, tripFromAddress, type LoginTrip } from '#lib/session/loginTrip.ts';
	import { session } from '#lib/session/session.svelte.ts';

	let trip = $state.raw<LoginTrip | null>(null);
	let isSwitching = $state(false);

	onMount(() => {
		const parameters = new URLSearchParams(location.search);
		trip = tripFromAddress(parameters);
		isSwitching = parameters.get('trocar') === '1';
		rememberTrip(trip);
	});

	// Already logged in, or "Lembrar-me" just brought the session back.
	$effect(() => {
		if (trip === null || isSwitching || session.status !== 'loggedIn') return;
		// replaceState: "back" must not return to a login page that jumps forward.
		goto(trip.isSecondWindow ? '/entrar/retorno' : trip.wanted, { replaceState: true });
	});

	const intro = $derived(
		trip?.isSecondWindow
			? 'O que você digitou continua na outra janela. Entre aqui e volte para ela.'
			: 'Use o mesmo usuário e senha do fórum.'
	);
</script>

<svelte:head><title>Entrar - {site.name}</title></svelte:head>

<LoginForm message={null} {intro}>{#if isForVolunteers(trip)}<NewcomerSteps />{/if}</LoginForm>
