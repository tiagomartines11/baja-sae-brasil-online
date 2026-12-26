<!--
	The login form. It posts to the forum, which owns the accounts, and the
	forum sends the browser to /entrar/retorno, with ?error=<code> when it
	refused. Used by both pages: /entrar and /entrar/retorno.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import type { LoginMessage } from './loginMessages.ts';
	import { session } from './session.svelte.ts';

	let {
		message,
		intro,
		children
	}: {
		message: LoginMessage | null;
		intro: string;
		/** Below the form: help for who came from a certain page. */
		children?: Snippet;
	} = $props();

	const form = $derived(session.loginForm);
	const isServerDown = $derived(session.status === 'unavailable');
</script>

<section>
	<h1>Entrar</h1>

	<!-- Always the same height, whatever it says: the form below must not move. -->
	<div class="slot">
		{#if isServerDown}
			<div class="message" role="alert">
				<strong>Sem conexão com o servidor</strong>
				<p>Verifique sua internet. <button type="button" class="as-link" onclick={() => session.ask()}>Tentar de novo</button></p>
			</div>
		{:else if message !== null}
			<div class="message" role="alert">
				<strong>{message.title}</strong>
				<p>
					{message.text}
					{#if message.needsForum && form}<a href={form.forum_login_url}>Entrar pelo fórum</a>{/if}
				</p>
			</div>
		{:else}
			<p class="intro">{intro}</p>
		{/if}
	</div>

	<form method="post" action={form?.action}>
		<input type="hidden" name="csrf" value={form?.csrf_token ?? ''} />
		<label for="username">Usuário</label>
		<input id="username" name="username" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" required />
		<label for="password">Senha</label>
		<input id="password" name="password" type="password" autocomplete="current-password" required />
		<label class="remember"><input type="checkbox" name="autologin" value="1" /> Lembrar-me neste aparelho</label>
		<!-- Until the server has answered there is nowhere to send the form. -->
		<button type="submit" class="button primary" disabled={form === null}>Entrar</button>
	</form>

	<p class="links">
		<a href={form?.forgot_password_url}>Esqueci minha senha</a>
		<a href={form?.register_url}>Criar conta</a>
	</p>
</section>
{@render children?.()}

<style>
	section {
		width: min(400px, 100%);
		margin: var(--space-4) auto 0;
	}
	h1 {
		font: 700 32px/40px var(--font-display);
	}
	.slot {
		display: grid;
		align-items: center;
		height: 104px;
	}
	.intro {
		color: var(--ink-muted);
	}
	.message {
		padding: var(--space-2) var(--space-3);
		border-left: 3px solid var(--danger);
		border-radius: var(--radius-control);
		background: var(--danger-soft);
		font-size: 15px;
		line-height: 20px;
	}
	form {
		display: grid;
	}
	label {
		margin-bottom: var(--space-1);
		font: 600 15px/20px var(--font-data);
	}
	input[type='text'],
	input[type='password'] {
		width: 100%;
		height: var(--size-touch);
		margin-bottom: var(--space-4);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		/* Under 16px, an iPhone zooms the page in when the field is touched. */
		font: 400 16px/24px var(--font-body);
	}
	.remember {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-height: 44px;
		margin-bottom: var(--space-3);
		cursor: pointer;
	}
	.remember input {
		width: 20px;
		height: 20px;
		margin: 0;
		accent-color: var(--action);
	}
	.links {
		display: flex;
		justify-content: space-between;
		margin-top: var(--space-3);
	}
	.links a {
		display: flex;
		align-items: center;
		min-height: 44px;
	}
	a,
	.as-link {
		color: var(--link);
	}
	.as-link {
		padding: 0;
		border: 0;
		background: none;
		font: inherit;
		text-decoration: underline;
		cursor: pointer;
	}
</style>
