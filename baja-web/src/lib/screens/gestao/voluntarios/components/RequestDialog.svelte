<!-- Writes down that a head judge asked for somebody: first who, then who asked and why. -->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import type { HeadJudgeRequests, RoundHead, RoundPeople } from '../rounds.ts';
	import { API, type ManagedProgram } from '../words.ts';
	import PersonFinder, { type Found } from './PersonFinder.svelte';

	let { program, round, ondone, onclose }: { program: ManagedProgram; round: RoundHead; ondone: (answer: HeadJudgeRequests) => void; onclose: () => void } = $props();
	let chosen = $state<number | null>(null);
	let askedBy = $state('');
	let reason = $state('');

	async function look(text: string): Promise<Found> {
		const { people, total } = await session.send<RoundPeople>('POST', `${API}/round/requests/find?prog=${program.id}`, { round: round.id, text });
		return { total, people: people.map(({ signup, name, nickname, rank, was_asked_for }) => ({ id: signup, name, nickname, note: was_asked_for ? 'Já há um pedido' : (rank ?? 'Sem cargo'), isOut: was_asked_for })) };
	}
	async function send() {
		if (chosen === null) throw new ApiError('Busque e escolha a pessoa.', 0, null);
		ondone(await session.send<HeadJudgeRequests>('POST', `${API}/round/requests/add?prog=${program.id}`, { round: round.id, signup: chosen, asked_by: askedBy, reason }));
	}
</script>

<ConfirmDialog title="Anotar um pedido" confirmLabel="Anotar" confirm={send} {onclose}>
	<PersonFinder hint="Só aparece quem se inscreveu nesta rodada." nobody="Ninguém com esse nome se inscreveu nesta rodada." {look} bind:chosen />
	<label><span>Quem pediu</span><input class="input" type="text" maxlength="120" placeholder="Chefe de Segurança" bind:value={askedBy} /></label>
	<label><span>Por quê: <strong>só o RH lê</strong></span><textarea class="input" rows="2" maxlength="500" bind:value={reason}></textarea></label>
</ConfirmDialog>

<style>
	label {
		display: grid;
		gap: var(--space-1);
	}
</style>
