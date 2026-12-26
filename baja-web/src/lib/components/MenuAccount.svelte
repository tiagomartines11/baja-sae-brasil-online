<!--
	The end of the menu's panel, for who is logged in:
	 - at every width, "Meus dados" and, for HR, the volunteers;
	 - on a narrow screen, their name and "Sair". Wider ones have both in the
	   bar (AccountArea.svelte).
-->
<script lang="ts">
	import { session } from '#lib/session/session.svelte.ts';
	import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';

	let { closeMenu }: { closeMenu: () => void } = $props();
</script>

{#if session.status === 'loggedIn' && session.problem === null}
	<a class="my-data" href="/meus-dados" onclick={closeMenu}>Meus dados</a>
	{#if session.mayDo('voluntario.manage')}<a class="my-data" href={MANAGE_VOLUNTEERS_PATH} onclick={closeMenu}>Gestão de voluntários</a>{/if}
	<div class="account">
		<span class="account-name">{session.user?.username}</span>
		<button type="button" class="button" disabled={session.isLoggingOut} onclick={() => session.logOut()}>Sair</button>
	</div>
{/if}

<style>
	/* As the sections above them (SiteMenu.svelte). */
	.my-data {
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
	.my-data:hover {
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
	@media (min-width: 720px) {
		.account {
			display: none;
		}
	}
</style>
