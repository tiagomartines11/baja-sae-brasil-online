<!--
	/voluntarios/resposta?evento=...&parte=...&item=...: the questions somebody
	with a place still has to answer, such as what they eat.
-->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import type { components } from '#lib/api/app-api.d.ts';
	import ItemForm from '#lib/screens/voluntarios/components/ItemForm.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { signupPath, VOLUNTEER_PATH } from '#lib/screens/voluntarios/nextStep.ts';
	import { goWhenUnknown } from '#lib/screens/voluntarios/unknownPerson.svelte.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';

	type Item = components['schemas']['VolunteerItem'];

	const codeOf = (name: string) => (browser ? page.url.searchParams.get(name) : null);
	const [event, part, item] = $derived([codeOf('evento'), codeOf('parte'), codeOf('item')]);
	const query = $derived(event === null || part === null || item === null ? null : `?event=${encodeURIComponent(event)}&part=${encodeURIComponent(part)}&item=${encodeURIComponent(item)}`);
	$effect(() => {
		if (query === null) void goto(VOLUNTEER_PATH, { replaceState: true });
	});
	const screen = loadScreen<Item>(() => (query === null ? null : `/volunteer/signup/item${query}`));
	goWhenUnknown(screen);
</script>

<svelte:head><title>O que falta responder - {site.name}</title></svelte:head>

<div class="page">
	<h1>O que falta responder</h1>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para responder.">
		{#snippet children(data: Item)}
			<h2>{data.item.name}</h2>
			<p class="event">{data.event.name}, {data.part.name}{#if data.item.deadline !== null}. {data.item.is_late ? `O prazo era ${momentLabel(data.item.deadline)}, mas você ainda pode responder.` : `Até ${momentLabel(data.item.deadline)}.`}{/if}</p>
			{#if data.item.help !== null}<p>{data.item.help}</p>{/if}
			{#key data}<ItemForm {data} query={query ?? ''} onsent={() => goto(signupPath(data.event.code))} />{/key}
		{/snippet}
	</LoadedPage>
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-3);
		color: var(--ink-muted);
		font: 600 18px/24px var(--font-data);
	}
	h2 {
		margin-bottom: var(--space-1);
		font: 700 26px/32px var(--font-display);
	}
	.event {
		color: var(--ink-muted);
	}
</style>
