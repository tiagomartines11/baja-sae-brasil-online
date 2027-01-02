<!--
	The window where HR changes the allocation. It always has the same size (the
	whole screen, on a phone), and only what is inside changes, so that no button
	ever moves under a finger.

	Whoever uses it draws the steps in which HR chooses. The rest is the same for
	every change, and is here: until when somebody worked, what would change,
	saving, a lost connection, and who was told (allocationChange.svelte.ts).

	Who leads an activity uses it too (LedChangeDialog.svelte). They read and
	press something else in the last step: "reading" and "saving" are theirs, and
	without them the window is HR's.
-->
<script lang="ts">
	import { tick, untrack, type Snippet } from 'svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import { fewNames, untoldLine, WHO_TELLS, type Allocation } from '../allocation.ts';
	import type { Change } from '../allocationChange.svelte.ts';
	import ChangeReview from './ChangeReview.svelte';

	let { change, mayTell, step, title, under = '', back = null, isChosen = false, forward, review, done, reading, saving, messages, onclose, children }: {
		change: Change;
		mayTell: boolean;
		/** Which one HR is choosing in: another one starts at its top. */
		step: string;
		title: string;
		under?: string;
		/** To the step before. Null: this is the first one. */
		back?: (() => void) | null;
		/** The change was chosen before the window opened: there is nothing to go back to. */
		isChosen?: boolean;
		/** Buttons of the steps in which HR chooses. */
		forward?: Snippet;
		/** Above what would change, and below who was told. */
		review?: Snippet;
		done?: Snippet;
		/** What would change, in place of what HR reads. */
		reading?: Snippet;
		/** The buttons that save, in place of HR's. */
		saving?: Snippet;
		/** The address of "Avisos", to say after a change how many people HR still has to tell. Only for HR. */
		messages?: string;
		/** @param saved the board after a change, or null: nothing was saved. @param isOld somebody else changed it: look again */
		onclose: (saved: Allocation | null, outcome: string, isOld: boolean) => void;
		children: Snippet;
	} = $props();

	const TITLES = { until: 'Este lugar já começou', review: 'Confira antes de salvar', unknown: 'A conexão caiu', old: 'Alguém mudou isto antes de você', done: 'Mudança salva' };
	const isChoosing = $derived(change.step === 'choosing');
	const untold = $derived(messages === undefined || change.board === null ? null : untoldLine(change.board));
	/** What is on the screen. A new rehearsal is another screen too. */
	const screen = $derived(isChoosing ? step : change.step === 'review' ? `review ${change.rehearsal?.mark ?? ''}` : change.step);

	let dialog = $state<HTMLDialogElement>();
	let heading = $state<HTMLElement>();
	$effect(() => dialog?.showModal());
	// Each step starts at its top, for the eye, the keyboard and a screen reader.
	$effect(() => {
		void screen;
		untrack(() => void tick().then(() => heading?.focus()));
	});

	const tellLabel = $derived(change.untellable.length === 0 ? 'Salvar e avisar' : `Salvar e avisar só ${fewNames(change.tellable)}`);
	/** The line above the buttons. Always there, so the buttons stay where they are. */
	const note = $derived.by(() => {
		if (change.busy === 'rehearsing') return 'Vendo o que muda…';
		if (change.busy === 'saving') return 'Salvando…';
		if (change.busy === 'checking') return 'Vendo se foi salvo…';
		if (change.step !== 'review') return '';
		if (!mayTell) return WHO_TELLS;
		return change.hasMessage ? 'A mensagem só vai com “Salvar e avisar”.' : '';
	});

	/**
	 * Closes and says so at once. The browser's own "close" event comes a moment
	 * later: a name pressed in between would have its new window closed by it.
	 */
	let isClosed = false;
	function close() {
		if (isClosed) return;
		isClosed = true;
		dialog?.close();
		const told = change.people.filter((one) => change.told.includes(one.person));
		onclose(change.board, change.step === 'done' ? `Mudança salva: ${fewNames(change.people)}. ${told.length === 0 ? 'Ninguém foi avisado.' : `Aviso enviado para ${fewNames(told)}.`}` : '', change.boardMayBeOld);
	}
	function escape(event: Event) {
		event.preventDefault();
		if (change.busy !== 'saving') close();
	}
	function goBack() {
		change.error = '';
		if (isChosen) close();
		else if (!isChoosing) change.step = 'choosing';
		else back?.();
	}
</script>

