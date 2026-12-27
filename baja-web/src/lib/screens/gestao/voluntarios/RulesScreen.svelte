<!-- The rules of a round: the version that applies, and the draft of the next one. -->
<script lang="ts">
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import RulesVersions from './components/RulesVersions.svelte';
	import type { RoundHead } from './rounds.ts';
	import type { RulesPage } from './rulesEditor.svelte.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const screen = loadScreen<RulesPage>(() => `${API}/round/rules?prog=${program.id}&round=${round.id}`);
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children(page: RulesPage)}<RulesVersions {program} {page} />{/snippet}
</LoadedPage>
