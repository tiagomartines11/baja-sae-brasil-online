<!-- One part of an event: which activities it has, and what it asks after the selection. -->
<script lang="ts">
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import SetupActivities from './components/SetupActivities.svelte';
	import SetupItems from './components/SetupItems.svelte';
	import { partOf, setupRoundAddress, type SetupEvent, type SetupRound } from './setup.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, event }: { program: ManagedProgram; event: SetupEvent } = $props();
	const parts = $derived(event.campaigns.flatMap((campaign) => campaign.rounds.map(({ id, name }) => ({ id, name: `${partOf(campaign.name, event.name)}: ${name}` }))));
	const asked = $derived(browser ? page.url.searchParams.get('rodada') : null);
	/** One of another event, or none: the first of this one. */
	const part = $derived(parts.find(({ id }) => String(id) === asked) ?? parts[0]);
	const screen = loadScreen<SetupRound>(() => (part === undefined ? null : `${API}/setup/round?prog=${program.id}&round=${part.id}`));

	async function change(select: HTMLSelectElement) {
		await goto(setupRoundAddress(program.id, event.id, Number(select.value)), { reset: false });
		select.value = String(part.id); // Whoever has something to save may have decided to stay.
	}
</script>

{#if part === undefined}
	<p>Este evento não tem nenhuma parte.</p>
{:else}
	<label class="part">
		<span>Parte</span>
		<select class="input" value={part.id} onchange={(chosen) => change(chosen.currentTarget)}>
			{#each parts as { id, name } (id)}<option value={id}>{name}</option>{/each}
		</select>
	</label>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children(round: SetupRound)}
			{#if !round.may_change}<Notice kind="info" title="As inscrições já foram abertas">Agora só o RH de voluntários muda as atividades e os itens.</Notice>{/if}
			<section>
				<h2>O que pedir depois da seleção</h2>
				<SetupItems program={program.id} {round} onsaved={(saved) => (screen.data = saved)} />
			</section>
			<section>
				<h2>Atividades</h2>
				<SetupActivities program={program.id} {round} onsaved={(saved) => (screen.data = saved)} />
			</section>
		{/snippet}
	</LoadedPage>
{/if}

<style>
	.part {
		display: grid;
		max-width: 480px;
		margin-bottom: var(--space-6);
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	section {
		max-width: 860px;
		padding: var(--space-4) 0 var(--space-8);
	}
	h2 {
		margin-bottom: var(--space-3);
		font: 600 20px/28px var(--font-data);
	}
</style>
