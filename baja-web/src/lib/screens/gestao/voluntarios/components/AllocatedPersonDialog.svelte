<!--
	Somebody on the allocation, for who only reads: who they are, how to reach
	them, and what they do on each day. Everything is on the board already, so
	it opens at once. HR has ChangeDialog.svelte instead.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import { dayOf, hoursOf, whichDay, type AllocatedPerson, type Allocation } from '../allocation.ts';

	let { board, person, onclose }: { board: Allocation; person: AllocatedPerson; onclose: () => void } = $props();
	const days = $derived(board.days.length === 0 ? [null] : board.days);
</script>

<ConfirmDialog title={person.name} cancelLabel="Fechar" errorLines={0} {onclose}>
	<div class="card">
		<PersonPhoto code={person.photo} name={person.name} pixels={112} />
		<div>
			{#if person.nickname !== null}<span>{person.nickname}</span>{/if}
			<span>{person.role ?? 'Sem cargo'}</span>
			<span>{person.has_confirmed ? 'Confirmou presença' : 'Ainda não confirmou presença'}</span>
			{#if person.included !== null}<span>Entrou sem inscrição{person.included.must_complete ? ', e falta completar o cadastro' : ''}</span>{/if}
			<span>{person.phone ?? 'Sem telefone'}</span>
			<WhatsAppButton phone={person.phone} name={person.name} />
		</div>
	</div>
	<dl>
		{#each days as day (day)}
			{@const now = dayOf(board, person, day)}
			<div><dt>{whichDay(day)}</dt><dd>{now.text}{#if now.line !== null && hoursOf(now.line) !== ''}<small>{hoursOf(now.line)}</small>{/if}</dd></div>
		{/each}
	</dl>
</ConfirmDialog>

<style>
	.card {
		display: flex;
		gap: var(--space-4);
	}
	.card > div {
		display: grid;
		justify-items: start;
		align-content: start;
		gap: var(--space-1);
		min-width: 0;
		overflow-wrap: anywhere;
	}
	dl {
		margin: var(--space-4) 0 0;
	}
	dl > div {
		display: flex;
		justify-content: space-between;
		gap: var(--space-4);
		padding: var(--space-2) 0;
		border-top: 1px solid var(--line);
	}
	dt {
		flex: none;
		color: var(--ink-muted);
	}
	dd {
		margin: 0;
		text-align: right;
		overflow-wrap: anywhere;
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
	}
</style>
