<!--
	The address on file is old, or was typed wrong, and the person has no forum
	account yet. The new one takes its place and gets the link that connects
	their account. The old one gets a message, without the new address.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, type ManagedProgram, type Registration } from '../words.ts';

	let { program, record, ondone, onclose }: { program: ManagedProgram; record: Registration; ondone: () => void; onclose: () => void } = $props();
	let email = $state('');
	let reason = $state('');

	async function send() {
		if (email.trim() === '') throw new ApiError('Escreva o e-mail novo.', 0, null);
		if (reason.trim() === '') throw new ApiError('Escreva o motivo.', 0, null);
		await session.send('POST', `${API}/registration/correct-email?prog=${program.id}`, { id: record.id, email: email.trim(), reason: reason.trim() });
		ondone();
	}
</script>

<ConfirmDialog title="Corrigir o e-mail de {record.name}?" confirmLabel="Corrigir" confirm={send} {onclose}>
	<p>Tenha certeza de que o e-mail novo é desta pessoa: quem abrir o link que mandamos para ele passa a ver e mudar este cadastro.</p>
	{#if record.emails.length > 0}<p>O e-mail de hoje, {record.emails[0]}, sai do cadastro. Mandamos um aviso para ele, sem dizer qual é o novo.</p>{/if}
	<label>
		<span>E-mail novo</span>
		<input class="input" type="email" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="200" bind:value={email} />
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
