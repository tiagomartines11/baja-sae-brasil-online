<!--
	The small photo of somebody in a list, or their initials.

	    <PersonPhoto code={person.photo} name={person.name} />

	`code` is what the API has in "photo"; null: they have none.

	- The box always has the same size, so nothing moves when the photo arrives.
	- The initials are under the photo. They stay when there is none, while it
	  loads, and when the server says 404, which is normal: they changed it a
	  moment ago, or whoever is looking may not see it.
	- A photo is asked for only when it is close to being on the screen.
	- The name is written beside it, so a screen reader is told nothing here.
	  Nothing may depend on seeing the photo.
-->
<script lang="ts">
	import { photoAddress } from '#lib/screens/perfil/cards.ts';
	import { initialsOf } from './initials.ts';

	let {
		code,
		name,
		pixels = 40
	}: {
		code: string | null;
		name: string;
		/** The side of the square. The picture itself has 256, enough for up to 128 on a sharp screen. */
		pixels?: number;
	} = $props();

	/** The photo that did not come. Kept by its code: another photo of the same person is tried again. */
	let missing = $state<string | null>(null);
</script>

<span class="photo" style:--side="{pixels}px" aria-hidden="true">
	{initialsOf(name)}
	{#if code !== null && code !== missing}<img src={photoAddress(code, 'small')} alt="" width={pixels} height={pixels} loading="lazy" decoding="async" onerror={() => (missing = code)} />{/if}
</span>

<style>
	.photo {
		position: relative;
		display: inline-grid;
		flex: none;
		place-items: center;
		width: var(--side);
		height: var(--side);
		overflow: hidden;
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink-muted);
		font: 600 calc(var(--side) * 0.38) / 1 var(--font-data);
	}
	img {
		position: absolute;
		inset: 0;
		width: 100%;
		height: 100%;
		object-fit: cover;
	}
</style>
