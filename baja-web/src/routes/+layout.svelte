<!--
	The frame around every page: the bar at the top.

	From left to right: the logo, the site's sections, the menu button and who
	is logged in. On a narrow screen the sections do not fit and move into the
	menu (SiteMenu.svelte), which also holds the choice of colour theme.

	It also asks, for every page, who is logged in (session.svelte.ts).
-->
<script lang="ts">
	import '#lib/styles/tokens.css';
	import '#lib/styles/base.css';
	import { page } from '$app/state';
	import { onMount, untrack } from 'svelte';
	import { browser } from '$app/env';
	import AccountArea from '#lib/components/AccountArea.svelte';
	import SiteMenu from '#lib/components/SiteMenu.svelte';
	import PendingSaves from '#lib/screens/notas/PendingSaves.svelte';
	import SessionDialog from '#lib/session/SessionDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { FRONT_PAGE_PATH, isCurrentSection, siteLinks } from '#lib/site/navigation.ts';
	import { siblingSite, type PageLocation } from '#lib/site/siblingSites.ts';
	import type { LayoutProps } from './$types';

	let { children }: LayoutProps = $props();

	const currentPath = $derived(page.url.pathname);
	// What comes after "?" does not exist while the pages are being built.
	const currentAddress = $derived(browser ? page.url.pathname + page.url.search : page.url.pathname);

	onMount(() => session.watch());
	$effect(() => {
		void currentPath; // again for every page opened
		const mayLeave = page.data.mayLeaveToResume === true;
		untrack(() => session.openPage(mayLeave));
	});

	// Which domain we are on is only known in the browser, not while the page
	// is being built. onMount runs in the browser, after the page is there;
	// the links have the same size before and after, so nothing moves.
	let location = $state<PageLocation | null>(null);
	onMount(() => {
		location = window.location;
	});
	const links = $derived(siteLinks(siblingSite('forum', location)));
</script>

<div class="bar">
	<div class="bar-inner">
		<a class="brand" href={FRONT_PAGE_PATH} aria-label="Baja SAE BRASIL: início">
			<!-- The logo is a CSS background (see the styles): the browser then
			     downloads only the file of the theme in use. The link's
			     aria-label above names it for screen readers. -->
			<span class="logo"></span>
		</a>

		<nav class="sections" aria-label="Seções">
			{#each links as link (link.label)}
				<a href={link.address} aria-current={isCurrentSection(link, currentPath) ? 'page' : undefined}>
					{link.label}
				</a>
			{/each}
		</nav>

		<div class="bar-end">
			<SiteMenu {links} {currentPath} />
			<AccountArea {currentAddress} />
		</div>
	</div>
	<!-- The logo's three colours, as a thin stripe under the bar. -->
	<div class="brand-stripe"></div>
</div>

<main>
	{@render children()}
</main>

<SessionDialog />
<PendingSaves />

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
		width: 63px;
		height: 48px;
		/* The colour logo's dark blue lettering disappears on a dark bar, so
		   the dark theme (the default) uses the white version. */
		background: url('/img/logo-baja-branca.png') center / contain no-repeat;
	}
	:global([data-theme='light']) .logo {
		background-image: url('/img/logo-baja-cor.png');
	}

	/* The sections. Hidden on a narrow screen, where the menu lists them. */
	.sections {
		display: none;
	}
	@media (min-width: 720px) {
		.sections {
			display: flex;
			align-self: stretch;
			gap: var(--space-1);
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
		/* The menu button, the gap and the account area. Said here because the
		   browser may paint the bar before the account area has arrived, and
		   the button would then jump to the left. */
		width: 156px;
	}
	@media (min-width: 720px) {
		.bar-end {
			width: 292px;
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
	main {
		padding-top: var(--space-4);
		padding-bottom: var(--space-12);
	}
	@media (min-width: 600px) {
		.bar-inner,
		main {
			padding-left: var(--space-6);
			padding-right: var(--space-6);
		}
		main {
			padding-top: var(--space-6);
		}
	}
</style>
