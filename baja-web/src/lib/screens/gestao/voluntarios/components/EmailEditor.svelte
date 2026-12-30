<!-- Writing one e-mail, beside how it would arrive. -->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { askBeforeLeaving } from '#lib/screens/perfil/askBeforeLeaving.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { campaignsOf, inserted, scopesOf, writtenFor, type EmailScope, type EventEmail, type EventTexts, type Written } from '../eventTexts.ts';
	import { API } from '../words.ts';

	let { program, texts, email, onsaved }: { /** Its code. */ program: string; texts: EventTexts; email: EventEmail; onsaved: (texts: EventTexts) => void } = $props();
	const scopes = $derived(scopesOf(email, texts));
	// svelte-ignore state_referenced_locally (it starts from these, and is typed over)
	let scope = $state<EmailScope>(scopesOf(email, texts)[0]?.value ?? 'program');
	const saved = $derived(writtenFor(email, scope));
	/** Null: as it is saved. */
	let typed = $state.raw<Written | null>(null);
	const now = $derived(typed ?? saved);
	const isDirty = $derived(typed !== null && (typed.subject !== saved.subject || typed.body !== saved.body));
	let isSaved = false;
	askBeforeLeaving(() => isDirty && !isSaved);

	let body = $state<HTMLTextAreaElement>();
	const write = (change: Partial<Written>) => (typed = { ...now, ...change });
	function insert(field: string) {
		const [from, to] = [body?.selectionStart ?? now.body.length, body?.selectionEnd ?? now.body.length];
		const text = inserted(now.body, field, from, to);
		const end = text.indexOf(`{${field}}`, from) + field.length + 2;
		write({ body: text });
		requestAnimationFrame(() => {
			body?.focus();
			body?.setSelectionRange(end, end);
		});
	}

	let preview = $state.raw<Written | null>(null);
	let problem = $state('');
	$effect(() => {
		const { subject, body: written } = now;
		const event = typeof scope === 'number' ? scope : texts.id;
		const code = email.code;
		// Half a second after the last key.
		const wait = setTimeout(async () => {
			try {
				const answer = await session.send<Written>('POST', `${API}/setup/email/preview?prog=${program}`, { event, email: code, subject, body: written });
				if (now.subject === subject && now.body === written) [preview, problem] = [answer, ''];
			} catch (cause) {
				if (now.subject === subject && now.body === written) problem = cause instanceof ApiError ? cause.message : 'Não foi possível mostrar como fica.';
			}
		}, 500);
		return () => clearTimeout(wait);
	});

	let isAsking = $state(false);
	let news: EventTexts | null = null;
	async function save() {
		news = await session.send<EventTexts>('POST', `${API}/setup/email?prog=${program}`, { event: texts.id, email: email.code, subject: now.subject.trim(), body: now.body, campaigns: campaignsOf(scope, texts), seen: email.mark });
		isSaved = true;
	}
	function closed() {
		isAsking = false;
		if (news !== null) onsaved(news);
	}
</script>

<h2>{email.name}</h2>
{#if scopes.length === 0}<p class="muted">Você pode ler este e-mail. Quem muda é o RH de voluntários.</p>
{:else}
	<label><span>Para quais inscrições</span><select class="input scope" bind:value={scope}>{#each scopes as one (one.value)}<option value={one.value}>{one.name}</option>{/each}</select></label>
{/if}
<div class="columns">
	<div>
		<label><span>Assunto</span><input class="input" maxlength="200" readonly={scopes.length === 0} value={now.subject} oninput={(input) => write({ subject: input.currentTarget.value })} /></label>
		<label><span>Texto</span><textarea class="input" rows="16" readonly={scopes.length === 0} bind:this={body} value={now.body} oninput={(input) => write({ body: input.currentTarget.value })}></textarea></label>
		<h3>O que o sistema preenche</h3>
		<ul>
			{#each email.fields as field (field.name)}
				<li>
					<button type="button" class="as-link" disabled={scopes.length === 0} onclick={() => insert(field.name)}>{`{${field.name}}`}<span class="visually-hidden">: pôr no texto</span></button>
					<span class="muted">{field.example}{#if field.is_required}. <strong>Precisa estar no texto</strong>{/if}</span>
				</li>
			{/each}
		</ul>
	</div>
	<section aria-labelledby="as-it-arrives">
		<h3 id="as-it-arrives">Como chega</h3>
		<div class="letter" class:old={problem !== ''}>
			<strong>{preview?.subject ?? ''}</strong>
			<p>{preview?.body ?? ''}</p>
		</div>
		<p class="muted">Com uma pessoa inventada.</p>
		<!-- Always the same height, so that a message moves nothing. -->
		<p class="error" role="status">{problem}</p>
	</section>
</div>
{#if scopes.length > 0}<button type="button" class="button primary" disabled={!isDirty || problem !== ''} onclick={() => (isAsking = true)}>Salvar</button>{/if}

{#if isAsking}
	<ConfirmDialog title="Salvar “{email.name}”?" confirmLabel="Salvar" errorLines={3} confirm={save} onclose={closed}>
		<p>{scope === 'program' ? 'Vale para todos os eventos do programa que não têm um texto próprio.' : `Vale para: ${scopes.find(({ value }) => value === scope)?.name.replace(/^(Só|Todas) /, (word) => (word === 'Só ' ? 'só ' : 'todas ')) ?? ''}. Os outros eventos não mudam.`}</p>
		<p>Os e-mails que já saíram não mudam. Os que ainda estão na fila saem com o texto novo.</p>
	</ConfirmDialog>
{/if}

<style>
	h2 {
		margin-bottom: var(--space-4);
		font: 600 20px/28px var(--font-data);
	}
	h3 {
		margin: var(--space-4) 0 var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	label {
		display: grid;
		gap: var(--space-1);
		margin-bottom: var(--space-4);
	}
	.scope {
		max-width: 480px;
	}
	.columns {
		display: grid;
		gap: var(--space-6);
		margin-bottom: var(--space-6);
	}
	@media (min-width: 900px) {
		.columns {
			grid-template-columns: 1fr 1fr;
		}
		section h3 {
			margin-top: 0;
		}
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 0 var(--space-3);
		border-top: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	.muted {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.error {
		min-height: 72px;
		color: var(--danger);
	}
	/* The same height whatever is written: it scrolls. */
	.letter {
		height: 420px;
		padding: var(--space-4);
		overflow-y: auto;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-panel);
		background: var(--surface-raised);
		overflow-wrap: anywhere;
	}
	.letter p {
		margin-top: var(--space-3);
		white-space: pre-line;
	}
	.old {
		opacity: 0.6;
	}
</style>
