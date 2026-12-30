<!--
	The end of the menu's panel, for who is logged in:
	 - at every width, "Meu perfil" and the volunteers, for HR, or for who leads an activity, and the kitchen's list;
	 - on a narrow screen, their name and "Sair". Wider ones have both in the
	   bar (AccountArea.svelte).
-->
<script lang="ts">
	import { session } from '#lib/session/session.svelte.ts';
	import { ownPages } from '#lib/site/ownPages.ts';

	let { closeMenu, logOut }: { closeMenu: () => void; /** The layout's: it warns first when something was not sent yet. */ logOut: () => void } = $props();
</script>

{#if session.status === 'loggedIn' && session.problem === null}
	<a class="own-page" href="/perfil" onclick={closeMenu}>Meu perfil</a>
	{#each ownPages(session) as { label, path } (path)}<a class="own-page" href={path} onclick={closeMenu}>{label}</a>{/each}
	<div class="account">
		<span class="account-name">{session.user?.username}</span>
		<button type="button" class="button" disabled={session.isLoggingOut} onclick={logOut}>Sair</button>
	</div>
{/if}

<style>
	/* As the sections above them (SiteMenu.svelte). */
	.own-page {
		display: flex;
		align-items: center;
		min-height: 44px;
		margin-top: var(--space-3);
		padding: 0 var(--space-2);
		border-radius: var(--radius-control);
		color: var(--ink);
		font: 600 16px/20px var(--font-data);
		text-decoration: none;
	}
	.own-page:hover {
		background: var(--surface);
	}
	.account {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		margin-top: var(--space-3);
		padding-top: var(--space-3);
		border-top: 1px solid var(--line);
	}
	.account-name {
		min-width: 0;
		overflow-wrap: anywhere;
		font: 600 15px/20px var(--font-data);
	}
	@media (min-width: 840px) {
		.account {
			display: none;
		}
	}
</style>
