<!-- The end of the menu's panel on a narrow screen: who is logged in, and "Sair". Wider ones have both in the bar (AccountArea.svelte). -->
<script lang="ts">
	import { session } from '#lib/session/session.svelte.ts';
</script>

{#if session.status === 'loggedIn' && session.problem === null}
	<div class="account">
		<span class="account-name">{session.user?.username}</span>
		<button type="button" class="button" disabled={session.isLoggingOut} onclick={() => session.logOut()}>Sair</button>
	</div>
{/if}

<style>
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
