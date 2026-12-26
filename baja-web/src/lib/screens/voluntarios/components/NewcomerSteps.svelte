<!--
	Under the login form, for somebody who came from the volunteers' page and
	has no account yet. The account is the forum's, and the forum does not bring
	anybody back here: so its page opens in another tab, and this one waits.
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount } from 'svelte';
	import { session } from '#lib/session/session.svelte.ts';

	// They may have logged in on the forum, to try it. Then this page goes on by itself.
	onMount(() => {
		const askAgain = () => {
			if (!document.hidden && session.status === 'loggedOut') void session.ask();
		};
		document.addEventListener('visibilitychange', askAgain);
		return () => document.removeEventListener('visibilitychange', askAgain);
	});
</script>

<section aria-labelledby="steps-title">
	<h2 id="steps-title">Ainda não tem conta?</h2>
	<p>A sua conta é a do fórum do {site.shortName}. São três passos:</p>
	<ol>
		<li>
			<strong>Crie a conta no fórum.</strong>
			<a href={session.loginForm?.register_url} target="_blank" rel="noopener">Abrir o fórum em outra aba</a>
		</li>
		<li><strong>Confirme pelo e-mail.</strong> O fórum manda um link para você. Olhe também no spam.</li>
		<li><strong>Volte para esta página e entre.</strong> Deixe esta aba aberta. Se fechar, volte por <b>{import.meta.env.SSR ? '' : location.host}/voluntarios</b>.</li>
	</ol>
</section>

<style>
	section {
		width: min(400px, 100%);
		margin: var(--space-8) auto 0;
		padding-top: var(--space-6);
		border-top: 1px solid var(--line);
	}
	h2 {
		font: 600 20px/28px var(--font-data);
	}
	ol {
		display: grid;
		gap: var(--space-3);
		margin: var(--space-3) 0 0;
		padding-left: var(--space-6);
	}
	a {
		display: block;
		padding: 10px 0;
		color: var(--link);
	}
	b {
		overflow-wrap: anywhere;
	}
</style>
