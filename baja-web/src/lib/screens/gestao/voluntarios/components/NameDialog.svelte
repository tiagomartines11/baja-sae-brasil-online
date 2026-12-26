<!--
	The name changed after a document was compared with it. HR says whether the
	check still holds. It sends the name that was on the screen: if the person
	changed it once more, the server refuses, and the page behind loads again.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, type ManagedProgram, type Registration } from '../words.ts';

	let { program, record, ondone, onclose }: { program: ManagedProgram; record: Registration; ondone: () => void; onclose: () => void } = $props();
	// svelte-ignore state_referenced_locally (on purpose: what was on the screen when it opened)
	const [id, change] = [record.id, record.name_change];
	let keeps = $state<boolean | null>(null);

	async function send() {
		if (keeps === null) throw new ApiError('Escolha uma das duas.', 0, null);
		try {
			await session.send('POST', `${API}/registration/check-name?prog=${program.id}`, { id, name: change?.after, keeps_check: keeps });
		} catch (cause) {
			if (cause instanceof ApiError && cause.code === 'out_of_date') ondone();
			throw cause;
		}
		ondone();
	}
</script>

<ConfirmDialog title="A identidade continua conferida?" confirmLabel="Guardar" confirm={send} {onclose}>
	<p>Antes: <strong>{change?.before}</strong><br />Agora: <strong>{change?.after}</strong></p>
	<label class="choice"><input type="radio" name="keeps" value={true} bind:group={keeps} /> Sim, é a mesma pessoa</label>
	<label class="choice"><input type="radio" name="keeps" value={false} bind:group={keeps} /> Não, é preciso ver o documento de novo</label>
</ConfirmDialog>
