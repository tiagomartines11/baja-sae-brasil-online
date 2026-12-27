<!--
	Every page of a site that shows only results: the frame, with no login. The
	pages of a site with login are in src/routes/.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import SiteFrame from '#lib/site/SiteFrame.svelte';

	let { children }: { children: Snippet } = $props();
</script>

<SiteFrame {children} />
