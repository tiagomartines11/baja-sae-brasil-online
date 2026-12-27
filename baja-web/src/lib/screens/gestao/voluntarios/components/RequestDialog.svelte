<!-- Writes down that a head judge asked for somebody: first who, then who asked and why. -->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import type { HeadJudgeRequests, RoundHead, RoundPeople } from '../rounds.ts';
	import { API, type ManagedProgram } from '../words.ts';

	let { program, round, ondone, onclose }: { program: ManagedProgram; round: RoundHead; ondone: (answer: HeadJudgeRequests) => void; onclose: () => void } = $props();
	let text = $state('');
	let found = $state.raw<RoundPeople | null>(null);
	let message = $state('Só aparece quem se inscreveu nesta rodada.');
	let chosen = $state<number | null>(null);
	let askedBy = $state('');
	let reason = $state('');
	let newest = 0;

	async function find(event: SubmitEvent) {
		event.preventDefault();
		if (text.trim() === '') return;
		const mine = ++newest;
		message = 'Buscando…';
		found = null;
		chosen = null;
		try {
			const answer = await session.send<RoundPeople>('POST', `${API}/round/requests/find?prog=${program.id}`, { round: round.id, text });
			if (mine !== newest) return;
			found = answer;
			message = answer.total === 0 ? 'Ninguém com esse nome se inscreveu nesta rodada.' : answer.total > answer.people.length ? `Mostrando ${answer.people.length} de ${answer.total}. Escreva mais do nome.` : '';
		} catch (cause) {
			if (mine === newest) message = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
		}
	}

	async function send() {
		if (chosen === null) throw new ApiError('Busque e escolha a pessoa.', 0, null);
		ondone(await session.send<HeadJudgeRequests>('POST', `${API}/round/requests/add?prog=${program.id}`, { round: round.id, signup: chosen, asked_by: askedBy, reason }));
	}
</script>

<ConfirmDialog title="Anotar um pedido" confirmLabel="Anotar" confirm={send} {onclose}>
	<form onsubmit={find}>
		<label><span>Nome da pessoa</span><input class="input" type="search" maxlength="100" bind:value={text} /></label>
		<button type="submit" class="button">Buscar</button>
	</form>
	<!-- As tall with nobody as with eight: what is below stays where it is. -->
	<div class="found" role="group" aria-label="Quem foi encontrado">
		<p role="status">{message}</p>
		{#each found?.people ?? [] as { signup, name, nickname, rank, was_asked_for } (signup)}
			<label class="choice">
				<input type="radio" name="person" value={signup} disabled={was_asked_for} bind:group={chosen} />
				<span>{name}{#if nickname !== null}&nbsp;({nickname}){/if}<small>{was_asked_for ? 'Já há um pedido' : (rank ?? 'Sem cargo')}</small></span>
			</label>
		{/each}
	</div>
	<label><span>Quem pediu</span><input class="input" type="text" maxlength="120" placeholder="Chefe de Segurança" bind:value={askedBy} /></label>
	<label><span>Por quê: <strong>só o RH lê</strong></span><textarea class="input" rows="2" maxlength="500" bind:value={reason}></textarea></label>
</ConfirmDialog>

<style>
	form {
		display: grid;
		grid-template-columns: 1fr auto;
		align-items: end;
		gap: var(--space-2);
	}
	label:not(.choice) {
		display: grid;
		gap: var(--space-1);
	}
	.found {
		height: 168px;
		overflow-y: auto;
		padding: var(--space-2);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	.found p {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.choice {
		margin-top: var(--space-1);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
</style>