<dialog bind:this={dialog} aria-labelledby="change-title" onclose={close} oncancel={escape}>
	<header>
		<div>
			<h2 id="change-title" tabindex="-1" bind:this={heading}>{change.step === 'choosing' ? title : TITLES[change.step]}</h2>
			<p>{isChoosing ? under : ''}</p>
		</div>
		<button type="button" class="button" disabled={change.busy === 'saving'} onclick={() => close()}>Fechar</button>
	</header>

	{#key screen}
		<div class="inside">
			{#if change.step === 'until'}
				<p>Até que horas cada pessoa trabalhou lá? Isto conta para o certificado.</p>
				{#each change.asksUntil as one (one.person)}
					<fieldset>
						<legend>{one.name}</legend>
						<label class="field"><span>Até que horas?</span><input class="input" type="time" disabled={change.absent[one.person]} bind:value={change.until[one.person]} /></label>
						<label class="choice"><input type="checkbox" bind:checked={change.absent[one.person]} />Não trabalhou</label>
					</fieldset>
				{/each}
			{:else if change.step === 'review'}
				{@render review?.()}
				{#if reading === undefined}<ChangeReview {change} {mayTell} />{:else}{@render reading()}{/if}
			{:else if change.step === 'unknown'}
				<p>Não chegou resposta: a mudança pode ter sido salva ou não. Quando o sinal voltar, veja antes de fazer de novo.</p>
			{:else if change.step === 'old'}
				<p>{change.error}</p>
				<p>Nada foi salvo. Feche para ver como está agora.</p>
			{:else if change.step === 'done'}
				<ul class="done">
					{#each change.people as one (one.person)}
						<li>
							<div><strong>{one.name}</strong><span>{change.told.includes(one.person) ? 'Aviso enviado. O e-mail sai em cerca de 30 segundos.' : one.would_be_told || one.cannot_tell !== null ? 'Ainda sem aviso.' : 'Nada a avisar.'}</span></div>
							<WhatsAppButton phone={one.phone} name={one.name} />
						</li>
					{/each}
				</ul>
				{@render done?.()}
				{#if untold !== null && untold.link !== null}<p class="untold">{untold.text} <a href={messages} onclick={() => close()}>{untold.link}</a></p>{/if}
			{:else}{@render children()}{/if}
		</div>
	{/key}

	<footer>
		<p class="note" class:error={change.error !== ''} role="status">{change.step === 'old' ? '' : change.error || note}</p>
		<div class="buttons">
			<div>
				{#if (isChoosing && back !== null) || change.step === 'until' || change.step === 'review'}
					<button type="button" class="button quiet" disabled={change.busy !== ''} onclick={goBack}>Voltar</button>
				{/if}
			</div>
			<div class="forward">
				{#if change.step === 'review'}
					{#if saving !== undefined}{@render saving()}
					{:else if mayTell && change.tellable.length > 0}
						<button type="button" class="button primary" disabled={change.busy !== ''} onclick={() => change.save(true)}>{tellLabel}</button>
						<button type="button" class="button" disabled={change.busy !== ''} onclick={() => change.save(false)}>Salvar sem avisar</button>
					{:else}
						<button type="button" class="button primary" disabled={change.busy !== ''} onclick={() => change.save(false)}>Salvar sem avisar</button>
					{/if}
				{:else if change.step === 'until'}
					<button type="button" class="button primary" disabled={change.busy !== ''} onclick={() => change.giveHours()}>Continuar</button>
				{:else if change.step === 'unknown'}
					<button type="button" class="button primary" disabled={change.busy !== ''} onclick={() => change.check()}>Ver se foi salvo</button>
				{:else if change.step === 'old' || change.step === 'done'}
					<button type="button" class="button primary" onclick={() => close()}>{change.step === 'old' ? 'Ver como está agora' : 'Pronto'}</button>
				{:else}{@render forward?.()}{/if}
			</div>
		</div>
	</footer>
</dialog>

<style>
	dialog[open] {
		display: grid;
		grid-template-rows: auto 1fr auto;
	}
	dialog {
		width: 100vw;
		max-width: none;
		height: 100dvh;
		max-height: none;
		margin: 0;
		padding: 0;
		border: 0;
		background: var(--surface-raised);
		color: var(--ink);
	}
	dialog::backdrop {
		background: rgba(5, 10, 18, 0.55);
	}
	@media (min-width: 600px) {
		dialog {
			width: 560px;
			height: min(760px, calc(100dvh - 2 * var(--space-6)));
			margin: auto;
			border: 1px solid var(--line-strong);
			border-radius: var(--radius-panel);
			box-shadow: var(--shadow-overlay);
		}
	}
	header {
		display: flex;
		align-items: start;
		justify-content: space-between;
		gap: var(--space-3);
		padding: var(--space-4) var(--space-4) var(--space-2);
		border-bottom: 1px solid var(--line);
	}
	header .button {
		flex: none;
	}
	h2 {
		font: 600 20px/26px var(--font-data);
		overflow-wrap: anywhere;
	}
	h2:focus {
		outline: none;
	}
	header p {
		min-height: 22px;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.inside {
		min-height: 0;
		overflow-y: auto;
		overscroll-behavior: contain;
		padding: var(--space-4);
	}
	footer {
		padding: 0 var(--space-4) var(--space-4);
		border-top: 1px solid var(--line);
	}
	.note {
		display: flex;
		align-items: center;
		height: 52px;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
	}
	.error {
		color: var(--danger);
	}
	/* "Voltar" has a corner of its own, and there is always room for the two buttons of the last step: none of them moves when another appears. */
	.buttons {
		display: grid;
		grid-template-columns: 88px 1fr;
		gap: var(--space-2);
		min-height: 96px;
	}
	.forward {
		display: grid;
		align-content: start;
		gap: var(--space-2);
	}
	fieldset {
		margin: var(--space-4) 0 0;
		padding: var(--space-3);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	legend,
	strong {
		font: 600 16px/24px var(--font-data);
	}
	.field {
		display: grid;
		gap: var(--space-1);
		margin-bottom: var(--space-2);
	}
	.done span {
		display: block;
	}
	.done {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.done li {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
	}
	.done span {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.untold {
		margin-top: var(--space-4);
	}
	.untold a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
</style>
