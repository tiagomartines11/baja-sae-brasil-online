<!--
	The person's photo: the one we have, and choosing, taking or deleting one.

	Unlike the other fields it is saved at once, with "Usar esta foto" in the
	dialog that cuts it: a photo is too big to be sent with everything else.
	The draft then has the saved card.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import type { CardDraft } from '../cardDraft.svelte.ts';
	import { photoAddress, type CardOf, type Profile } from '../cards.ts';
	import { HeldHeight } from '../heldHeight.svelte.ts';
	import PhotoCrop from '../photo/PhotoCrop.svelte';
	import { ACCEPTED, PhotoProblem, readPhoto } from '../photo/readPhoto.ts';
	import FieldFrame from './FieldFrame.svelte';
	import PrivacyLine from './PrivacyLine.svelte';

	let {
		draft,
		privacy,
		mayDelete = false,
		onsaved
	}: { draft: CardDraft; privacy: Profile['privacy']; mayDelete?: boolean; onsaved?: (card: CardOf<'photo'>) => void } = $props();

	const card = $derived(draft.card as CardOf<'photo'>);
	const asked = $derived(card.fields.photo);
	const removed = $derived(card.data.removed);
	const changed = $derived(card.data.changed);
	const box = new HeldHeight();
	let chooser = $state<HTMLInputElement>();
	/** The one being cut. */
	let picture = $state.raw<ImageBitmap | null>(null);
	let isDeleting = $state(false);

	async function choose(event: Event & { currentTarget: HTMLInputElement }) {
		const field = event.currentTarget;
		const file = field.files?.[0];
		field.value = ''; // the same file again must also be a change
		if (file === undefined) return;
		draft.takeErrors({});
		try {
			picture = await readPhoto(file);
		} catch (cause) {
			if (!(cause instanceof PhotoProblem)) throw cause;
			draft.takeErrors({ photo: cause.message });
		}
	}
	function closeCrop() {
		picture?.close();
		picture = null;
	}

	async function save(photo: string) {
		const body = { photo, privacy_id: privacy.id };
		take((await session.send<{ card: CardOf<'photo'> }>('PUT', '/profile/photo', body)).card);
	}
	async function remove() {
		take((await session.send<{ card: CardOf<'photo'> }>('DELETE', '/profile/photo', {})).card);
	}
	async function closeDelete() {
		isDeleting = false;
		await tick();
		// Deleted: the button they had pressed is gone.
		if (card.data.photo === null) chooser?.focus({ preventScroll: true });
	}
	function take(saved: CardOf<'photo'>) {
		box.beforeChange();
		draft.replace(saved);
		onsaved?.(saved);
	}
</script>

{#if asked !== undefined}
	<div bind:this={box.element} style:min-height={box.style}>
		<FieldFrame {draft} path="photo" label="Uma foto do seu rosto" why={asked.why} isOptional={!asked.is_required} isGroup>
			{#snippet children({ describedBy, isWrong })}
				{#if removed !== null}
					<p class="note removed"><strong>O RH retirou a foto que você tinha enviado.</strong> Motivo: {removed.reason}</p>
				{:else if changed !== null}
					<p class="note"><strong>O RH escolheu esta foto para o seu cadastro.</strong> Motivo: {changed.reason}<br />Se preferir outra, é só trocar.</p>
				{/if}
				<div class="photo">
					<div class="frame">
						{#if card.data.photo !== null}<img src={photoAddress(card.data.photo, 'large')} alt="A sua foto" width="148" height="148" />{:else}<span aria-hidden="true">Sem foto</span>{/if}
					</div>
					<div class="buttons">
						<label class="button">
							<input type="file" class="visually-hidden" accept={ACCEPTED} aria-describedby={describedBy} aria-invalid={isWrong} bind:this={chooser} onchange={choose} />
							{card.data.photo === null ? 'Escolher foto' : 'Trocar a foto'}
						</label>
						<!-- Only where there is a camera at hand: elsewhere it would open the same window. -->
						<label class="button camera">
							<input type="file" class="visually-hidden" accept={ACCEPTED} capture="user" onchange={choose} />
							Tirar foto
						</label>
						{#if mayDelete && card.data.photo !== null}<button type="button" class="button quiet" onclick={() => (isDeleting = true)}>Apagar a foto</button>{/if}
					</div>
				</div>
			{/snippet}
		</FieldFrame>
	</div>
{/if}

{#if picture !== null}
	<PhotoCrop {picture} {save} onclose={closeCrop}>
		{#if !privacy.was_seen}<PrivacyLine {privacy} action="usar esta foto" />{/if}
	</PhotoCrop>
{/if}
{#if isDeleting}
	<ConfirmDialog title="Apagar a sua foto?" confirmLabel="Apagar" confirm={remove} onclose={closeDelete}>
		<p>Os outros voluntários não vão mais ver a sua foto.{#if asked?.is_required}&nbsp;Sem ela, você não consegue enviar o seu cadastro.{/if}</p>
	</ConfirmDialog>
{/if}

<style>
	.note {
		margin-bottom: var(--space-3);
		padding: var(--space-3) var(--space-4);
		border-radius: var(--radius-control);
		background: var(--info-soft);
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	.removed {
		background: var(--warn-soft);
	}
	.photo {
		display: flex;
		gap: var(--space-4);
		margin-top: var(--space-2);
	}
	/* As tall as three buttons: with one more or one less, nothing below moves. */
	.frame {
		display: grid;
		flex: none;
		place-items: center;
		width: 148px;
		height: 148px;
		overflow: hidden;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-panel);
		background: var(--surface-sunken);
		color: var(--ink-muted);
		font-size: 15px;
	}
	img {
		display: block;
		width: 100%;
		height: 100%;
		object-fit: cover;
	}
	.buttons {
		display: grid;
		flex: 1;
		align-content: start;
		gap: var(--space-2);
		max-width: 220px;
	}
	/* The field itself is not seen, so its label shows where the keyboard is. */
	label {
		position: relative;
	}
	label:has(:focus-visible) {
		outline: 2px solid var(--focus);
		outline-offset: 2px;
	}
	.camera {
		display: none;
	}
	@media (hover: none) and (pointer: coarse) {
		.camera {
			display: inline-flex;
		}
	}
</style>
