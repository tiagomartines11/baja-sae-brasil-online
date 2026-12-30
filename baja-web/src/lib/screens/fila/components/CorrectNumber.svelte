<!-- One number: calling it out of turn, or putting a mistake right. -->
<script lang="ts">
	import type { QueueStatus } from '#lib/api/appClient.ts';
	import { corrections, isOpen, type ManagedNumber } from '../managing.ts';
	import { STATUS_NAMES } from '../texts.ts';

	let {
		number,
		current,
		why,
		isOff,
		onshow,
		onchoose,
		onnotify,
		onclose
	}: {
		/** The number as it was when the window opened: what the buttons act on. */
		number: ManagedNumber;
		/** The number as it is now. */
		current: ManagedNumber;
		/** The last thing that happened to it. */
		why: string;
		isOff: boolean;
		onshow: (current: ManagedNumber) => void;
		onchoose: (to: QueueStatus) => void;
		onnotify: () => void;
		onclose: () => void;
	} = $props();

	const hasChanged = $derived(current.seen !== number.seen);
</script>

<p class="team">{number.team ?? ''}</p>
<p class="now" role="status">{hasChanged ? `Acabou de mudar: ${why}.` : `Agora: ${STATUS_NAMES[number.status]}`}</p>
<div class="choices">
	{#each corrections(number.status) as { to, label } (to)}
		<button type="button" class="button" disabled={isOff || hasChanged} onclick={() => onchoose(to)}>{label}</button>
	{/each}
	{#if isOpen(number.status)}
		<button type="button" class="button" disabled={isOff || hasChanged} onclick={onnotify}>Avisar no celular</button>
	{/if}
</div>
<div class="end">
	<button type="button" class="button quiet" onclick={onclose}>Fechar</button>
	<!-- Last, because it appears by itself: "Fechar" stays under the finger. -->
	{#if hasChanged}<button type="button" class="button primary" onclick={() => onshow(current)}>Ver como está agora</button>{/if}
</div>

<style>
	.team {
		font: 600 17px/24px var(--font-data);
	}
	.now {
		min-height: 48px;
		color: var(--ink-muted);
	}
	.choices {
		display: grid;
		grid-template-columns: 1fr 1fr;
		gap: var(--space-3);
	}
	.button {
		min-height: var(--size-touch);
	}
	.end {
		display: grid;
		gap: var(--space-2);
		margin-top: var(--space-4);
	}
</style>
