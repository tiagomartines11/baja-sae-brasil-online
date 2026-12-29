<!--
	A phone: the country in a list, Brazil first, and the number, which is
	written the way people write it there while they type.

	The list and the way of writing come a moment after the page
	(phoneCountries.ts). Before that, or if they never come, it is a plain field
	that takes the same numbers.
-->
<script lang="ts">
	import { onMount } from 'svelte';
	import type { CountryCode, PhoneEntry } from '#lib/validation/phoneCountries.ts';
	import type { CardDraft } from '../cardDraft.svelte.ts';
	import FieldFrame from './FieldFrame.svelte';

	let { draft, path }: { draft: CardDraft; path: string } = $props();

	let library = $state.raw<typeof import('#lib/validation/phoneCountries.ts') | null>(null);
	onMount(async () => {
		library = await import('#lib/validation/phoneCountries.ts').catch(() => null);
	});

	const asked = $derived(draft.card.fields[path]);
	const value = $derived((draft.read(path) as string | null) ?? '');
	/** What was typed here. It is not what the field shows any more once the draft has another value, as after saving. */
	let typed = $state.raw<PhoneEntry | null>(null);
	const entry = $derived<PhoneEntry>(typed !== null && typed.value === value ? typed : (library?.entryOfValue(value) ?? { country: 'BR', text: value, value }));
	const isBrazilian = $derived(entry.country === 'BR');

	function take(next: PhoneEntry) {
		typed = next;
		draft.write(path, next.value);
	}
	function type(event: Event & { currentTarget: HTMLInputElement }) {
		const field = event.currentTarget;
		// In the middle of the number only what they type changes: moving the
		// rest would move the place where they are typing.
		const isAtTheEnd = field.selectionStart === field.value.length;
		if (library === null) take({ ...entry, text: field.value, value: field.value });
		else if (isAtTheEnd) take(library.entryAfter(entry, field.value));
		else take({ ...library.entryOf(entry.country, field.value), text: field.value });
		// Svelte leaves the field alone when the text is what it was before this key.
		if (field.value !== entry.text) field.value = entry.text;
	}
	function leave() {
		if (library !== null && typed !== null) take(library.entryOf(entry.country, entry.text));
		draft.leave(path);
	}
	function choose(country: CountryCode) {
		if (library !== null) take(library.entryOf(country, entry.text));
	}
</script>

{#if asked !== undefined}
	<FieldFrame {draft} {path} label={isBrazilian ? 'Celular, com DDD' : 'Celular'} why={asked.why} isOptional={!asked.is_required}>
		{#snippet children({ id, describedBy, isWrong })}
			<div class="phone">
				<select class="input" aria-label="País do celular" value={entry.country ?? ''} onchange={(event) => choose(event.currentTarget.value as CountryCode)}>
					{#if entry.country === null}<option value="" disabled>Outro país</option>{/if}
					{#each library?.COUNTRIES ?? [{ code: 'BR', label: 'Brasil (+55)' }] as { code, label } (code)}<option value={code}>{label}</option>{/each}
				</select>
				<input
					{id}
					class="input"
					type="tel"
					autocomplete="tel"
					maxlength="30"
					aria-describedby={describedBy}
					aria-invalid={isWrong}
					value={entry.text}
					oninput={type}
					onblur={leave}
				/>
			</div>
		{/snippet}
	</FieldFrame>
{/if}

<style>
	.phone {
		display: grid;
		/* The same, whichever country is chosen. */
		grid-template-columns: minmax(0, 2fr) minmax(0, 3fr);
		gap: var(--space-2);
	}
	select {
		text-overflow: ellipsis;
	}
</style>
