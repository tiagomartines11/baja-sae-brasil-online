<!--
	Which event a page is about: the one in the address (?evento=3) or, without
	it, the newest. Its number says nothing about anybody.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { API, type ManagedEvent, type ManagedProgram } from './words.ts';

	let { title, program, children }: { title: string; program: ManagedProgram; children: Snippet<[ManagedEvent]> } = $props();

	type Answer = { events: ManagedEvent[] };
	const screen = loadScreen<Answer>(() => `${API}/events?prog=${program.id}`);
	const asked = $derived(browser ? page.url.searchParams.get('evento') : null);
</script>

<h1>{title}</h1>
<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children({ events }: Answer)}
		{@const event = asked === null ? events[0] : events.find(({ id }) => String(id) === asked)}
		{#if events.length > 0}
			<label>
				<span>Evento</span>
				<select class="input" value={event?.id} onchange={(change) => goto(`${page.url.pathname}?prog=${program.id}&evento=${change.currentTarget.value}`, { reset: false })}>
					{#each events as { id, name } (id)}<option value={id}>{name}</option>{/each}
				</select>
			</label>
		{/if}
		{#if events.length === 0}
			<p>Ainda não há evento com inscrição de voluntários.</p>
		{:else if event === undefined}
			<Notice kind="warn" title="Este evento não existe, ou não é deste programa">Escolha outro acima.</Notice>
		{:else}
			{#key event.id}{@render inside(event)}{/key}
		{/if}
	{/snippet}
</LoadedPage>

{#snippet inside(event: ManagedEvent)}{@render children(event)}{/snippet}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	label {
		display: grid;
		max-width: 480px;
		margin-bottom: var(--space-6);
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
</style>
