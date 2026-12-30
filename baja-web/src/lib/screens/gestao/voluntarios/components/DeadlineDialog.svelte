<!-- Another deadline for one person, or everybody's again. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import type { PersonItem } from '../items.ts';

	let { name, item, save, onclose }: { name: string; item: PersonItem; save: (day: string | null) => Promise<void>; onclose: () => void } = $props();
	const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Sao_Paulo' }).format(new Date());
	// svelte-ignore state_referenced_locally (on purpose: what was on the screen when it opened)
	const opened = item;
	let isEverybodys = $state(false);
	let day = $state('');

	async function send() {
		if (!isEverybodys && day === '') throw new ApiError('Escolha um dia.', 0, null);
		await save(isEverybodys ? null : day);
	}
</script>

<ConfirmDialog title="Prazo de {name}" confirmLabel="Mudar o prazo" confirm={send} {onclose}>
	<p><strong>{opened.name}</strong>. {opened.deadline === null ? 'Agora não tem prazo.' : `Agora o prazo é ${momentLabel(opened.deadline)}.`}</p>
	<label class="field"><span>Novo prazo, até o fim do dia</span><input class="input" type="date" min={today} disabled={isEverybodys} bind:value={day} /></label>
	<label class="choice"><input type="checkbox" bind:checked={isEverybodys} /> O mesmo prazo de todos</label>
	<p>Muda só para esta pessoa. Ela vê o novo prazo na página dela.</p>
</ConfirmDialog>

<style>
	.field {
		display: grid;
		gap: var(--space-1);
	}
</style>
