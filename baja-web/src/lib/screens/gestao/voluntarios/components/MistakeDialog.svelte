<!--
	The person says that something in their history is wrong, and HR found it
	right. (Correcting it on this page needs a service that does not exist yet.)
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, historyLine, type ManagedProgram, type Registration } from '../words.ts';

	let {
		program,
		record,
		fact,
		ondone,
		onclose
	}: { program: ManagedProgram; record: Registration; fact: Registration['history'][number]; ondone: () => void; onclose: () => void } = $props();

	async function send() {
		try {
			await session.send('POST', `${API}/registration/mistake-is-right?prog=${program.id}`, { id: record.id, mistake: fact.mistake?.id });
		} catch (cause) {
			if (cause instanceof ApiError && cause.code === 'out_of_date') ondone();
			throw cause;
		}
		ondone();
	}
</script>

<ConfirmDialog title="O histórico está certo?" confirmLabel="Está certo como está" confirm={send} {onclose}>
	<p><strong>{historyLine(fact)}</strong></p>
	<p>A pessoa vai ler, no perfil dela, que conferimos e está certo.</p>
	<p>Se há mesmo um erro, deixe sem resposta e fale com quem cuida do sistema: ainda não dá para corrigir por aqui.</p>
</ConfirmDialog>
