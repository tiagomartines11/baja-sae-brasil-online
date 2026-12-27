<!--
	Which round a page is about: the one in the address (?rodada=12) or, without
	it, the newest whose result is not out. On the page of one step, the way back
	to all of them.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { chooseRound, roundAddress, roundName, type RoundHead } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { title, program, isStep = true, hasChoice = true, children }: { title: string; program: ManagedProgram; isStep?: boolean; /** False: the page is not about one round only. */ hasChoice?: boolean; children: Snippet<[RoundHead]> } = $props();

	type Answer = { rounds: RoundHead[] };
	const screen = loadScreen<Answer>(() => `${API}/rounds?prog=${program.id}`);
	const asked = $derived(browser ? page.url.searchParams.get('rodada') : null);

	async function change(select: HTMLSelectElement) {
		await goto(`${page.url.pathname}?prog=${program.id}&rodada=${select.value}`, { reset: false });
		// Whoever has something to save may have decided to stay: the list says where they are.
		const now = chooseRound(screen.data?.rounds ?? [], asked);
		if (now !== undefined) select.value = String(now.id);
	}
</script>

<h1>{title}</h1>
<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children({ rounds }: Answer)}
		{@const round = chooseRound(rounds, asked)}
		{#if hasChoice && rounds.length > 0}
			<div class="top">
				<label>
					<span>Rodada</span>
					<select class="input" value={round?.id} onchange={(event) => change(event.currentTarget)}>
						{#each rounds as item (item.id)}<option value={item.id}>{roundName(item)}</option>{/each}
					</select>
				</label>
				{#if isStep && round !== undefined}<a href={roundAddress(program.id, round.id)}>Todos os passos</a>{/if}
			</div>
		{/if}
		{#if rounds.length === 0}
			<p>Ainda não há evento com inscrição de voluntários.</p>
		{:else if round === undefined}
			<Notice kind="warn" title="Esta rodada não existe, ou não é deste programa">Escolha outra acima.</Notice>
		{:else}
			{#key round.id}{@render inside(round)}{/key}
		{/if}
	{/snippet}
</LoadedPage>

{#snippet inside(round: RoundHead)}{@render children(round)}{/snippet}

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
