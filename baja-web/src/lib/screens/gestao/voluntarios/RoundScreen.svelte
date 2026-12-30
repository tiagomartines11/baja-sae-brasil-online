<!-- The steps of a selection, in order: where each one stands, and what is missing before it can run. -->
<script lang="ts">
	import Notice from '#lib/components/Notice.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import { dayRange } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import MissingBeforeSelection from './components/MissingBeforeSelection.svelte';
	import { roundAddress, stepsOf, type RoundHead, type RoundOverview } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const address = $derived(`${API}/round?prog=${program.id}&round=${round.id}`);
	const screen = loadScreen<RoundOverview>(() => address);
	const reload = async () => void (screen.data = await session.get<RoundOverview>(address));
</script>

<p class="when">{dayRange(round.from, round.to)}</p>
<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children(data: RoundOverview)}
		<ol>
			{#each stepsOf(data) as step (step.name)}
				<li>
					<div>
						<h2><a href={roundAddress(program.id, round.id, step.page)}>{step.name}</a></h2>
						<p>{step.text}</p>
					</div>
					<StatusFlag kind={step.flag} text={step.state} />
				</li>
			{/each}
		</ol>
		{#if data.published_at === null}
			{#if data.missing.length === 0}
				<Notice title="Nada falta para rodar a seleção" />
			{:else}
				<MissingBeforeSelection missing={data.missing} program={program.id} round={round.id} onlinked={program.may_prepare ? reload : undefined} />
			{/if}
		{/if}
	{/snippet}
</LoadedPage>

<style>
	.when {
		margin-bottom: var(--space-4);
		color: var(--ink-muted);
	}
	ol {
		max-width: 760px;
		margin: 0 0 var(--space-8);
		padding: 0;
		list-style: none;
		counter-reset: step;
	}
	ol li {
		display: flex;
		flex-wrap: wrap;
		align-items: start;
		justify-content: space-between;
		gap: var(--space-2) var(--space-4);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
		counter-increment: step;
	}
	ol li > div {
		flex: 1 1 260px;
		padding-left: var(--space-8);
	}
	h2 {
		font: 600 18px/28px var(--font-data);
	}
	ol h2::before {
		float: left;
		margin-left: calc(-1 * var(--space-8));
		color: var(--ink-muted);
		content: counter(step);
	}
	a {
		color: var(--link);
	}
	p {
		color: var(--ink-muted);
	}
</style>
