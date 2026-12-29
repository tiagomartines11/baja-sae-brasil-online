<!--
	The right end of the bar: the person's name and "Sair", or "Entrar".

	It always takes the same room, so nothing beside it moves when the answer
	about who is logged in arrives. On a narrow screen only the name fits;
	"Sair" is then in the menu (SiteMenu.svelte).
-->
<script lang="ts">
	import { loginAddress } from '#lib/session/loginTrip.ts';
	import { session } from '#lib/session/session.svelte.ts';

	let {
		currentAddress,
		logOut
	}: {
		/** Path and "?..." of the page being shown, to come back to after the login. */
		currentAddress: string;
		/** The layout's: it warns first when something was not sent yet. */
		logOut: () => void;
	} = $props();
</script>

<div class="account">
	{#if session.problem !== null}
		<!-- Not a link: leaving this page would lose what was typed in it. -->
		<button type="button" class="entry" onclick={() => (session.isDialogOpen = true)}>Entrar</button>
	{:else if session.status === 'loggedIn'}
		<a class="name" href="/perfil" title="Meu perfil">{session.user?.username}</a>
		<button type="button" class="entry log-out" disabled={session.isLoggingOut} onclick={logOut}>Sair</button>
	{:else if session.status !== 'loading'}
		<a class="entry" href={loginAddress(currentAddress)}>Entrar</a>
	{/if}
</div>

<style>
	.account {
		display: flex;
		align-items: center;
		justify-content: flex-end;
		gap: var(--space-3);
		width: var(--account-width); /* from SiteFrame.svelte */
		/* The name is lower than the buttons: without this, the box would change height. */
		height: 40px;
	}
	.name {
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
		/* As tall as the button beside it, to touch. */
		padding: 10px 0;
		color: var(--ink);
		font: 600 15px/20px var(--font-data);
		text-decoration: none;
	}
	.name:hover {
		text-decoration: underline;
	}
	.entry {
		display: flex;
		flex: none;
		align-items: center;
		height: 40px;
		padding: 0 var(--space-4);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink);
		font: 600 15px/20px var(--font-data);
		text-decoration: none;
		white-space: nowrap;
		cursor: pointer;
	}
	.entry:hover {
		border-color: var(--action);
		color: var(--action);
	}
	.log-out {
		display: none;
	}
	@media (min-width: 840px) {
		.log-out {
			display: flex;
		}
	}
</style>
