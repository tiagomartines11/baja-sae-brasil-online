<!-- "Não" or "Sim", none chosen beforehand: an answer that nobody gave would be worth nothing to HR. -->
<script lang="ts">
	let { name, describedBy, hasTie, onanswer }: { name: string; describedBy: string; hasTie: boolean | null; onanswer: (hasTie: boolean) => void } = $props();
</script>

<div>
	{#each [{ value: false, label: 'Não' }, { value: true, label: 'Sim' }] as { value, label } (label)}
		<label class="choice"><input type="radio" {name} aria-describedby={describedBy} checked={hasTie === value} onchange={() => onanswer(value)} />{label}</label>
	{/each}
</div>

<style>
	div {
		display: grid;
		grid-template-columns: repeat(2, minmax(0, 1fr));
		gap: var(--space-2);
	}
</style>
