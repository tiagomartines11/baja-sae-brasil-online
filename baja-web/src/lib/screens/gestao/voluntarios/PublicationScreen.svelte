<!-- Publishing the result of a round: what everybody will read, and the name of the round typed before it goes out. It cannot be undone. -->
<script lang="ts">
	import Notice from '#lib/components/Notice.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { roundAddress, type RoundHead } from './rounds.ts';
	import { countsOf, type Publication } from './selection.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const screen = loadScreen<Publication>(() => `${API}/round/publication?prog=${program.id}&round=${round.id}`);
	let typed = $state('');
	let isBusy = $state(false);
	let error = $state('');
	let heading = $state<HTMLElement>();

	const isTyped = (page: Publication) => typed.trim().toLowerCase() === page.name.trim().toLowerCase();

	async function publish(event: SubmitEvent, page: Publication) {
		event.preventDefault();
		if (!isTyped(page) || isBusy) {
			error = isBusy ? '' : `Digite “${page.name}”, o nome desta rodada.`;
			return;
		}
		isBusy = true;
		error = '';
		try {
			screen.data = await session.send<Publication>('POST', `${API}/round/publish?prog=${program.id}`, { round: round.id, name: typed, seen: page.counts });
			heading?.focus({ preventScroll: true });
		} catch (cause) {
			error = cause instanceof ApiError ? Object.values(cause.fields).join(' ') || cause.message : 'Não deu certo. Recarregue a página para ver se o resultado saiu.';
		} finally {
			isBusy = false;
		}
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children(page: Publication)}
		<h2 tabindex="-1" bind:this={heading}>{page.published_at === null ? 'Antes de publicar' : `Publicado em ${momentLabel(page.published_at)}${page.published_by === null ? '' : ` por ${page.published_by}`}`}</h2>
		<!-- Without an approval there is nothing to count yet. -->
		{#if page.blocked === null}<dl>
			{#each countsOf(page.counts) as { name, count, note } (name)}
				<div><dt>{name}</dt><dd>{count}</dd>{#if note !== ''}<dd class="note">{note}</dd>{/if}</div>
			{/each}
		</dl>{/if}
		<div class="rest">
			{#if page.published_at !== null}
				<p>Cada pessoa já vê o resultado na página dela, e recebe um e-mail. Os e-mails saem aos poucos.</p>
			{:else}
				{#if page.blocked !== null}
					<Notice kind="warn" title="Ainda não dá para publicar">{page.blocked} <a href={roundAddress(program.id, round.id, 'resultado')}>Abrir a seleção</a></Notice>
				{/if}
				{#if !page.asks_to_confirm}
					<Notice kind="warn" title="Ninguém vai poder confirmar">O e-mail pede que a pessoa confirme na página dela, mas esta rodada não tem o item de confirmação. Sem ele, o botão não aparece.</Notice>
				{/if}
				{#if page.blocked !== null}
					<p>Quando der, esta página mostra quantas pessoas vão ler cada resultado.</p>
				{:else if !page.may_publish}
					<p>Quem publica é o RH de voluntários.</p>
				{:else}
					<form onsubmit={(event) => publish(event, page)}>
						<p>Todos veem o resultado ao mesmo tempo, e cada um recebe um e-mail. <strong>Não dá para desfazer.</strong></p>
						<label>
							<span>Para publicar, digite o nome da rodada: <strong>{page.name}</strong></span>
							<input class="input" autocomplete="off" spellcheck="false" aria-describedby="publish-error" bind:value={typed} />
						</label>
						<p class="error" id="publish-error" role="alert">{error}</p>
						<button type="submit" class="button primary" aria-disabled={isBusy || !isTyped(page)}>{isBusy ? 'Publicando…' : 'Publicar o resultado'}</button>
					</form>
				{/if}
			{/if}
		</div>
	{/snippet}
</LoadedPage>

<style>
	h2 {
		font: 600 20px/28px var(--font-data);
	}
	h2:focus {
		outline: none;
	}
	dl {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
		gap: var(--space-4);
		max-width: 760px;
		margin: var(--space-4) 0 var(--space-6);
	}
	dt {
		color: var(--ink-muted);
	}
	dd {
		margin: 0;
		font: 600 28px/36px var(--font-data);
	}
	dd.note {
		color: var(--ink-muted);
		font: 400 15px/22px var(--font-data);
	}
	a {
		color: var(--link);
	}
	.rest,
	form {
		display: grid;
		align-content: start;
		justify-items: start;
		gap: var(--space-4);
		max-width: 640px;
	}
	.rest {
		/* The form goes away when it is published, and nothing below comes up. */
		min-height: 420px;
	}
	label {
		display: grid;
		gap: var(--space-1);
		width: 100%;
	}
	.error {
		min-height: 48px;
		color: var(--danger);
	}
</style>
