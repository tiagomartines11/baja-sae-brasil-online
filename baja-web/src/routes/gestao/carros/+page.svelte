<!-- The cars of an event: /gestao/carros?evt=26BR (lib/screens/carros/place.ts has the rest of the address) -->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import AddManyPage from '#lib/screens/carros/AddManyPage.svelte';
	import CarsPage from '#lib/screens/carros/CarsPage.svelte';
	import OneCar from '#lib/screens/carros/OneCar.svelte';
	import { carIn, eventIn, isAddingMany } from '#lib/screens/carros/place.ts';
	import NeedsLogin from '#lib/screens/fila/components/NeedsLogin.svelte';
	import { FRONT_PAGE_PATH } from '#lib/site/navigation.ts';

	// What comes after "?" does not exist while the pages are being built.
	const parameters = $derived(browser ? page.url.searchParams : null);
	const event = $derived(parameters && eventIn(parameters));
	const car = $derived(parameters && carIn(parameters));
</script>

<svelte:head><title>Carros do evento - {site.name}</title></svelte:head>

<div class="page">
	<NeedsLogin title="Carros do evento">
		{#if parameters === null || event === null}
			<Notice kind="warn" title="Falta dizer qual é o evento">O endereço está incompleto. <a href={FRONT_PAGE_PATH}>Ir para o Início</a></Notice>
		{:else if car !== null}
			{#key `${event}/${car}`}<OneCar {event} number={car} />{/key}
		{:else if isAddingMany(parameters)}
			{#key event}<AddManyPage {event} />{/key}
		{:else}
			{#key event}<CarsPage {event} />{/key}
		{/if}
	</NeedsLogin>
</div>

<style>
	.page {
		max-width: var(--size-content);
		margin: 0 auto;
	}
	.page :global(.notice a) {
		color: var(--link);
	}
</style>
