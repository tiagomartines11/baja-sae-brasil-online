<!-- Lets one person sign up for an event that is not for them. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, AUDIENCE, type ManagedEvent, type ManagedProgram, type Registration } from '../words.ts';

	let { program, record, ondone, onclose }: { program: ManagedProgram; record: Registration; ondone: (eventName: string) => void; onclose: () => void } = $props();
	/** Those that are for somebody in particular, and not over. Null while they come. */
	let events = $state.raw<ManagedEvent[] | null>(null);
	let problem = $state('');
	let chosen = $state('');
	let reason = $state('');

	onMount(async () => {
		try {
			const answer = await session.get<{ events: ManagedEvent[] }>(`${API}/events?prog=${program.id}`);
			events = answer.events.filter(({ audience, state }) => audience !== 'todos' && state !== 'encerrada');
		} catch (cause) {
			problem = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
		}
	});

	async function send() {
		const event = events?.find(({ id }) => String(id) === chosen);
		if (event === undefined) throw new ApiError(problem || 'Escolha o evento.', 0, null);
		if (reason.trim() === '') throw new ApiError('Escreva o motivo.', 0, null);
		await session.send('POST', `${API}/event/exceptions/add?prog=${program.id}`, { event: event.id, id: record.id, reason });
		ondone(event.name);
	}
</script>

<ConfirmDialog title="Abrir uma exceção para {record.name}" confirmLabel="Abrir a exceção" confirm={send} {onclose}>
	<p>Para se inscrever em um evento que é para outro público.</p>
	<label>
		<span>Evento</span>
		<select class="input" bind:value={chosen}>
			<option value="" disabled>{events === null ? 'Carregando…' : events.length === 0 ? 'Todos os eventos já são para todas as pessoas' : 'Escolha'}</option>
			{#each events ?? [] as { id, name, audience } (id)}<option value={String(id)}>{name}: {AUDIENCE[audience].toLowerCase()}</option>{/each}
		</select>
	</label>
	<label>
		<span>Motivo: <strong>só o RH lê</strong></span>
		<textarea class="input" rows="2" maxlength="500" bind:value={reason}></textarea>
	</label>
</ConfirmDialog>

<style>
	label {
		display: grid;
		gap: var(--space-1);
	}
</style>
