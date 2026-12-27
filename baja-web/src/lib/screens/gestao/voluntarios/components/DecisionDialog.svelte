<!--
	What HR decides about a registration: approve, ask for something, refuse,
	or open again.

	TWO TEXTS, never the same field: one the person reads, one only HR reads.

	It sends what was on the screen when it OPENED (seen). If a colleague was
	quicker, the server refuses, the page behind loads again, and this dialog
	stays with the message: pressing again does not decide about something
	nobody read.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { seenOf } from '../registrationList.svelte.ts';
	import { API, type ManagedProgram, type Registration } from '../words.ts';

	export type Decision = 'approve' | 'ask' | 'refuse' | 'reopen';

	let {
		decision,
		program,
		record,
		ondone,
		onclose
	}: {
		decision: Decision;
		program: ManagedProgram;
		record: Registration;
		/** The registration is not what the page shows any more: load it again. */
		ondone: () => void;
		onclose: () => void;
	} = $props();

	// svelte-ignore state_referenced_locally (on purpose: see above)
	const opened = { id: record.id, seen: seenOf(record), rank: record.rank, suggested: record.suggested_rank, cpf: record.cpf };
	const hasNoCpf = opened.cpf !== 'informado' && opened.cpf !== 'em_conflito';

	let message = $state('');
	let note = $state('');
	/** Empty: keeps the one they have. */
	let rankId = $state(opened.rank === null && opened.suggested !== null ? String(opened.suggested.id) : '');
	let knowsNoCpf = $state(false);

	const TEXTS = {
		approve: { title: 'Aprovar este cadastro?', label: 'Aprovar' },
		ask: { title: 'Pedir uma informação', label: 'Enviar para a pessoa' },
		refuse: { title: 'Não aprovar este cadastro?', label: 'Não aprovar' },
		reopen: { title: 'Reabrir este cadastro?', label: 'Reabrir' }
	};
	const texts = $derived(TEXTS[decision]);

	async function send() {
		const body: Record<string, unknown> = { id: opened.id, seen: opened.seen };
		if (note.trim() !== '' || decision !== 'approve') body.note = note;
		if (decision === 'ask' || decision === 'refuse') body.message = message;
		if (decision === 'approve') {
			if (rankId === '' && opened.rank === null) throw new ApiError('Escolha o cargo.', 0, null);
			if (hasNoCpf && !knowsNoCpf) throw new ApiError('Confirme que a pessoa não tem CPF, ou peça o CPF a ela.', 0, null);
			Object.assign(body, { rank_id: rankId === '' ? null : Number(rankId), without_cpf: hasNoCpf });
		}
		try {
			await session.send('POST', `${API}/registration/${decision}?prog=${program.id}`, body);
		} catch (cause) {
			if (cause instanceof ApiError && cause.code === 'out_of_date') ondone();
			throw cause;
		}
		ondone();
	}
</script>

<ConfirmDialog title={texts.title} confirmLabel={texts.label} confirm={send} {onclose}>
	{#if decision === 'approve'}
		<label>
			<span>Cargo</span>
			<select class="input" bind:value={rankId}>
				{#if opened.rank !== null}<option value="">Continua {opened.rank.name}</option>{:else}<option value="" disabled>Escolha</option>{/if}
				{#each program.ranks as rank (rank.id)}
					<option value={String(rank.id)}>{rank.name}{rank.id === opened.suggested?.id ? ' (sugerido)' : ''}</option>
				{/each}
			</select>
		</label>
		{#if hasNoCpf}
			<label class="choice"><input type="checkbox" bind:checked={knowsNoCpf} /> Sei que esta pessoa não tem CPF</label>
		{/if}
		<p>A pessoa recebe um e-mail avisando que há novidade.</p>
	{:else if decision === 'reopen'}
		<p>O cadastro volta para “Em análise”. A pessoa não recebe e-mail.</p>
	{:else}
		<label>
			<span>Mensagem: <strong>a pessoa vai ler</strong></span>
			<textarea class="input" rows="4" maxlength="1000" bind:value={message}></textarea>
		</label>
	{/if}
	<label>
		<span>{decision === 'refuse' || decision === 'reopen' ? 'Motivo' : 'Anotação (opcional)'}: <strong>só o RH lê</strong></span>
		<textarea class="input" rows="2" maxlength="500" bind:value={note}></textarea>
	</label>
</ConfirmDialog>

<style>
	label:not(.choice) {
		display: grid;
		gap: var(--space-1);
	}
</style>
