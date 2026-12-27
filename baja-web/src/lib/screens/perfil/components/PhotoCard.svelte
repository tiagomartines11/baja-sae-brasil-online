<!-- "Foto" in "Meu perfil". It has no "Editar": a photo is saved as soon as it is chosen. -->
<script lang="ts">
	import { CardDraft } from '../cardDraft.svelte.ts';
	import { CARD_TEXTS, type CardOf, type Profile } from '../cards.ts';
	import PhotoField from './PhotoField.svelte';

	let { card, privacy, onsaved }: { card: CardOf<'photo'>; privacy: Profile['privacy']; onsaved: (card: CardOf<'photo'>) => void } = $props();

	const draft = $derived(new CardDraft(card));
</script>

<section aria-labelledby="card-photo" data-card="photo">
	<h2 id="card-photo">{CARD_TEXTS.photo.title}</h2>
	<PhotoField {draft} {privacy} {onsaved} mayDelete />
</section>

<style>
	section {
		padding: var(--space-3) var(--space-4) var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		background: var(--surface);
	}
	h2 {
		min-height: 48px;
		font: 700 22px/48px var(--font-display);
	}
</style>
