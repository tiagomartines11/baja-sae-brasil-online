<!-- What is missing before a selection can run. The event of the round is chosen right here. -->
<script lang="ts">
	import type { RoundOverview } from '../rounds.ts';
	import LinkEventButton from './LinkEventButton.svelte';

	let { missing, program, round, onlinked }: { missing: RoundOverview['missing']; /** Its code. */ program: string; round: number; /** Without it, only to read. */ onlinked?: () => void | Promise<void> } = $props();

	/** Where the line of the event was, once it is linked: it stays there, so that the others do not move up. */
	let linkedAt = $state<number | null>(null);
	const lines = $derived(linkedAt === null || missing.some(({ about }) => about === 'event') ? missing : missing.toSpliced(linkedAt, 0, { text: 'Evento vinculado.', about: 'event' }));

	async function linked() {
		linkedAt ??= missing.findIndex(({ about }) => about === 'event');
		await onlinked?.();
	}
</script>

<section aria-labelledby="missing">
	<h2 id="missing">Antes de rodar a seleção</h2>
	<ul>
		{#each lines as { text, about } (about ?? text)}
			<li>
				{text}
				{#if about === 'event' && onlinked !== undefined}<div><LinkEventButton {program} {round} label={linkedAt === null ? 'Escolher o evento' : 'Trocar o evento'} onlinked={linked} /></div>{/if}
			</li>
		{/each}
	</ul>
</section>

<style>
	h2 {
		font: 600 18px/28px var(--font-data);
	}
	ul {
		margin: var(--space-2) 0 0;
		padding-left: var(--space-6);
	}
	div {
		margin: var(--space-2) 0;
	}
</style>
