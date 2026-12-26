<!-- Three buttons to choose the colour theme: follow the device, dark, or light. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import { site } from '#site';
	import {
		readStoredPreference,
		storeAndApplyPreference,
		type ThemePreference
	} from '#lib/theme/themePreference.ts';

	const choices: { value: ThemePreference; label: string }[] = [
		{ value: 'system', label: 'Sistema' },
		{ value: 'dark', label: 'Escuro' },
		{ value: 'light', label: 'Claro' }
	];

	let preference = $state<ThemePreference>(site.defaultTheme);

	// localStorage only exists in the browser, so read it after the page is there.
	onMount(() => {
		preference = readStoredPreference();
	});

	function choose(newPreference: ThemePreference) {
		preference = newPreference;
		storeAndApplyPreference(newPreference);
	}
</script>

<div class="segmented" role="group" aria-label="Tema">
	{#each choices as choice (choice.value)}
		<button type="button" aria-pressed={preference === choice.value} onclick={() => choose(choice.value)}>
			{choice.label}
		</button>
	{/each}
</div>

<style>
	.segmented {
		display: inline-flex;
		gap: 2px;
		padding: 3px;
		background: var(--surface-sunken);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	button {
		/* A fixed width, so the control keeps its size whichever font is showing. */
		width: 68px;
		min-height: 36px;
		padding: 0;
		border: 0;
		border-radius: 4px;
		background: transparent;
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
		cursor: pointer;
	}
	button[aria-pressed='true'] {
		background: var(--surface-raised);
		color: var(--ink);
		box-shadow: 0 0 0 1px var(--line-strong);
	}
</style>
