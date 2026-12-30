<!--
	The draft and the published version, one at a time and never alike: the draft
	is a form in a broken orange frame, and what applies is text in a green one.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import { askBeforeLeaving } from '#lib/screens/perfil/askBeforeLeaving.svelte.ts';
	import { clockLabel, momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { UNDOES_APPROVAL } from '../rounds.ts';
	import { NO_RULES, publicTexts, RulesEditor, type RulesPage } from '../rulesEditor.svelte.ts';
	import { API, type ManagedProgram } from '../words.ts';
	import RulesForm from './RulesForm.svelte';
	import RulesReading from './RulesReading.svelte';

	let { program, page: first }: { program: ManagedProgram; page: RulesPage } = $props();
	// svelte-ignore state_referenced_locally (another round makes another page: WithRound)
	let page = $state.raw(first);
	// svelte-ignore state_referenced_locally
	let editor = $state.raw(first.draft === null ? null : new RulesEditor(first.draft.rules, true));
	// svelte-ignore state_referenced_locally
	let isOnDraft = $state(first.draft !== null);
	let isBusy = $state(false);
	/** What is about to be published, as it is in the question. */
	let publishing = $state.raw<{ number: number; texts: string[] } | null>(null);
	let outcome = $state('');
	let problem = $state('');
	let area = $state<HTMLElement>();

	const isDirty = $derived(editor?.isDirty ?? false);
	const nextNumber = $derived(page.draft?.number ?? (page.published?.number ?? 0) + 1);
	askBeforeLeaving(() => editor?.isTyped ?? false);

	function begin() {
		editor = new RulesEditor(page.published?.rules ?? NO_RULES, false);
		isOnDraft = true;
	}

	const send = (path: string, body: object) => session.send<RulesPage>('POST', `${API}/round/${path}?prog=${program.id}`, { round: page.id, seen: page.draft?.mark ?? page.published?.mark ?? null, ...body });

	async function save() {
		if (editor === null) return;
		isBusy = true;
		outcome = problem = '';
		const sent = editor.rules();
		try {
			page = await send('rules', { rules: sent });
			editor.saved(sent);
			outcome = `Rascunho salvo às ${clockLabel(page.draft?.updated_at ?? new Date().toISOString())}.`;
		} catch (cause) {
			if (cause instanceof ApiError && Object.keys(cause.fields).length > 0) {
				problem = 'Nada foi salvo: corrija o que está marcado.';
				const where = editor.refuse(cause.fields);
				await tick();
				area?.querySelector<HTMLElement>(`[data-place="${where}"]`)?.focus();
			} else problem = cause instanceof ApiError ? cause.message : 'Nada foi salvo. Tente de novo em instantes.';
		} finally {
			isBusy = false;
		}
	}

	async function publish() {
		page = await send('rules/publish', {});
		editor = null;
		isOnDraft = false;
		outcome = problem = '';
	}
	const ask = () => (publishing = editor && { number: nextNumber, texts: publicTexts(editor.rules()) });
	async function closed() {
		publishing = null;
		// The button that asked went away with the draft.
		if (editor !== null) return;
		await tick();
		area?.focus();
	}
</script>

{#if editor !== null && page.published !== null}
	<div class="which" role="group" aria-label="Qual versão mostrar">
		<button type="button" class="button" aria-pressed={isOnDraft} onclick={() => (isOnDraft = true)}>Rascunho da versão {nextNumber}</button>
		<button type="button" class="button" aria-pressed={!isOnDraft} onclick={() => (isOnDraft = false)}>Versão {page.published.number}, a que vale</button>
	</div>
{/if}

{#if editor !== null && isOnDraft}
	<section class="version draft" aria-labelledby="version" bind:this={area} tabindex="-1">
		<header>
			<StatusFlag kind="warn" text="RASCUNHO" />
			<h2 id="version">Versão {nextNumber}: ainda não vale</h2>
			<p>{page.draft === null ? 'Ainda não foi salvo.' : `Salvo em ${momentLabel(page.draft.updated_at)}. Enquanto ele existir, é com ele que a seleção roda. Para aprovar a seleção, é preciso publicar.`} Só o RH lê.</p>
		</header>
		<RulesForm {editor} {page} />
		<div class="bar">
			<p role="status" class:problem={problem !== ''}>{problem || (isDirty ? 'Há mudanças não salvas.' : outcome || 'Tudo salvo.')}</p>
			<button type="button" class="button primary" disabled={isBusy || !isDirty} onclick={save}>Salvar o rascunho</button>
			{#if program.may_approve}<button type="button" class="button" disabled={isBusy || isDirty} onclick={ask}>Publicar a versão {nextNumber}</button>{/if}
		</div>
		{#if !program.may_approve}<p>Quem publica é o RH de voluntários.</p>{/if}
	</section>
{:else if page.published !== null}
	<section class="version published" aria-labelledby="version" bind:this={area} tabindex="-1">
		<header>
			<StatusFlag kind="ok" text="PUBLICADA" />
			<h2 id="version">Versão {page.published.number}: é a que vale</h2>
			<p>Publicada em {momentLabel(page.published.published_at)}{#if page.published.by !== null}, por {page.published.by}{/if}. Ela não muda mais.</p>
			{#if editor === null}<button type="button" class="button" onclick={begin}>Escrever a versão {nextNumber}</button>{/if}
		</header>
		<RulesReading rules={page.published.rules} rounds={page.other_rounds} kind={page.kind} />
	</section>
{:else}
	<p>Esta rodada ainda não tem regras. Elas dizem quem pode participar e quem vai na frente.</p>
	<p class="begin"><button type="button" class="button primary" onclick={begin}>Escrever as regras</button></p>
{/if}

{#if publishing !== null}
	{@const { number, texts } = publishing}
	<ConfirmDialog title="Publicar a versão {number} das regras?" confirmLabel="Publicar" confirm={publish} onclose={closed}>
		<p><strong>Depois de publicada, ela não muda mais.</strong> Para mudar algo, será preciso escrever outra versão.</p>
		{#if texts.length > 0}
			<p>Qualquer pessoa vai poder ler:</p>
			<ul>{#each texts as text, index (index)}<li>{text}</li>{/each}</ul>
		{/if}
		{#if page.has_approval}<p>{UNDOES_APPROVAL}</p>{/if}
	</ConfirmDialog>
{/if}

<style>
	.which {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-bottom: var(--space-4);
	}
	.which [aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
	}
	.version {
		padding: var(--space-4);
		border: 2px solid var(--ok);
		border-radius: var(--radius-panel);
	}
	.version:focus-visible {
		outline-offset: 4px;
	}
	.draft {
		border: 2px dashed var(--warn);
	}
	header {
		margin-bottom: var(--space-6);
	}
	h2 {
		margin-top: var(--space-2);
		font: 700 26px/32px var(--font-display);
	}
	header button,
	.begin {
		margin-top: var(--space-3);
	}
	/* The buttons are at hand anywhere on a long page. */
	.bar {
		position: sticky;
		bottom: 0;
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-3);
		margin: 0 calc(-1 * var(--space-4));
		padding: var(--space-3) var(--space-4);
		border-top: 1px solid var(--line-strong);
		background: var(--surface-raised);
	}
	/* Two lines on a phone, whatever it says. */
	.bar p {
		flex: 1 1 260px;
		min-height: 48px;
		align-content: center;
	}
	.problem {
		color: var(--danger);
		font-weight: 600;
	}
	ul {
		margin: 0;
		padding-left: var(--space-6);
	}
</style>
