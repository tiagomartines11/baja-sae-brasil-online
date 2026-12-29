<!-- Where the document of one person is: with them to be signed, or signed and back. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { DOCUMENT, type DocumentState, type PersonItem } from '../items.ts';

	let { name, item, save, onclose }: { name: string; item: PersonItem; save: (body: { state: DocumentState; received_on: string | null; address: string | null }) => Promise<void>; onclose: () => void } = $props();
	/** On Brasília's clock, "2027-03-01". */
	const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Sao_Paulo' }).format(new Date());
	// svelte-ignore state_referenced_locally (on purpose: what was on the screen when it opened)
	const opened = item;
	let where = $state<DocumentState>(opened.document?.state ?? 'pendente');
	let day = $state(opened.document?.received_on ?? today);
	let address = $state(opened.document?.address ?? '');

	async function send() {
		if (where === 'assinado' && day === '') throw new ApiError('Diga em que dia o documento voltou.', 0, null);
		await save({ state: where, received_on: where === 'assinado' ? day : null, address: address.trim() === '' ? null : address.trim() });
	}
</script>

<ConfirmDialog title="{opened.name}: {name}" confirmLabel="Guardar" errorLines={3} confirm={send} {onclose}>
	<fieldset>
		<legend class="visually-hidden">Onde está o documento</legend>
		{#each Object.entries(DOCUMENT) as [code, { text, what }] (code)}
			<label class="choice"><input type="radio" name="document" value={code} bind:group={where} /><span><strong>{text}.</strong> {what}</span></label>
		{/each}
	</fieldset>
	<label class="field"><span>Dia em que voltou assinado</span><input class="input" type="date" max={today} disabled={where !== 'assinado'} bind:value={day} /></label>
	<label class="field"><span>Link para a pessoa assinar (opcional)</span><input class="input" type="url" autocomplete="off" maxlength="500" placeholder="https://" bind:value={address} /></label>
</ConfirmDialog>

<style>
	fieldset {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		border: 0;
	}
	.field {
		display: grid;
		gap: var(--space-1);
	}
</style>
