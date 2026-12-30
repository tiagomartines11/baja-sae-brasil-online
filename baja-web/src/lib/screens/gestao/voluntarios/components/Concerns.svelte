<!--
	What the person changed or told us, and waits for HR: a new name after the
	identity was checked, and "this is wrong" about something in their history.
	Once there, it stays on the page: answering moves nothing below it.
-->
<script lang="ts">
	import { untrack } from 'svelte';
	import { HeldHeight } from '#lib/screens/perfil/heldHeight.svelte.ts';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { historyLine, type Registration } from '../words.ts';

	type Fact = Registration['history'][number];
	let { record, mayApprove, mayPrepare, onname, oncorrect, onright }: { record: Registration; mayApprove: boolean; /** False: only to read, without any button. */ mayPrepare: boolean; onname: () => void; oncorrect: (fact: Fact) => void; onright: (fact: Fact) => void } = $props();

	const mistakes = $derived(record.history.filter(({ mistake }) => mistake !== null));
	const howMany = $derived((record.name_change === null ? 0 : 1) + mistakes.length);
	const isWaiting = $derived(howMany > 0);
	let wasWaiting = $state(false);
	const box = new HeldHeight();

	$effect.pre(() => {
		if (isWaiting) wasWaiting = true;
		void [record.name_change, mistakes];
		untrack(() => box.beforeChange());
	});
</script>

{#if isWaiting || wasWaiting}
	<section aria-labelledby="concerns" bind:this={box.element} style:min-height={box.style}>
		<h2 id="concerns">A pessoa mudou ou avisou</h2>
		<!-- One less is another list: what is left does not slide up. -->
		{#key howMany}
			{#if !isWaiting}<p>Tudo respondido.</p>{/if}
			{#if record.name_change !== null}
				<div class="concern">
					<p>O nome mudou em {momentLabel(record.name_change.at)}, depois que a identidade foi conferida.</p>
					<p>Antes: <strong>{record.name_change.before}</strong></p>
					<p>Agora: <strong>{record.name_change.after}</strong></p>
					{#if mayApprove}<button type="button" class="button" onclick={onname}>Conferir o nome</button>{:else if mayPrepare}<p class="muted">Quem confere é o RH de voluntários.</p>{/if}
				</div>
			{/if}
			{#each mistakes as fact (fact.mistake?.id)}
				<div class="concern">
					<p>Diz que há um erro em: <strong>{historyLine(fact)}</strong></p>
					<blockquote>{fact.mistake?.text}</blockquote>
					{#if fact.may_correct}
						<div class="answers">
							<button type="button" class="button" onclick={() => oncorrect(fact)}>Corrigir</button>
							<button type="button" class="button" onclick={() => onright(fact)}>Está certo como está</button>
						</div>
					{:else if mayPrepare}
						<p class="muted">Quem responde é o RH do programa principal: não é de um evento deste regional.</p>
					{/if}
				</div>
			{/each}
		{/key}
	</section>
{/if}

<style>
	section {
		padding: var(--space-4);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-panel);
	}
	h2 {
		margin-bottom: var(--space-1);
		font: 600 18px/28px var(--font-data);
	}
	p,
	blockquote {
		overflow-wrap: anywhere;
	}
	.concern + .concern {
		margin-top: var(--space-4);
		padding-top: var(--space-4);
		border-top: 1px solid var(--line);
	}
	blockquote {
		margin: var(--space-2) 0 0;
		padding: var(--space-2) var(--space-4);
		border-left: 3px solid var(--line-strong);
		background: var(--surface-sunken);
		white-space: pre-line;
	}
	.concern .button {
		margin-top: var(--space-3);
	}
	.answers {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-2);
	}
	.muted {
		color: var(--ink-muted);
	}
</style>
