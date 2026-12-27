<!-- Where a page says that the round has no event: choose it right there. -->
<script lang="ts">
	import LinkEventDialog from './LinkEventDialog.svelte';

	let { program, round, label = 'Escolher o evento', onlinked }: { /** Its code. */ program: string; round: number; label?: string; /** Load again what the page shows. */ onlinked: () => void | Promise<void> } = $props();
	let isOpen = $state(false);
</script>

<button type="button" class="button" onclick={() => (isOpen = true)}>{label}</button>
{#if isOpen}<LinkEventDialog {program} {round} {onlinked} onclose={() => (isOpen = false)} />{/if}
