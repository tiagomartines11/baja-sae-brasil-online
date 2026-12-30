<!--
	The e-mails of an event, and the texts people accept in it: the list, or one
	of them open. Which one is in the address (&email=convite or &texto=12), so
	that "back" goes back to the list.
-->
<script lang="ts">
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import EmailEditor from './components/EmailEditor.svelte';
	import TextEditor from './components/TextEditor.svelte';
	import { acceptedLine, emailLine, type EventTexts } from './eventTexts.ts';
	import { setupAddress, type SetupEvent } from './setup.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, event }: { program: ManagedProgram; event: SetupEvent } = $props();
	const screen = loadScreen<EventTexts>(() => `${API}/setup/texts?prog=${program.id}&event=${event.id}`);
	const asked = (name: string) => (browser ? page.url.searchParams.get(name) : null);
	const [email, text] = $derived([asked('email'), asked('texto')]);
	const list = $derived(setupAddress(program.id, event.id, 'textos'));

	async function saved(now: EventTexts) {
		await goto(list);
		screen.data = now;
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children(texts: EventTexts)}
		{@const openEmail = texts.emails.find(({ code }) => code === email)}
		{@const openText = texts.texts.find(({ id }) => String(id) === text)}
		{#if openEmail !== undefined || openText !== undefined}<p><a class="back" href={list}>Todos os textos e e-mails</a></p>{/if}
		{#if openEmail !== undefined}{#key openEmail.code}<EmailEditor program={program.id} {texts} email={openEmail} onsaved={saved} />{/key}
		{:else if openText !== undefined}{#key openText.id}<TextEditor program={program.id} {texts} text={openText} onsaved={saved} />{/key}
		{:else}
			<section>
				<h2>E-mails</h2>
				<ul>
					{#each texts.emails as one (one.code)}
						<li><a href="{list}&email={one.code}">{one.name}</a><span>{emailLine(one, texts)}</span></li>
					{/each}
				</ul>
			</section>
			<section>
				<h2>Textos que as pessoas leem e aceitam</h2>
				<ul>
					{#each texts.texts as one (one.id)}
						<li><a href="{list}&texto={one.id}">{one.title}</a><span>Versão {one.version}. {acceptedLine(one)}</span></li>
					{:else}<li><span>Nenhum.</span></li>{/each}
				</ul>
			</section>
		{/if}
	{/snippet}
</LoadedPage>

<style>
	section {
		max-width: 760px;
		margin-bottom: var(--space-8);
	}
	h2 {
		margin-bottom: var(--space-2);
		font: 600 20px/28px var(--font-data);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-1) 0 var(--space-2);
		border-top: 1px solid var(--line);
	}
	a {
		display: flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
		font: 600 16px/24px var(--font-data);
	}
	.back {
		display: inline-flex;
		font-weight: 400;
	}
	li span {
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
