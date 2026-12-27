<!--
	The menu at the right of the top bar: a button that opens a small panel.

	The panel holds what does not fit in the bar itself:
	 - on a narrow screen, the site's sections and "Sair" (the bar has no room
	   for them);
	 - at every width, the choice of colour theme, "Meu perfil" and, for HR,
	   the volunteers.

	The panel floats over the page: opening it moves nothing. It closes with
	a press outside it, with Esc, or when a section is chosen.
-->
<script lang="ts">
	import { isCurrentSection, LEADING_PATH, MANAGE_VOLUNTEERS_PATH, type SiteLink } from '#lib/site/navigation.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import ThemeSwitch from './ThemeSwitch.svelte';

	let {
		links,
		currentPath
	}: {
		/** The site's sections. */
		links: SiteLink[];
		/** The path of the page being shown, to mark its section. */
		currentPath: string;
	} = $props();

	let isOpen = $state(false);
	let menu = $state<HTMLElement>();
	let opener = $state<HTMLButtonElement>();

	function closeOnPressOutside(event: PointerEvent) {
		if (isOpen && menu && !menu.contains(event.target as Node)) isOpen = false;
	}

	function closeOnEscape(event: KeyboardEvent) {
		if (isOpen && event.key === 'Escape') {
			isOpen = false;
			// Put the keyboard back on the button the visitor came from.
			opener?.focus();
		}
	}
</script>

<svelte:window onpointerdown={closeOnPressOutside} onkeydown={closeOnEscape} />

<div class="menu" bind:this={menu}>
	<button
		type="button"
		class="opener"
		aria-expanded={isOpen}
		aria-controls="site-menu-panel"
		aria-label="Menu"
		bind:this={opener}
		onclick={() => (isOpen = !isOpen)}
	>
		<!-- Three lines: the usual sign for a menu. -->
		<svg viewBox="0 0 20 20" width="20" height="20" aria-hidden="true">
			<path d="M3 5.5h14M3 10h14M3 14.5h14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
		</svg>
	</button>

	<div id="site-menu-panel" class="panel" hidden={!isOpen}>
		<!-- Only shown on a narrow screen (see the styles): wider ones have these links in the bar. -->
		<nav class="sections" aria-label="Seções">
			{#each links as link (link.label)}
				<a
					href={link.address}
					aria-current={isCurrentSection(link, currentPath) ? 'page' : undefined}
					onclick={() => (isOpen = false)}
				>
					{link.label}
				</a>
			{/each}
		</nav>

		<div class="setting">
			<span class="setting-name">Tema</span>
			<ThemeSwitch />
		</div>

		{#if session.status === 'loggedIn' && session.problem === null}
			<a class="own-page" href="/perfil" onclick={() => (isOpen = false)}>Meu perfil</a>
			{#if session.mayDo('voluntario.manage')}<a class="own-page" href={MANAGE_VOLUNTEERS_PATH} onclick={() => (isOpen = false)}>Gestão de voluntários</a>
			{:else if session.mayDo('voluntario.demand')}<a class="own-page" href={LEADING_PATH} onclick={() => (isOpen = false)}>Atividades que lidero</a>{/if}
			<div class="account">
				<span class="account-name">{session.user?.username}</span>
				<button type="button" class="button" disabled={session.isLoggingOut} onclick={() => session.logOut()}>Sair</button>
			</div>
		{/if}
	</div>
</div>

<style>
	.menu {
		position: relative;
	}
	.opener {
		display: grid;
		place-items: center;
		width: 44px;
		height: 44px;
		border: 1px solid transparent;
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink);
		cursor: pointer;
	}
	.opener:hover,
	.opener[aria-expanded='true'] {
		background: var(--surface-raised);
		border-color: var(--line);
	}

	.panel {
		/* Floats under the button, lined up with its right edge. */
		position: absolute;
		top: calc(100% + var(--space-2));
		right: 0;
		z-index: 30;
		width: 252px;
		padding: var(--space-3);
		background: var(--surface-raised);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-panel);
		box-shadow: 0 12px 32px rgba(0, 0, 0, 0.35);
	}
	.panel[hidden] {
		display: none;
	}

	.sections {
		display: grid;
		margin-bottom: var(--space-3);
		padding-bottom: var(--space-2);
		border-bottom: 1px solid var(--line);
	}
	.own-page {
		margin-top: var(--space-3);
	}
	.own-page,
	.sections a {
		display: flex;
		align-items: center;
		min-height: 44px;
		padding: 0 var(--space-2);
		border-radius: var(--radius-control);
		color: var(--ink);
		font: 600 16px/20px var(--font-data);
		text-decoration: none;
	}
	.own-page:hover,
	.sections a:hover {
		background: var(--surface);
	}
	.sections a[aria-current='page'] {
		color: var(--action);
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
	/* From this width up the bar itself shows both (see +layout.svelte). */
	@media (min-width: 720px) {
		.account,
		.sections {
			display: none;
		}
	}

	.setting {
		display: grid;
		gap: var(--space-2);
	}
	.setting-name {
		color: var(--ink-muted);
		font: 600 13px/16px var(--font-data);
	}
</style>
