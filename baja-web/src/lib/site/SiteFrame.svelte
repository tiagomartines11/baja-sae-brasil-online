<!--
	The frame around every page: the bar at the top.

	From left to right: the logo, the site's sections, the menu button and, on a
	site with login, who is logged in. On a narrow screen the sections do not fit
	and move into the menu (SiteMenu.svelte), which also holds a few links that
	are never in the bar and the choice of colour theme.

	It knows nothing about logins: a site that has one hands in the two pieces
	that show it (src/routes/+layout.svelte). So a site without login does not
	even download that code.
-->
<script lang="ts">
	import { site } from '#site';
	import '#lib/styles/tokens.css';
	import '#site/look.css';
	import '#lib/styles/base.css';
	import { page } from '$app/state';
	import { onMount, type Snippet } from 'svelte';
	import SiteMenu from '#lib/components/SiteMenu.svelte';
	import { FRONT_PAGE_PATH, isCurrentSection, siteLinks } from '#lib/site/navigation.ts';
	import type { PageLocation } from '#lib/site/siblingSites.ts';

	let {
		children,
		account,
		menuAccount
	}: {
		children: Snippet;
		/** The right end of the bar. */
		account?: Snippet;
		/** The end of the menu's panel. Receives what closes the menu, for its links. */
		menuAccount?: Snippet<[closeMenu: () => void]>;
	} = $props();

	const currentPath = $derived(page.url.pathname);

	// Which domain we are on is only known in the browser, not while the page
	// is being built. onMount runs in the browser, after the page is there;
	// the links have the same size before and after, so nothing moves.
	let location = $state<PageLocation | null>(null);
	onMount(() => {
		location = window.location;
	});
	const links = $derived(siteLinks(site.sections, location));
	const menuLinks = $derived(siteLinks(site.menuLinks, location));

	const logoStyle = `width: ${site.logo.width}px; --logo-dark: url('${site.logo.dark}'); --logo-light: url('${site.logo.light}')`;
</script>

<div class="bar">
	<div class="bar-inner">
		<a class="brand" href={FRONT_PAGE_PATH} aria-label="{site.name}: início">
			<!-- The logo is a CSS background (see the styles): the browser then
			     downloads only the file of the theme in use. The link's
			     aria-label above names it for screen readers. -->
			<span class="logo" style={logoStyle}></span>
		</a>

		<nav class="sections" class:beside-account={account !== undefined} aria-label="Seções">
			{#each links as link (link.label)}
				<a
					href={link.address}
					rel={link.isAnotherSite ? 'external' : undefined}
					aria-current={isCurrentSection(link, currentPath) ? 'page' : undefined}
				>
					{link.label}
				</a>
			{/each}
		</nav>

		<div class="bar-end" class:with-account={account !== undefined}>
			<SiteMenu {links} {menuLinks} {currentPath} account={menuAccount} />
			{@render account?.()}
		</div>
	</div>
	<!-- The look's three colours, as a thin stripe under the bar. -->
	<div class="brand-stripe"></div>
</div>
{#if site.demonstration}
	<p class="demonstration"><strong>{site.demonstration.label}</strong> <span>{site.demonstration.text}</span></p>
{/if}

<main>
	{@render children()}
</main>

<style>
	.bar {
		background: var(--surface);
	}
	.bar-inner,
	main {
		/* No maximum width: the page uses the whole window. Each table limits
		   its own width from its content (see fitColumns in columnWidths.ts). */
		margin: 0 auto;
		padding: 0 var(--space-4);
	}
	.bar-inner {
		display: flex;
		align-items: center;
		gap: var(--space-4);
		height: 64px;
	}
	.brand {
		display: block;
		flex: none;
	}
	.logo {
		display: block;
		height: 48px;
		/* The two files and the width come from the site's settings. */
		background: var(--logo-dark) center / contain no-repeat;
	}
	:global([data-theme='light']) .logo {
		background-image: var(--logo-light);
	}

	/* The sections. Hidden on a narrow screen, where the menu lists them. The
	   account takes room too, so beside it they need a wider one. */
	.sections {
		display: none;
		align-self: stretch;
		gap: var(--space-1);
	}
	@media (min-width: 720px) {
		.sections:not(.beside-account) {
			display: flex;
		}
	}
	@media (min-width: 840px) {
		.sections {
			display: flex;
		}
	}
	.sections a {
		display: flex;
		align-items: center;
		padding: 0 var(--space-3);
		color: var(--ink-muted);
		font: 600 16px/20px var(--font-data);
		text-decoration: none;
		/* The line under the current section is always there, see-through
		   on the others, so marking a section moves nothing. */
		border-bottom: 3px solid transparent;
		border-top: 3px solid transparent;
	}
	.sections a:hover {
		color: var(--ink);
	}
	.sections a[aria-current='page'] {
		color: var(--ink);
		border-bottom-color: var(--action);
	}

	/* The menu button and the account, pushed to the right end. */
	.bar-end {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		margin-left: auto;
	}
	/* The menu button (44px), the gap and the account (AccountArea.svelte).
	   A busy browser may draw the bar before it has read the last of the
	   two: without this, the button would then jump to the left. */
	.with-account {
		--account-width: 104px;
		width: calc(44px + var(--space-2) + var(--account-width));
	}
	/* 240px, or what the sections leave on a window under 904px: 176px on the
	   narrowest one. It follows the window and never the name, so nothing moves
	   when the name arrives. A longer list of sections needs another number;
	   the browser tests measure whether the bar fits. */
	@media (min-width: 840px) {
		.with-account {
			--account-width: min(240px, 100vw - 664px);
		}
	}

	.brand-stripe {
		height: 3px;
		/* Hard colour stops: three solid bands, not a fade. */
		background: linear-gradient(
			90deg,
			var(--brand-green) 0 60%,
			var(--brand-yellow) 60% 75%,
			var(--brand-blue) 75% 100%
		);
	}
	/* The label takes a line of its own on a phone; a wider screen has room for
	   both on one. */
	.demonstration {
		margin: 0;
		padding: var(--space-2) var(--space-4);
		border-bottom: 1px solid var(--line);
		color: var(--ink-muted);
		font: 500 13px/18px var(--font-data);
	}
	.demonstration strong {
		display: block;
		color: var(--ink);
		font-weight: 600;
	}
	main {
		padding-top: var(--space-4);
		padding-bottom: var(--space-12);
	}
	@media (min-width: 600px) {
		.bar-inner,
		.demonstration,
		main {
			padding-left: var(--space-6);
			padding-right: var(--space-6);
		}
		.demonstration strong {
			display: inline;
			margin-right: var(--space-2);
		}
		main {
			padding-top: var(--space-6);
		}
	}
	/* On paper, the page without the site around it. */
	@media print {
		.bar,
		.demonstration {
			display: none;
		}
	}
</style>
