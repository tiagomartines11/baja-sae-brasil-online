<!--
	Options in order of preference: touch the favourite first, then the next.
	Touching one again takes it out, and the ones after it move up a number.
	No dragging: it is hard on a phone and impossible with a keyboard. The
	options never change place, only their numbers do.
-->
<script lang="ts">
	let {
		options,
		value,
		max,
		describedBy,
		onchange
	}: {
		options: { code: string; label: string }[];
		/** The codes chosen, favourite first. */
		value: string[];
		max: number;
		describedBy: string;
		onchange: (value: string[]) => void;
	} = $props();

	const isFull = $derived(value.length >= max);

	function press(code: string) {
		if (value.includes(code)) onchange(value.filter((chosen) => chosen !== code));
		else if (!isFull) onchange([...value, code]);
	}
</script>

<div class="options">
	{#each options as option (option.code)}
		{@const place = value.indexOf(option.code) + 1}
		<button
			type="button"
			class="option"
			class:chosen={place > 0}
			aria-pressed={place > 0}
			aria-disabled={isFull && place === 0}
			aria-describedby={describedBy}
			onclick={() => press(option.code)}
		>
			<span class="place" aria-hidden="true">{place > 0 ? place : ''}</span>
			{option.label}
			{#if place > 0}<span class="visually-hidden">, {place}ª escolha</span>{/if}
		</button>
	{/each}
</div>
<div class="foot">
	<p role="status">{value.length === 0 ? 'Toque na sua favorita.' : isFull ? 'Pronto. Para trocar, toque em uma escolhida.' : `Agora toque na sua ${value.length + 1}ª escolha.`}</p>
	<button type="button" class="as-link" class:unused={value.length === 0} onclick={() => onchange(value.slice(0, -1))}>Desfazer</button>
</div>

<style>
	.options {
		display: grid;
		gap: var(--space-2);
	}
	.option {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: var(--size-touch);
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 400 16px/24px var(--font-body);
		text-align: left;
		cursor: pointer;
	}
	.option:hover {
		border-color: var(--line-strong);
	}
	.option.chosen {
		border-color: var(--action);
		background: var(--action-soft);
	}
	.option[aria-disabled='true'] {
		color: var(--ink-faint);
		cursor: default;
	}
	.place {
		display: grid;
		flex: none;
		place-items: center;
		width: 28px;
		height: 28px;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-plate);
		font: 600 16px/1 var(--font-data);
	}
	.chosen .place {
		border-color: var(--action);
		background: var(--action);
		color: var(--on-action);
	}
	.foot {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		color: var(--ink-muted);
	}
	.unused {
		visibility: hidden;
	}
</style>
