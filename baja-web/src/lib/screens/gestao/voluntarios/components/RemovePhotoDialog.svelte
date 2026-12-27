<!--
	HR removes a photo that is not suitable. The person reads why, and is asked
	for another one; their approval, sign-ups and places stay.

	It sends the photo that was on the screen: if the person sent another one
	meanwhile, the server refuses, and the page behind loads again.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, type ManagedProgram, type Registration } from '../words.ts';

	let { program, record, ondone, onclose }: { program: ManagedProgram; record: Registration; ondone: () => void; onclose: () => void } = $props();
	// svelte-ignore state_referenced_locally (on purpose: what was on the screen when it opened)
	const [id, photo] = [record.id, record.photo?.photo];
	let reason = $state('');

	async function send() {
		if (reason.trim() === '') throw new ApiError('Escreva o motivo. A pessoa vai ler.', 0, null);
		try {
			await session.send('POST', `${API}/registration/remove-photo?prog=${program.id}`, { id, photo, reason: reason.trim() });
		} catch (cause) {
			if (cause instanceof ApiError && cause.code === 'out_of_date') ondone();
			throw cause;
		}
		ondone();
	}
</script>

<ConfirmDialog title="Retirar a foto de {record.name}?" confirmLabel="Retirar a foto" confirm={send} {onclose}>
	<p>A pessoa lê o motivo quando entrar no site, e pode enviar outra. Não mandamos e-mail. O cadastro, as inscrições e as vagas dela não mudam.</p>
	<label>
		<span>Motivo, em poucas palavras. A pessoa vai ler</span>
		<textarea class="input" rows="3" maxlength="500" bind:value={reason}></textarea>
	</label>
</ConfirmDialog>

<style>
	label {
		display: grid;
		gap: var(--space-1);
	}
</style>
