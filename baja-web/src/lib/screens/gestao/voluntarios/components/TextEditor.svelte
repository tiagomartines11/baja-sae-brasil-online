<!-- A new version of a text people accept. The one they accepted stays as it is, for them. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { askBeforeLeaving } from '#lib/screens/perfil/askBeforeLeaving.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { acceptedLine, type EventText, type EventTexts } from '../eventTexts.ts';
	import { API } from '../words.ts';

	let { program, texts, text, onsaved }: { /** Its code. */ program: string; texts: EventTexts; text: EventText; onsaved: (texts: EventTexts) => void } = $props();
	// svelte-ignore state_referenced_locally (it starts from these, and is typed over)
	const start = { title: text.title, body: text.body ?? '', url: text.url ?? '', version: text.next_version, places: text.places.filter(({ everybody }) => !everybody).map(({ key }) => key) };
	let title = $state(start.title);
	let body = $state(start.body);
	let url = $state(start.url);
	let version = $state(start.version);
	/** Where it applies from now on. What counts for every event is for HR to tick. */
	let places = $state(start.places);
	const isDirty = $derived(title !== start.title || body !== start.body || url !== start.url);
	let isSaved = false;
	askBeforeLeaving(() => isDirty && !isSaved);

	let isAsking = $state(false);
	let news: EventTexts | null = null;
	const chosen = $derived(text.places.filter(({ key }) => places.includes(key)));
	async function save() {
		news = await session.send<EventTexts>('POST', `${API}/setup/text?prog=${program}`, { event: texts.id, text: text.id, version: version.trim(), title: title.trim(), body: body.trim() || null, url: url.trim() || null, places });
		isSaved = true;
	}
	function closed() {
		isAsking = false;
		if (news !== null) onsaved(news);
	}
</script>

<h2>{text.title}</h2>
<p>Versão {text.version}. {acceptedLine(text)}</p>
<p class="muted">{texts.may_decide ? 'O que você salvar é uma versão nova. Quem já aceitou continua com as palavras que aceitou.' : 'Só o RH de voluntários muda um texto que as pessoas aceitam.'}</p>
<fieldset disabled={!texts.may_decide}>
	<legend class="visually-hidden">A versão nova</legend>
	<label><span>Título</span><input class="input" maxlength="200" bind:value={title} /></label>
	<label><span>Texto</span><textarea class="input" rows="16" bind:value={body}></textarea></label>
	<label><span>Endereço do texto completo (se houver)</span><input class="input" type="url" maxlength="500" placeholder="https://…" bind:value={url} /></label>
	<label class="version"><span>Nome da versão nova</span><input class="input" maxlength="20" bind:value={version} /></label>
	<h3>Passa a valer em</h3>
	<div class="places">
		{#each text.places as place (place.key)}
			<label class="choice">
				<input type="checkbox" value={place.key} bind:group={places} />
				<span><strong>{place.name}</strong><small>{place.effect}{#if place.also_in.length > 0}&nbsp;As mesmas perguntas são usadas em {place.also_in.join(' e ')}: lá também muda.{/if}</small></span>
			</label>
		{/each}
	</div>
</fieldset>
{#if texts.may_decide}
	<button type="button" class="button primary" disabled={!isDirty || places.length === 0} onclick={() => (isAsking = true)}>Salvar a versão nova</button>
	<p class="muted">{!isDirty ? 'Nada mudou no texto.' : places.length === 0 ? 'Escolha onde ela passa a valer.' : 'Dá para conferir antes de confirmar.'}</p>
{/if}

{#if isAsking}
	<ConfirmDialog title="Salvar a versão {version}?" confirmLabel="Salvar" errorLines={3} confirm={save} onclose={closed}>
		<p>Ela passa a valer agora em:</p>
		<ul>{#each chosen as place (place.key)}<li><strong>{place.name}.</strong> {place.effect}</li>{/each}</ul>
		<p>Depois de salva, uma versão não muda: para corrigir, crie outra.</p>
	</ConfirmDialog>
{/if}

<style>
	h2 {
		font: 600 20px/28px var(--font-data);
	}
	h3 {
		margin: var(--space-4) 0 var(--space-2);
		font: 600 16px/24px var(--font-data);
	}
	fieldset {
		min-width: 0;
		max-width: 760px;
		margin: var(--space-4) 0;
		padding: 0;
		border: 0;
	}
	label:not(.choice) {
		display: grid;
		gap: var(--space-1);
		margin-bottom: var(--space-4);
	}
	.version {
		max-width: 240px;
	}
	.places {
		display: grid;
		gap: var(--space-2);
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	.muted {
		margin-top: var(--space-1);
		color: var(--ink-muted);
	}
	ul {
		margin: 0;
		padding-left: var(--space-4);
	}
</style>
