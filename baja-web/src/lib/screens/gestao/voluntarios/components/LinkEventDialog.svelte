<!--
	Links a round to an event of the site: its results, its days, its activities.
	Chosen from a list, whose first ones are the likely ones. With "whole", every
	part of the event being set up is linked at once.
-->
<script lang="ts">
	import { onMount } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import type { components } from '#lib/api/app-api.d.ts';
	import { linkableName, notFoundLine, type LinkableEvents } from '../rounds.ts';
	import type { SetupOverview } from '../setup.ts';
	import { API } from '../words.ts';

	let { program, round, whole = null, onlinked, onclose }: { /** Its code. */ program: string; round: number; /** Any sign-up of the event. The list is the one of "round". */ whole?: number | null; /** Of one part. */ onlinked?: () => void | Promise<void>; /** @param now the whole event after it; null: nothing changed, or it was of one part */ onclose: (now: SetupOverview | null) => void } = $props();

	const id = $props.id();
	/** Null while they load. */
	let events = $state.raw<LinkableEvents['events'] | null>(null);
	let problem = $state('');
	let chosen = $state('');
	/** What found no match: HR reads it before the window closes. */
	let receipt = $state('');
	let news: SetupOverview | null = null;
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
		if (whole !== null) {
			const { overview, not_found } = await session.send<components['schemas']['SetupLinked']>('POST', `${API}/setup/link?prog=${program}`, { event: whole, linked_event: chosen });
			receipt = notFoundLine(not_found) || 'Vinculado.';
			news = overview;
			return;
		}
		const { not_found } = await session.send<components['schemas']['LinkedEvent']>('POST', `${API}/round/event?prog=${program}`, { round, seen: linked?.id ?? null, event: chosen });
		receipt = notFoundLine(not_found);
		if (receipt === '') await onlinked?.();
	}
</script>

<ConfirmDialog
	title={whole === null ? 'A que evento do site esta rodada pertence?' : 'Qual é este evento no site?'}
	confirmLabel="Vincular"
	confirm={send}
	{receipt}
	onclose={() => {
		if (receipt !== '') void onlinked?.();
		onclose(news);
	}}
>
	<div>
		<label for="{id}-event">Evento</label>
		<select id="{id}-event" class="input" bind:value={chosen} disabled={events === null}>
			<option value="" disabled>{events === null ? problem || 'Carregando…' : events.length === 0 ? 'Nenhum evento deste programa' : 'Escolha na lista'}</option>
			{#each events ?? [] as event (event.id)}
				<option value={event.id} disabled={event.is_linked}>{linkableName(event)}{event.is_linked ? ' (o de agora)' : ''}</option>
			{/each}
		</select>
	</div>
	<p>Dá para trocar até o resultado ser publicado. Cada atividade é ligada à prova ou fila que tem o mesmo código lá.</p>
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
