<!--
	The menu at the right of the top bar: a button that opens a small panel.

	The panel holds what does not fit in the bar itself:
	 - on a narrow screen, the site's sections and, on a site with login,
	   "Sair" (the bar has no room for them);
	 - at every width, the links that are never in the bar, the choice of
	   colour theme and, on a site with login, that person's own pages
	   (MenuAccount.svelte).

	The panel floats over the page: opening it moves nothing. It closes with
	a press outside it, with Esc, or when a section is chosen.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import { isCurrentSection, type SiteLink } from '#lib/site/navigation.ts';
	import ThemeSwitch from './ThemeSwitch.svelte';

	let {
		links,
		menuLinks,
		currentPath,
		account
	}: {
		/** The site's sections. */
		links: SiteLink[];
		/** The links that are only here. May be none. */
		menuLinks: SiteLink[];
		/** The path of the page being shown, to mark its section. */
		currentPath: string;
		/** Who is logged in, on a site with login (MenuAccount.svelte). */
		account?: Snippet<[closeMenu: () => void]>;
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
		<nav class="links sections" class:beside-account={account !== undefined} aria-label="Seções">
			{#each links as link (link.label)}
				<a
					href={link.address}
					rel={link.isAnotherSite ? 'external' : undefined}
					aria-current={isCurrentSection(link, currentPath) ? 'page' : undefined}
					onclick={() => (isOpen = false)}
				>
					{link.label}
				</a>
			{/each}
		</nav>

		{#if menuLinks.length > 0}
			<nav class="links" aria-label="Mais">
				{#each menuLinks as link (link.label)}
					<a
						href={link.address}
						rel={link.isAnotherSite ? 'external' : undefined}
						aria-current={isCurrentSection(link, currentPath) ? 'page' : undefined}
						onclick={() => (isOpen = false)}
					>
						{link.label}
					</a>
				{/each}
			</nav>
		{/if}

		<div class="setting">
			<span class="setting-name">Tema</span>
			<ThemeSwitch />
		</div>

		{@render account?.(() => (isOpen = false))}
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

	.links {
		display: grid;
		margin-bottom: var(--space-3);
		padding-bottom: var(--space-2);
		border-bottom: 1px solid var(--line);
	}
	.links a {
		display: flex;
		align-items: center;
		min-height: 44px;
		padding: 0 var(--space-2);
		border-radius: var(--radius-control);
		color: var(--ink);
		font: 600 16px/20px var(--font-data);
		text-decoration: none;
	}
	.links a:hover {
		background: var(--surface);
	}
	.links a[aria-current='page'] {
		color: var(--action);
	}
	/* From this width up the bar itself shows them (see SiteFrame.svelte). */
	@media (min-width: 720px) {
		.sections:not(.beside-account) {
			display: none;
		}
	}
	@media (min-width: 840px) {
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
