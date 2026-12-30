<!--
	At the end of the screen while somebody marks who came: what is saved and
	what is not. Always there and always as tall, so it covers nothing by surprise.
-->
<script lang="ts">
	import { outbox } from '#lib/attendance/outbox.svelte.ts';
	import { keyOf } from '#lib/attendance/pendingMarks.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { clockLabel, dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { barLine, markName } from '../attendance.ts';
	import type { AttendanceBoard } from '../attendanceBoard.svelte.ts';

	let { board }: { board: AttendanceBoard } = $props();
	const [toChoose, refused] = $derived([outbox.toChoose, outbox.refused]);
	const line = $derived(barLine({
		unsent: outbox.unsent.length, held: toChoose.length + refused.length, status: outbox.status, hasNoSession: session.problem !== null, isKept: outbox.isKept,
		savedAt: outbox.savedAt === null ? null : clockLabel(outbox.savedAt)
	}));
	let isOpen = $state(false);
	/** Without a list that has them, there is no name: the phone keeps only codes. */
	const about = (place: Parameters<typeof keyOf>[0]) => {
		const found = board.find(keyOf(place));
		return `${found === null ? 'Alguém que não está nas listas abertas' : `${found.person}, ${found.activity}`}, ${dayLabel(place.day)}`;
	};
</script>

<div class="bar" class:warning={line.isWarning}>
	<p role="status">{line.text}</p>
	{#if line.action === 'retry'}<button type="button" class="button" onclick={() => outbox.sendNow()}>Tentar agora</button>
	{:else if line.action === 'login'}<button type="button" class="button" onclick={() => (session.isDialogOpen = true)}>Entrar</button>
	{:else if line.action === 'held'}<button type="button" class="button" onclick={() => (isOpen = true)}>Ver</button>{/if}
</div>

{#if isOpen}
	<ConfirmDialog title="Marcas que não foram salvas" cancelLabel="Fechar" errorLines={0} onclose={() => (isOpen = false)}>
		{#if toChoose.length + refused.length === 0}<p>Não falta nenhuma.</p>{/if}
		{#each toChoose as one (keyOf(one))}
			{@const held = outbox.held[keyOf(one)]}
			{@const theirs = held?.kind === 'choose' ? held.theirs : null}
			<div class="held">
				<p><strong>{about(one)}</strong><br />Já havia outra marca. Qual fica?</p>
				<button type="button" class="button" onclick={() => outbox.choose(one, false)}>{markName(theirs?.mark ?? null)}{theirs?.by == null ? ', a que está salva' : `, de ${theirs.by}`}</button>
				<button type="button" class="button" onclick={() => outbox.choose(one, true)}>{markName(one.mark)}, a sua</button>
			</div>
		{/each}
		{#each refused as one (keyOf(one))}
			<div class="held">
				<p><strong>{about(one)}</strong><br />Você marcou: {markName(one.mark)}. {one.reason}</p>
				<button type="button" class="button" onclick={() => outbox.discard([one])}>Descartar esta marca</button>
			</div>
		{/each}
	</ConfirmDialog>
{/if}

<style>
	.bar {
		position: sticky;
		z-index: 1;
		bottom: 0;
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		height: 80px;
		max-width: 640px;
		margin-top: var(--space-6);
		padding: 0 var(--space-4);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control) var(--radius-control) 0 0;
		background: var(--surface-raised);
		font-size: 15px;
		line-height: 20px;
	}
	/* From the top: in the middle, a second line would move the first. */
	.bar p {
		align-self: flex-start;
		margin-top: 10px;
	}
	.warning {
		border-color: var(--warn);
		box-shadow: inset 0 3px 0 var(--warn);
	}
	.bar .button {
		flex: none;
	}
	.held {
		display: grid;
		gap: var(--space-2);
		padding: var(--space-3) 0;
		border-top: 1px solid var(--line);
	}
	.held p {
		overflow-wrap: anywhere;
	}
</style>
