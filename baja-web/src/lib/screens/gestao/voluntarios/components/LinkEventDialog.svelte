<!-- Links a round to an event of the site: its results, its days, its activities. Chosen from a list, whose first ones are the likely ones. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { linkableName, type LinkableEvents } from '../rounds.ts';
	import { API } from '../words.ts';

	let { program, round, onlinked, onclose }: { /** Its code. */ program: string; round: number; onlinked: () => void | Promise<void>; onclose: () => void } = $props();

	const id = $props.id();
	/** Null while they load. */
	let events = $state.raw<LinkableEvents['events'] | null>(null);
	let problem = $state('');
	let chosen = $state('');
	const linked = $derived(events?.find(({ is_linked }) => is_linked));

	onMount(async () => {
		try {
			events = (await session.get<LinkableEvents>(`${API}/round/event?prog=${program}&round=${round}`)).events;
		} catch {
			problem = 'Não foi possível carregar os eventos. Feche e abra de novo.';
		}
	});

	async function send() {
		if (chosen === '') throw new ApiError('Escolha o evento.', 0, null);
		await session.send<LinkableEvents>('POST', `${API}/round/event?prog=${program}`, { round, seen: linked?.id ?? null, event: chosen });
		await onlinked();
	}
</script>

<ConfirmDialog title="A que evento do site esta rodada pertence?" confirmLabel="Vincular" confirm={send} {onclose}>
	<div>
		<label for="{id}-event">Evento</label>
		<select id="{id}-event" class="input" bind:value={chosen} disabled={events === null}>
			<option value="" disabled>{events === null ? problem || 'Carregando…' : events.length === 0 ? 'Nenhum evento deste programa' : 'Escolha na lista'}</option>
			{#each events ?? [] as event (event.id)}
				<option value={event.id} disabled={event.is_linked}>{linkableName(event)}{event.is_linked ? ' (o de agora)' : ''}</option>
			{/each}
		</select>
	</div>
	<p>Dá para trocar até o resultado ser publicado.</p>
</ConfirmDialog>

<style>
	div {
		display: grid;
		gap: var(--space-1);
	}
	select {
		width: 100%;
	}
</style>
