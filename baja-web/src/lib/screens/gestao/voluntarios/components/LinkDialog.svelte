<!-- Sends again the link to complete the registration, to somebody HR included. HR never sees the link. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { firstName, type AllocatedPerson } from '../allocation.ts';
	import { API } from '../words.ts';

	let { program, round, person, onclose }: { program: string; round: number; person: AllocatedPerson; onclose: () => void } = $props();
	let email = $state('');
	const send = async () => void (await session.send('POST', `${API}/round/allocation/include/link?prog=${program}`, { round, person: person.id, email: email.trim() }));
</script>

<ConfirmDialog title="Mandar de novo o link do cadastro?" confirmLabel="Mandar o link" confirm={send} errorLines={3} receipt="O link sai em alguns minutos." {onclose}>
	<p>{firstName(person.name)} recebe outro link por e-mail. O anterior deixa de funcionar.</p>
	<label><span>O e-mail foi digitado errado? Escreva o certo. Se não, deixe vazio.</span><input class="input" type="email" autocomplete="off" maxlength="200" bind:value={email} /></label>
</ConfirmDialog>

<style>
	label {
		display: grid;
		gap: var(--space-1);
		margin-top: var(--space-3);
		font-size: 15px;
	}
</style>
