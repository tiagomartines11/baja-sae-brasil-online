<!-- A team's number: /fila/equipe?evt=26BR&fila=2&carro=7 -->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import NeedsLogin from '#lib/screens/fila/components/NeedsLogin.svelte';
	import TeamQueue from '#lib/screens/fila/components/TeamQueue.svelte';
	import { carIn, queueIn, QUEUES_PATH, teamAddress } from '#lib/screens/fila/place.ts';

	// What comes after "?" does not exist while the pages are being built.
	const parameters = $derived(browser ? page.url.searchParams : null);
	const place = $derived(parameters && queueIn(parameters));
	const car = $derived(parameters && carIn(parameters));
</script>

<svelte:head><title>Senha da equipe - {site.name}</title></svelte:head>

<div class="page">
	<NeedsLogin title="Senha da equipe">
		{#if place !== null && car !== null}
			{#key teamAddress(place, car)}<TeamQueue {place} {car} />{/key}
		{:else}
			<Notice kind="warn" title="Falta dizer qual é a fila">O endereço está incompleto. <a href={QUEUES_PATH}>Ver as minhas filas</a></Notice>
		{/if}
	</NeedsLogin>
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	.page :global(.notice a) {
		color: var(--link);
	}
</style>
