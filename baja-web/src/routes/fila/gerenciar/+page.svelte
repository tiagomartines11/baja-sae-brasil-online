<!-- Managing a queue: /fila/gerenciar?evt=26BR&fila=2 -->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import ManagedQueue from '#lib/screens/fila/components/ManagedQueue.svelte';
	import NeedsLogin from '#lib/screens/fila/components/NeedsLogin.svelte';
	import { managerAddress, queueIn, QUEUES_PATH } from '#lib/screens/fila/place.ts';

	// What comes after "?" does not exist while the pages are being built.
	const parameters = $derived(browser ? page.url.searchParams : null);
	const place = $derived(parameters && queueIn(parameters));
</script>

<svelte:head><title>Gerenciar fila - {site.name}</title></svelte:head>

<div class="page">
	<NeedsLogin title="Gerenciar fila">
		{#if place !== null}
			{#key managerAddress(place)}<ManagedQueue {place} />{/key}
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
	/* On a computer, the list and the history are beside the door. */
	@media (min-width: 1000px) {
		.page {
			max-width: 1400px;
		}
	}
	.page :global(.notice a) {
		color: var(--link);
	}
</style>
