<!--
	The links the organisers put on an event's page, under their titles. The
	public page and the preview of whoever edits them both draw this.
-->
<script lang="ts">
	import type { EventLink } from '#lib/api/types.ts';
	import { isSafe, linksBySection, siteOf } from './sections.ts';

	let { links }: { links: EventLink[] } = $props();
	const groups = $derived(linksBySection(links.filter((link) => isSafe(link.address))));
</script>

{#each groups as { section, title, links: own } (section)}
	<section>
		<h2>{title}</h2>
		<ul>
			{#each own as link, place (place)}
				<li>
					<a href={link.address} target="_blank" rel="external noopener noreferrer">
						<span class="name">{link.name}</span>
						<span class="site">{siteOf(link.address)}<span class="visually-hidden">, abre em outra aba</span><span class="arrow" aria-hidden="true">↗</span></span>
					</a>
				</li>
			{/each}
		</ul>
	</section>
{/each}

<style>
	section {
		margin-top: var(--space-6);
	}
	h2 {
		margin-bottom: var(--space-2);
		font: 600 22px/28px var(--font-data);
	}
	ul {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		list-style: none;
	}
	a {
		display: flex;
		flex-wrap: wrap;
		align-items: baseline;
		justify-content: space-between;
		gap: 0 var(--space-4);
		padding: var(--space-3) var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		text-decoration: none;
	}
	a:hover {
		border-color: var(--action);
	}
	.name {
		min-width: 0;
		font: 600 17px/24px var(--font-data);
		overflow-wrap: anywhere;
	}
	.arrow {
		margin-left: 4px;
	}
	.site {
		min-width: 0;
		color: var(--ink-muted);
		font-size: 14px;
		overflow-wrap: anywhere;
	}
</style>
