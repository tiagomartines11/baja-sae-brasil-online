<!--
	Chooses which result to show.
	Wide screens: the grouped list sits in the side column.
	Narrower screens: a button opens the same list in a panel (PickerSheet).
-->
<script lang="ts">
	import { goto } from '$app/navigation';
	import { labelForSelectionValue, type MenuGroup } from '#lib/screens/resultados/menu.ts';
	import GroupedList from '#lib/components/GroupedList.svelte';
	import PickerSheet from '#lib/components/PickerSheet.svelte';
	import { revealInside } from '#lib/components/revealInside.ts';

	let {
		menu,
		classes,
		selectedValue,
		addressFor
	}: {
		/** Null while the event is loading. */
		menu: MenuGroup[] | null;
		/** The groups that are classes (classNames() in menu.ts). */
		classes: string[];
		selectedValue: string | null;
		/** The page address that shows a given choice, such as "?evt=26BR&r=26BR_GER". */
		addressFor: (value: string) => string;
	} = $props();

	const selectedLabel = $derived(
		// With the menu loaded and nothing selected (the team page), invite a choice.
		menu === null ? 'Carregando' : selectedValue ? labelForSelectionValue(selectedValue, menu, classes) : 'Escolher resultado'
	);

	let sideList = $state<HTMLElement>();

	function chooseFromSideList(value: string) {
		// "reset: false" keeps the page where the visitor is.
		goto(addressFor(value), { reset: false });
	}

	// When the side list scrolls by itself (it is longer than the window),
	// make sure the selected result is in view once the menu has loaded.
	$effect(() => {
		if (menu === null || !sideList) return;
		const selected = sideList.querySelector<HTMLElement>('[aria-current="page"]');
		if (selected) revealInside(sideList, selected);
	});
</script>

<div class="as-button">
	<PickerSheet name="result" label="Resultado" {selectedLabel} groups={menu} {selectedValue} {addressFor} />
</div>

<nav class="as-list" aria-label="Resultados" bind:this={sideList}>
	{#if menu === null}
		{#each { length: 8 } as _, index (index)}
			<span class="placeholder" style="height: 20px; margin: 10px var(--space-3); width: {50 + ((index * 23) % 40)}%"></span>
		{/each}
	{:else}
		<GroupedList groups={menu} {selectedValue} onSelect={chooseFromSideList} />
	{/if}
</nav>

<style>
	.as-list {
		display: none;
	}

	/* 960px is the design system's "desk" breakpoint (bp-desk). */
	@media (min-width: 960px) {
		.as-button {
			display: none;
		}
		.as-list {
			display: block;
			/* When the list is taller than the room the page gives it, it
			   scrolls by itself. Once it reaches its end (or when it has
			   nothing to scroll), the wheel moves the page as usual. */
			min-height: 0;
			overflow-y: auto;
			scrollbar-width: thin;
			/* Room so that focus outlines are not cut by the scrolling edge. */
			margin: 0 -4px;
			padding: 0 4px 4px;
		}
	}
</style>
