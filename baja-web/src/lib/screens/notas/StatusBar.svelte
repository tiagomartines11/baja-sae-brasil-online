<!--
	Whether everything typed on this device reached the server. In the same
	place, with the same size, on every score page.

	First line: this person's saves. Second line: what else must not be missed,
	such as saves of somebody else who used this device.
-->
<script lang="ts">
	import { countSaves, isStuck, othersText } from './outbox.ts';
	import { outbox } from './outbox.svelte.ts';
	import { carsText, count, hourOf } from './texts.ts';
	import WaitingSaves from './WaitingSaves.svelte';

	let { user, problem = null }: { user: string | null; /** Something the page wants to say here. */ problem?: string | null } = $props();

	let isListOpen = $state(false);
	const counts = $derived(countSaves(outbox.savesOf(user)));
	const stuckCars = $derived([...new Set(outbox.savesOf(user).filter(isStuck).map((save) => save.car))]);
	const others = $derived(othersText(outbox.saves, user));

	const second = $derived.by(() => {
		if (outbox.storage === 'memory') return 'Este aparelho não consegue guardar notas. Não feche a página com notas não enviadas.';
		if (problem !== null) return problem;
		if (stuckCars.length > 0) return `${carsText(stuckCars)}: o servidor não está conseguindo salvar. O app continua tentando.`;
		if (others !== '') return `Neste aparelho também há notas não enviadas: ${others}. Só vão quando a pessoa entrar.`;
		if (outbox.unreadable > 0) return `${count(outbox.unreadable, 'nota guardada', 'notas guardadas')} por outra versão do app. Não limpe os dados do navegador e avise a organização.`;
		return '';
	});
</script>

<div class="status" class:attention={counts.attention > 0} class:waiting={counts.waiting > 0}>
	<button type="button" onclick={() => (isListOpen = true)}>
		<span class="mark" aria-hidden="true"></span>
		<span class="text" role="status">
			{#if counts.attention > 0}
				{count(counts.attention, 'nota precisa', 'notas precisam')} de você
			{:else if counts.waiting > 0}
				{count(counts.waiting, 'nota não enviada', 'notas não enviadas')}
			{:else}
				Tudo enviado{outbox.lastSentAt ? ` às ${hourOf(outbox.lastSentAt)}` : ''}
			{/if}
		</span>
		<span class="signal">{outbox.isConnected ? '' : 'sem conexão'}</span>
	</button>
	<p title={second}>{second}</p>
</div>

<WaitingSaves {user} isOpen={isListOpen} onclose={() => (isListOpen = false)} />

<style>
	.status {
		position: sticky;
		top: 0;
		z-index: 10;
		/* Both lines always take their room. */
		height: 86px;
		margin: 0 calc(-1 * var(--space-4)) var(--space-4);
		padding: var(--space-1) var(--space-4) 0;
		border-bottom: 1px solid var(--line);
		background: var(--bg);
	}
	button {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		width: 100%;
		height: 40px;
		padding: 0 var(--space-3);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--ok-soft);
		color: var(--ink);
		font: 600 16px/20px var(--font-data);
		text-align: left;
		cursor: pointer;
	}
	.mark {
		flex: none;
		width: 12px;
		height: 12px;
		border-radius: 50%;
		background: var(--ok);
	}
	.text {
		flex: 1;
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.signal {
		flex: none;
		color: var(--ink-muted);
		font-weight: 500;
		font-size: 15px;
	}
	.waiting button {
		border-color: var(--warn);
		background: var(--warn-soft);
	}
	.waiting .mark {
		border-radius: 0;
		background: var(--warn);
	}
	.attention button {
		border-color: var(--danger);
		background: var(--danger);
		/* Dark on the dark theme's light red, white on the light theme's dark red. */
		color: var(--surface-sunken);
	}
	.attention .mark {
		border-radius: 0;
		background: currentColor;
	}
	.attention .signal {
		color: inherit;
	}
	p {
		height: 36px;
		padding-top: 2px;
		overflow: hidden;
		color: var(--warn);
		font: 500 14px/17px var(--font-data);
	}
	@media (min-width: 600px) {
		.status {
			margin-right: calc(-1 * var(--space-6));
			margin-left: calc(-1 * var(--space-6));
			padding-right: var(--space-6);
			padding-left: var(--space-6);
		}
	}
</style>
