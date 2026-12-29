<!-- HR writes down what somebody answered by phone or on WhatsApp. The person sees the answer on their page, and never HR's words. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import type { components } from '#lib/api/app-api.d.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { firstName, whichDay, type AllocationMessage } from '../allocation.ts';
	import { API } from '../words.ts';

	type Messages = components['schemas']['AllocationMessages'];
	let { program, round, person, onsaved, onclose }: { program: string; round: number; person: AllocationMessage; onsaved: (answer: Messages) => void; onclose: () => void } = $props();
	let answer = $state<'confirmed' | 'cannot' | null>(null);
	let days = $state<string[]>([]);
	let comment = $state('');
	/** Of the days they were told. Reports have no day. */
	const theirs = $derived(person.days.flatMap(({ day }) => (day === null ? [] : [day])));

	async function save() {
		// "seen" says which sending the answer is about: if a colleague sent another meanwhile, it is refused.
		onsaved(await session.send<Messages>('POST', `${API}/round/allocation/answer?prog=${program}`, { round, person: person.id, seen: person.told_at, answer, days: answer === 'cannot' ? days : [], comment: comment.trim() }));
	}
</script>

<ConfirmDialog title="O que {firstName(person.name)} respondeu?" confirmLabel="Anotar" confirm={save} receipt="Resposta anotada." {onclose}>
	<fieldset>
		<legend class="visually-hidden">Resposta</legend>
		<label class="choice"><input type="radio" name="answer" value="confirmed" bind:group={answer} />Confirmou</label>
		<label class="choice"><input type="radio" name="answer" value="cannot" bind:group={answer} />Não pode</label>
	</fieldset>
	{#if answer === 'cannot' && theirs.length > 0}
		<fieldset><legend>Em que dias não pode?</legend>{#each theirs as day (day)}<label class="choice"><input type="checkbox" value={day} bind:group={days} />{whichDay(day)}</label>{/each}</fieldset>
	{/if}
	<label class="only-hr"><b>Só o RH lê</b><span>O que a pessoa disse, e a quem? Não escreva nada sobre a saúde dela.</span><textarea class="input" rows="3" maxlength="500" bind:value={comment}></textarea></label>
</ConfirmDialog>

<style>
	fieldset {
		margin: 0 0 var(--space-3);
		padding: 0;
		border: 0;
	}
	.only-hr {
		display: grid;
		gap: var(--space-1);
		padding: var(--space-3);
		border: 2px dashed var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		font-size: 15px;
	}
	b {
		font: 700 15px/24px var(--font-data);
		letter-spacing: 0.04em;
		text-transform: uppercase;
	}
</style>
