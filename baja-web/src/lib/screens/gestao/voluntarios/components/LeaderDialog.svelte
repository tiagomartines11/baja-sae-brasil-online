<!-- Makes somebody the leader of an activity. -->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import type { LeaderCandidates } from '../demand.ts';
	import { API } from '../words.ts';
	import PersonFinder, { type Found } from './PersonFinder.svelte';

	let { program, round, activity, appoint, onclose }: { program: string; round: number; activity: string; appoint: (person: number) => Promise<void>; onclose: () => void } = $props();
	let chosen = $state<number | null>(null);

	async function look(text: string): Promise<Found> {
		const { people, total } = await session.send<LeaderCandidates>('POST', `${API}/round/leaders/find?prog=${program}`, { round, text });
		return { total, people: people.map(({ person, name, nickname, rank }) => ({ id: person, name, nickname, note: rank ?? 'Sem cargo' })) };
	}
	async function send() {
		if (chosen === null) throw new ApiError('Busque e escolha a pessoa.', 0, null);
		await appoint(chosen);
	}
</script>

<ConfirmDialog title="Nomear para {activity}" confirmLabel="Nomear" confirm={send} {onclose}>
	<p>A pessoa passa a escrever a demanda desta atividade e das que estão abaixo dela, até o fim da rodada.</p>
	<PersonFinder hint="Só aparece quem tem o cadastro aprovado." nobody="Ninguém com esse nome tem o cadastro aprovado." {look} bind:chosen />
</ConfirmDialog>
