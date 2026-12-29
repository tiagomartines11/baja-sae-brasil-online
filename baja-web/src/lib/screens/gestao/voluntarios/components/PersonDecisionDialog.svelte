<!-- What HR writes down about one person of a round: refused, left, confirmed by phone. Only what is possible now is offered. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { BECOMES, type RoundCandidate, type State } from '../waitlist.ts';

	let { person, decide, onclose }: { person: RoundCandidate; decide: (to: State, reason: string) => Promise<void>; onclose: () => void } = $props();
	// svelte-ignore state_referenced_locally (on purpose: what was on the screen when it opened)
	const opened = person;
	let to = $state<State | null>(null);
	let reason = $state('');

	async function send() {
		if (to === null) throw new ApiError('Escolha uma decisão.', 0, null);
		if (reason.trim() === '') throw new ApiError('Escreva o motivo.', 0, null);
		await decide(to, reason);
	}
</script>

<ConfirmDialog title="Decidir sobre {opened.name}" confirmLabel="Guardar" errorLines={3} confirm={send} {onclose}>
	<fieldset>
		<legend class="visually-hidden">Decisão</legend>
		{#each opened.may_become as state (state)}
			<label class="choice">
				<input type="radio" name="decision" value={state} bind:group={to} />
				<span><strong>{BECOMES[state]?.text ?? state}</strong><br />{BECOMES[state]?.what ?? ''}</span>
			</label>
		{/each}
	</fieldset>
	<label class="field">
		<span>Motivo: <strong>só o RH lê</strong></span>
		<textarea class="input" rows="2" maxlength="500" bind:value={reason}></textarea>
	</label>
	<p>A pessoa não recebe e-mail.</p>
</ConfirmDialog>

<style>
	fieldset {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		border: 0;
	}
	.choice {
		color: var(--ink-muted);
	}
	.choice strong {
		color: var(--ink);
	}
	.field {
		display: grid;
		gap: var(--space-1);
	}
</style>
