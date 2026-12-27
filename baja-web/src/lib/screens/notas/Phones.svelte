<!--
	The phones of the judges who opened this prova: which said they hold saves
	not sent, and when each was last heard. Of a silent phone nobody knows
	whether it holds something, so it is never called "tudo enviado".

	The open list is of one moment: a new one comes every 10 seconds, in another
	order, and would move under the person reading it.
-->
<script lang="ts">
	import { untrack } from 'svelte';
	import Dialog from './Dialog.svelte';
	import type { JudgePhone } from './prova.svelte.ts';
	import { contactText, count, hourOnDevice } from './texts.ts';

	let { phones }: { phones: JudgePhone[] } = $props();

	let isOpen = $state(false);
	/** Goes up when the person asks for the list as it is now. */
	let round = $state(0);
	const shown = $derived.by(() => {
		void [isOpen, round];
		return { phones: untrack(() => phones), at: hourOnDevice(Date.now()) };
	});
	const SILENT_AFTER_SECONDS = 60;
	const isSilent = (phone: JudgePhone) => phone.seconds_ago >= SILENT_AFTER_SECONDS;
	const holding = $derived(phones.filter((phone) => phone.waiting > 0).length);
	const silent = $derived(phones.filter((phone) => phone.waiting === 0 && isSilent(phone)).length);

	const summary = $derived(
		[holding > 0 ? `${holding} com notas não enviadas` : '', silent > 0 ? `${silent} sem contato` : ''].filter((text) => text !== '').join(', ') || 'todos em dia'
	);

	function stateOf(phone: JudgePhone): string {
		if (phone.waiting > 0) {
			const said = isSilent(phone) ? 'tinha ' : '';
			return `${said}${count(phone.waiting, 'nota não enviada', 'notas não enviadas')}${phone.attention > 0 ? ` (${phone.attention} esperando a pessoa)` : ''}`;
		}
		return isSilent(phone) ? 'não se sabe se falta enviar algo' : 'tudo enviado';
	}
</script>

<button type="button" class="phones" class:warn={holding > 0} onclick={() => (isOpen = true)}>
	{phones.length === 0 ? 'Aparelhos dos juízes' : `${count(phones.length, 'aparelho', 'aparelhos')}: ${summary}`}
</button>

<Dialog {isOpen} title="Aparelhos nesta prova" onclose={() => (isOpen = false)}>
	<p>Os aparelhos que abriram esta prova pelo app nos últimos dois dias, e o que cada um disse por último. Lista das {shown.at}.</p>
	<ul>
		{#each shown.phones as phone, index (index)}
			<li class:warn={phone.waiting > 0} class:silent={phone.waiting === 0 && isSilent(phone)}>
				<strong>{phone.username}{phone.this_phone ? ' (este aparelho)' : ''}</strong>
				<span>{stateOf(phone)}</span>
				<span class="contact">{contactText(phone.seconds_ago)}</span>
			</li>
		{/each}
	</ul>
	<div class="actions">
		<button type="button" class="button" onclick={() => round++}>Atualizar a lista</button>
		<button type="button" class="button primary" onclick={() => (isOpen = false)}>Fechar</button>
	</div>
</Dialog>

<style>
	.phones {
		width: 100%;
		height: 44px;
		padding: 0 var(--space-3);
		overflow: hidden;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 600 15px/20px var(--font-data);
		text-align: left;
		text-overflow: ellipsis;
		white-space: nowrap;
		cursor: pointer;
	}
	.phones.warn {
		border-color: var(--warn);
	}
	ul {
		margin: var(--space-3) 0 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: grid;
		padding: var(--space-2) var(--space-3);
		border-top: 1px solid var(--line);
		border-left: 4px solid var(--ok);
		overflow-wrap: anywhere;
	}
	li.warn {
		border-left-color: var(--warn);
	}
	li.silent {
		border-left-color: var(--line-strong);
	}
	strong {
		font: 600 17px/22px var(--font-data);
	}
	.contact {
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
