<!--
	Which round a page is about: the one in the address (?rodada=12) or, without
	it, the newest whose result is not out. On the page of one step, the way back
	to all of them.

	With `menu`, all of that is in one line that opens: on a phone, what the page is
	for has to be on the first screen (DayScreen.svelte).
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

	let { title, program, isStep = true, hasChoice = true, menu, children }: { title: string; program: ManagedProgram; isStep?: boolean; /** False: the page is not about one round only. */ hasChoice?: boolean; /** The way to the other pages of the area, when ManagedPage left it to this one. */ menu?: Snippet; children: Snippet<[RoundHead]> } = $props();

	type Answer = { rounds: RoundHead[] };
	const screen = loadScreen<Answer>(() => `${API}/rounds?prog=${program.id}`);
	const asked = $derived(browser ? page.url.searchParams.get('rodada') : null);
	const here = $derived(chooseRound(screen.data?.rounds ?? [], asked));

	async function change(select: HTMLSelectElement) {
		await goto(`${page.url.pathname}?prog=${program.id}&rodada=${select.value}`, { reset: false });
		// Whoever has something to save may have decided to stay: the list says where they are.
		const now = chooseRound(screen.data?.rounds ?? [], asked);
		if (now !== undefined) select.value = String(now.id);
	}
</script>

{#if menu === undefined}
	<h1>{title}</h1>
{:else}
	<details>
		<summary>
			<span class="what"><h1>{title}</h1><span class="round">{here === undefined ? '' : roundName(here)}</span></span>
			<span class="opens">Rodada e menu</span>
		</summary>
		{@render menu()}
		{#if screen.data !== null}{@render choice(screen.data.rounds, here)}{/if}
	</details>
{/if}
<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children({ rounds }: Answer)}
		{@const round = chooseRound(rounds, asked)}
		{#if menu === undefined}{@render choice(rounds, round)}{/if}
		{#if rounds.length === 0}
			<p>Ainda não há evento com inscrição de voluntários.</p>
		{:else if round === undefined}
			<Notice kind="warn" title="Esta rodada não existe, ou não é deste programa">Escolha outra acima.</Notice>
		{:else}
			{#key round.id}{@render inside(round)}{/key}
		{/if}
	{/snippet}
</LoadedPage>

{#snippet choice(rounds: RoundHead[], round: RoundHead | undefined)}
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
{/snippet}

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
	summary {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		height: 48px;
		cursor: pointer;
		list-style: none;
	}
	summary::-webkit-details-marker {
		display: none;
	}
	.what {
		min-width: 0;
	}
	summary h1 {
		margin: 0;
		font-size: 24px;
		line-height: 28px;
	}
	/* One line whatever its name: the whole name is in the list that opens. */
	.round {
		display: block;
		height: 20px;
		overflow: hidden;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.opens {
		flex: none;
		color: var(--link);
		font-size: 15px;
	}
	.opens::after {
		content: ' ▾' / '';
	}
	details[open] .opens::after {
		content: ' ▴' / '';
	}
</style>
