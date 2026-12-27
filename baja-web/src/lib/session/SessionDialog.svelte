<!--
	Shown over any page when its session ended, or when somebody else logged in.
	The page behind stays exactly as it was, with everything typed in it.

	"Entrar de novo" opens a second window for the login. It opens from a press,
	so browsers do not block it. When the login is done there, this window
	notices by itself (session.svelte.ts) and the dialog closes.
-->
<script lang="ts">
	import { site } from '#site';
	import { LOGIN_PATH } from './loginTrip.ts';
	import { session } from './session.svelte.ts';

	let dialog = $state<HTMLDialogElement>();
	const problem = $derived(session.problem);

	// showModal(): the browser keeps the keyboard inside the dialog, and gives
	// it back to the field the person was in when the dialog closes.
	$effect(() => {
		if (!dialog) return;
		if (session.isDialogOpen && !dialog.open) dialog.showModal();
		else if (!session.isDialogOpen && dialog.open) dialog.close();
	});

	// "trocar=1": show the form even though somebody is logged in.
	const loginWindow = $derived(`${LOGIN_PATH}?janela=1${problem?.kind === 'otherPerson' ? '&trocar=1' : ''}`);

	function openLogin(event: MouseEvent) {
		// If the browser refuses the small window, the link opens a tab instead.
		if (window.open(loginWindow, `${site.id}-entrar`, 'popup,width=480,height=760')) event.preventDefault();
	}
</script>

<dialog bind:this={dialog} aria-labelledby="session-dialog-title" onclose={() => (session.isDialogOpen = false)}>
	<!-- As tall for both messages: one can turn into the other while the
	     person is reaching for a button, which must not move. -->
	<div class="message">
		{#if problem?.kind === 'ended'}
			<h2 id="session-dialog-title">Sua sessão terminou</h2>
			<p>O que você digitou continua nesta página. Entre de novo para poder salvar.</p>
		{:else if problem?.kind === 'otherPerson'}
			<h2 id="session-dialog-title">Outra pessoa entrou neste navegador</h2>
			<p>
				Esta página foi aberta por <strong>{problem.owner}</strong>, mas agora quem está conectado é
				<strong>{problem.now}</strong>. Nada foi enviado, e o que foi digitado continua aqui.
			</p>
		{/if}
	</div>
	<div class="actions">
		<a class="button primary" href={loginWindow} target="_blank" onclick={openLogin}>
			{problem?.kind === 'otherPerson' ? `Entrar como ${problem.owner}` : 'Entrar de novo'}
		</a>
		<button type="button" class="button quiet" onclick={() => (session.isDialogOpen = false)}>Agora não</button>
		<!-- Last: it appears below the others and pushes neither. -->
		{#if problem?.kind === 'otherPerson'}
			<button type="button" class="button" onclick={() => location.reload()}>
				Descartar e continuar como {problem.now}
			</button>
		{/if}
	</div>
</dialog>

<style>
	dialog {
		width: min(440px, calc(100vw - 2 * var(--space-4)));
		/* Held at the top: in the middle, growing would move everything in it. */
		margin-top: 12vh;
		padding: var(--space-6);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-panel);
		background: var(--surface-raised);
		color: var(--ink);
		box-shadow: var(--shadow-overlay);
	}
	dialog::backdrop {
		background: rgba(5, 10, 18, 0.55);
	}
	.message {
		min-height: 160px;
	}
	h2 {
		font: 600 20px/28px var(--font-data);
	}
	p {
		margin-top: var(--space-2);
		overflow-wrap: anywhere;
	}
	.actions {
		display: grid;
		gap: var(--space-2);
		margin-top: var(--space-6);
	}
</style>
