<!--
	The end of the menu's panel, for who is logged in:
	 - at every width, "Meu perfil" and the volunteers, for HR, or for who leads an activity, and the kitchen's list;
	 - on a narrow screen, their name and "Sair". Wider ones have both in the
	   bar (AccountArea.svelte).
-->
<script lang="ts">
	import { session } from '#lib/session/session.svelte.ts';
	import { KITCHEN_PATH, LEADING_PATH, MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';

	let { closeMenu }: { closeMenu: () => void } = $props();
</script>

{#if session.status === 'loggedIn' && session.problem === null}
	<a class="own-page" href="/perfil" onclick={closeMenu}>Meu perfil</a>
	{#if session.mayDo('voluntario.manage')}<a class="own-page" href={MANAGE_VOLUNTEERS_PATH} onclick={closeMenu}>Gestão de voluntários</a>
	{:else if session.mayDo('voluntario.demand')}<a class="own-page" href={LEADING_PATH} onclick={closeMenu}>Atividades que lidero</a>{/if}
	{#if session.mayDo('voluntario.read_kitchen') || session.mayDo('voluntario.read_sensitive')}<a class="own-page" href={KITCHEN_PATH} onclick={closeMenu}>Lista da cozinha</a>{/if}
	<div class="account">
		<span class="account-name">{session.user?.username}</span>
		<button type="button" class="button" disabled={session.isLoggingOut} onclick={() => session.logOut()}>Sair</button>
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
	@media (min-width: 720px) {
		.account {
			display: none;
		}
	}
</style>
