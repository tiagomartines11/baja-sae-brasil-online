<!--
	The frame of the kitchen's pages. The caterer has none of HR's permissions,
	so this is not one of HR's pages: it asks which events' lists this person
	may read, and gives the page the one in the address (?rodada=12). Without
	it, the latest.
-->
<script lang="ts">
	import { site } from '#site';
	import type { Snippet } from 'svelte';
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import { dayRange } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { API, type Kitchen, type Kitchens } from './kitchen.ts';

	let { title, needsNaming = false, children }: {
		title: string;
		/** Only for who may read who wrote what. */
		needsNaming?: boolean;
		children: Snippet<[Kitchen]>;
	} = $props();

	const screen = loadScreen<Kitchens>(() => API);
	const asked = $derived(browser ? page.url.searchParams.get('rodada') : null);
</script>

<svelte:head><title>{title} - {site.name}</title></svelte:head>

<div class="page">
	<h1>{title}</h1>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver a lista da cozinha.">
		{#snippet children({ rounds }: Kitchens)}
			{@const mine = needsNaming ? rounds.filter(({ may_name }) => may_name) : rounds}
			{@const round = asked === null ? mine[0] : mine.find(({ id }) => String(id) === asked)}
			{#if mine.length > 1}
				<label class="no-print">
					<span>Evento</span>
					<select class="input" value={round?.id} onchange={(event) => goto(`?rodada=${event.currentTarget.value}`, { replaceState: true })}>
						{#each mine as { id, name, event_name } (id)}<option value={id}>{event_name}: {name}</option>{/each}
					</select>
				</label>
			{/if}
			{#if round === undefined}
				<Notice kind="warn" title="Não há lista para você aqui">A lista aparece depois que o resultado da seleção sai, para quem tem o papel. Se deveria ver uma, fale com a organização do evento.</Notice>
			{:else}
				<p class="which">{round.event_name}: {round.name}</p>
				<p>{dayRange(round.from, round.to)}</p>
				{#key round.id}{@render page_(round)}{/key}
			{/if}
		{/snippet}
	</LoadedPage>
</div>

{#snippet page_(round: Kitchen)}{@render children(round)}{/snippet}

<style>
	.page {
		max-width: var(--size-content);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	label {
		display: grid;
		max-width: 480px;
		margin-bottom: var(--space-3);
	}
	.which {
		font: 600 18px/28px var(--font-data);
	}
	/* On paper, only the list, in black: paper is white, also for who uses the dark theme. */
	@media print {
		.page {
			--ink: #000;
			--ink-muted: #333;
			--line: #888;
			color: #000;
		}
		.no-print {
			display: none;
		}
	}
</style>
