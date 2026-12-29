<!-- Notificações: /notificacoes, or /notificacoes?evt=26BR for one event's teams. -->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import { eventIn } from '#lib/screens/fila/place.ts';
	import NotificationsPage from '#lib/screens/notificacoes/NotificationsPage.svelte';

	// What comes after "?" does not exist while the pages are being built.
	const parameters = $derived(browser ? page.url.searchParams : null);
</script>

<svelte:head><title>Notificações - {site.name}</title></svelte:head>

<div class="page">
	{#if parameters !== null}
		<NotificationsPage evt={eventIn(parameters)} fromOldAddress={parameters.get('antigas') === '1'} />
	{:else}
		<h1>Notificações</h1>
	{/if}
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
</style>
