<!--
	Which event is being set up: the one in the address (?evento=3) or, without
	it, the newest. All its sign-ups come together.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { chooseSetupEvent, setupAddress, type SetupEvent } from './setup.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { title, label = 'Evento', program, isStep = true, children }: { title: string; /** Of the choice. */ label?: string; program: ManagedProgram; /** Has a way back to the page with everything. */ isStep?: boolean; children: Snippet<[SetupEvent]> } = $props();

	type Answer = { events: SetupEvent[] };
	const screen = loadScreen<Answer>(() => `${API}/setup/events?prog=${program.id}`);
	const asked = $derived(browser ? page.url.searchParams.get('evento') : null);

	async function change(select: HTMLSelectElement) {
		await goto(`${page.url.pathname}?prog=${program.id}&evento=${select.value}`, { reset: false });
		// Whoever has something to save may have decided to stay: the list says where they are.
		const now = chooseSetupEvent(screen.data?.events ?? [], asked);
		if (now !== undefined) select.value = String(now.id);
	}
</script>

<h1>{title}</h1>
<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children({ events }: Answer)}
		{@const event = chooseSetupEvent(events, asked)}
		{#if events.length > 0}
			<div class="top">
				<label>
					<span>{label}</span>
					<select class="input" value={event?.id} onchange={(change_) => change(change_.currentTarget)}>
						{#each events as { id, name } (id)}<option value={id}>{name}</option>{/each}
					</select>
				</label>
				{#if isStep && event !== undefined}<a href={setupAddress(program.id, event.id)}>Voltar ao evento</a>{/if}
			</div>
		{/if}
		{#if events.length === 0}
			<p>Ainda não há evento para copiar. O primeiro de um programa é criado por arquivo: fale com quem cuida do sistema.</p>
		{:else if event === undefined}
			<Notice kind="warn" title="Este evento não existe, ou não é deste programa">Escolha outro acima.</Notice>
		{:else}
			{#key event.id}{@render inside(event)}{/key}
		{/if}
	{/snippet}
</LoadedPage>

{#snippet inside(event: SetupEvent)}{@render children(event)}{/snippet}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	.top {
		display: flex;
		flex-wrap: wrap;
		align-items: end;
		gap: var(--space-2) var(--space-6);
		margin-bottom: var(--space-6);
	}
	label {
		display: grid;
		flex: 1 1 280px;
		max-width: 480px;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	a {
		display: inline-flex;
		align-items: center;
		min-height: var(--size-touch);
		color: var(--link);
	}
</style>
