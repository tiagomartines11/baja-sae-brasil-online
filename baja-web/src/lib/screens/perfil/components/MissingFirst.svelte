<!--
	What is missing from the profile, asked before something that needs it. It
	is saved in the profile, card by card, and then the page goes on.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import { askBeforeLeaving } from '../askBeforeLeaving.svelte.ts';
	import type { Profile } from '../cards.ts';
	import type { MissingData } from '../missingData.svelte.ts';
	import MissingFields from './MissingFields.svelte';
	import PrivacyLine from './PrivacyLine.svelte';

	let { asked, privacy, onsaved }: { asked: MissingData; privacy: Profile['privacy']; /** Gets what comes next. */ onsaved: () => Promise<void> } = $props();

	let box = $state<HTMLElement>();
	let isBusy = $state(false);
	askBeforeLeaving(() => !isBusy && asked.isDirty);

	async function save(event: SubmitEvent) {
		event.preventDefault();
		if (isBusy) return;
		isBusy = true;
		const isSaved = await asked.save(privacy.id);
		if (isSaved) await onsaved();
		isBusy = false;
		if (isSaved) return;
		await tick();
		const wrong = box?.querySelector<HTMLElement>('[aria-invalid="true"], .message:not(:empty)');
		// The message of a question is not a field: its first choice is.
		(wrong?.matches('.message') ? wrong.closest('fieldset, .field')?.querySelector<HTMLElement>('input, textarea') : wrong)?.focus();
	}
</script>

<form novalidate bind:this={box} onsubmit={save}>
	<MissingFields {asked} {privacy} />
	<PrivacyLine {privacy} action="continuar" />
	<p class="failure" role="alert">{asked.failure}</p>
	<button type="submit" class="button primary" disabled={isBusy}>Continuar</button>
</form>

<style>
	.failure {
		min-height: 24px;
		color: var(--danger);
		font-size: 15px;
	}
	.button {
		width: 100%;
		min-height: 52px;
	}
	@media (min-width: 600px) {
		.button {
			width: auto;
		}
	}
</style>
