<!-- A queue, for everybody and for the big screen: /fila?evt=26BR&fila=2 -->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import PublicQueue from '#lib/screens/fila/components/PublicQueue.svelte';
	import { publicAddress, queueIn, QUEUES_PATH } from '#lib/screens/fila/place.ts';

	// What comes after "?" does not exist while the pages are being built.
	const parameters = $derived(browser ? page.url.searchParams : null);
	const place = $derived(parameters && queueIn(parameters));
</script>

<svelte:head><title>Fila - {site.name}</title></svelte:head>

<div class="page">
	{#if place !== null}
		{#key publicAddress(place)}<PublicQueue {place} />{/key}
	{:else if parameters !== null}
		<Notice kind="warn" title="Falta dizer qual é a fila">O endereço está incompleto. <a href={QUEUES_PATH}>Ver as filas</a></Notice>
	{/if}
</div>

<style>
	.page :global(.notice a) {
		color: var(--link);
	}
</style>
