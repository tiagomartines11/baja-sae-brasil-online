<!--
	The address on file is old, or was typed wrong, and the person has no forum
	account yet. The new one takes its place and gets the link that they have to
	open. The old one gets a message, without the new address.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';

	let { name, current, send, onclose }: {
		name: string;
		/** The address on file today. */
		current: string | null;
		send: (change: { email: string; reason: string }) => Promise<void>;
		onclose: () => void;
	} = $props();
	let email = $state('');
	let reason = $state('');

	async function confirm() {
		if (email.trim() === '') throw new ApiError('Escreva o e-mail novo.', 0, null);
		if (reason.trim() === '') throw new ApiError('Escreva o motivo.', 0, null);
		await send({ email: email.trim(), reason: reason.trim() });
	}
</script>

<ConfirmDialog title="Corrigir o e-mail de {name}?" confirmLabel="Corrigir" {confirm} {onclose}>
	<p>Tenha certeza de que o e-mail novo é desta pessoa: quem abrir o link que mandamos para ele passa a ver e mudar este cadastro.</p>
	{#if current !== null}<p>O e-mail de hoje, {current}, sai do cadastro. Mandamos um aviso para ele, sem dizer qual é o novo.</p>{/if}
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
