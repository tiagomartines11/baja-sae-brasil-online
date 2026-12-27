<!--
	The car number, drawn as a plate.
	It is the strongest shape on screen and is used for car numbers only.
-->
<script lang="ts">
	let { carNumber }: { carNumber: number } = $props();
</script>

<span class="plate">{carNumber}</span>

<style>
	.plate {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		/* Wide enough for three digits, so names line up in a list. */
		min-width: 46px;
		height: 28px;
		padding: 0 6px;
		flex: none;
		background: var(--plate);
		color: var(--on-plate);
		border-radius: var(--radius-plate);
		font: 700 21px/1 var(--font-display);
		font-variant-numeric: tabular-nums;
	}
</style>
