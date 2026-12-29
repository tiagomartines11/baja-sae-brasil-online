<!--
	Calls somebody from the waitlist for a place, and for others on other days.
	They read it at once and get an e-mail, so the page asks first.

	With something against the person, HR has to say that they read it. The
	warnings that were on the screen go with the call: if there is another one
	by then, nobody is called.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { placeLine } from '../demand.ts';
	import { byDay, type OpenPlace, type WaitingPerson } from '../waitlist.ts';

	let { person, place, call, onclose }: { person: WaitingPerson; place: OpenPlace; call: (lines: number[], reason: string, warnings: string[] | null) => Promise<void>; onclose: () => void } = $props();
	// svelte-ignore state_referenced_locally (on purpose: what was on the screen when it opened)
	const [opened, line] = [person, place.line];
	const days = byDay(opened.other_places);
	let others = $state<string[]>(days.map(() => ''));
	let hasRead = $state(false);
	let reason = $state('');

	async function send() {
		if (opened.needs_confirmation && !hasRead) throw new ApiError('Marque que leu os avisos, ou cancele.', 0, null);
		if (reason.trim() === '') throw new ApiError('Escreva o motivo.', 0, null);
		await call([line, ...others.filter((other) => other !== '').map(Number)], reason, opened.needs_confirmation ? opened.warnings : null);
	}
</script>

<ConfirmDialog title="Chamar {opened.name}?" confirmLabel="Chamar" errorLines={4} confirm={send} {onclose}>
	<p><strong>{placeLine(place)}</strong></p>
	{#if opened.warnings.length > 0}
		<ul>{#each opened.warnings as warning (warning)}<li>{warning}</li>{/each}</ul>
	{/if}
	{#if opened.needs_confirmation}
		<label class="choice"><input type="checkbox" bind:checked={hasRead} /> Li os avisos e quero chamar mesmo assim</label>
	{/if}
	{#each days as { day, places }, index (day)}
		<label class="field">
			<span>Também em {day}?</span>
			<select class="input" bind:value={others[index]}>
				<option value="">Não</option>
				{#each places as other (other.line)}<option value={String(other.line)}>{other.activities.join(' ou ')}</option>{/each}
			</select>
		</label>
	{/each}
	<label class="field">
		<span>Motivo: <strong>só o RH lê</strong></span>
		<textarea class="input" rows="2" maxlength="500" bind:value={reason}></textarea>
	</label>
	<p>A pessoa passa a ler “Selecionado” agora, e recebe um e-mail para confirmar.</p>
</ConfirmDialog>

<style>
	ul {
		margin: 0;
		padding-left: var(--space-6);
		color: var(--warn);
	}
	.field {
		display: grid;
		gap: var(--space-1);
	}
</style>
