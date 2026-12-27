<!--
	One field of the score form, with two lines under it that are always there:
	what is wrong with the value, what is stored now, or why it is locked. The
	room is reserved, so a message never moves the next field.
-->
<script lang="ts">
	import type { ScoreField } from './scoreForm.ts';

	let {
		field,
		value = $bindable(),
		problem,
		locked,
		stored,
		onleave
	}: {
		field: ScoreField;
		value: string;
		problem?: string;
		/** Why it cannot be filled in now. */
		locked?: string;
		/** What is stored now, when it is not what the person is looking at. */
		stored?: string;
		onleave: () => void;
	} = $props();

	const id = $props.id();
	const noteId = `${id}-note`;
	const chosen = $derived(value === '' ? [] : value.split(','));

	function choose(option: string, isChosen: boolean) {
		value = field.options
			.map((one) => one.value)
			.filter((one) => (one === option ? isChosen : chosen.includes(one)))
			.join(',');
	}

	/** The numeric keypad of many phones has no minus sign. */
	function changeSign() {
		value = /^\s*[-−–]/.test(value) ? value.replace(/^\s*[-−–]/, '') : `-${value.trim()}`;
	}
</script>

<div class="field" class:wrong={problem !== undefined}>
	{#if field.counted}
		<span class="label">{field.name}</span>
		<output class="counted">{value === '' ? '–' : value}</output>
	{:else if field.multiple}
		<fieldset aria-describedby={noteId} disabled={locked !== undefined}>
			<legend class="label">{field.name}</legend>
			{#each field.options as option, index (option.value)}
				<label class="option">
					<input
						type="checkbox"
						data-field={index === 0 ? field.code : undefined}
						checked={chosen.includes(option.value)}
						onchange={(event) => choose(option.value, event.currentTarget.checked)}
					/>
					{option.label}
				</label>
			{/each}
		</fieldset>
	{:else}
		<label class="label" for={id}>{field.name}</label>
		<div class="control">
			{#if field.type === 'enum'}
				<select {id} data-field={field.code} bind:value onblur={onleave} disabled={locked !== undefined} aria-invalid={problem !== undefined} aria-describedby={noteId}>
					<option value=""></option>
					{#each field.options as option (option.value)}<option value={option.value}>{option.label}</option>{/each}
					<!-- An option that was taken out of the prova is still what is stored. -->
					{#if value !== '' && !field.options.some((option) => option.value === value)}<option {value}>{value}</option>{/if}
				</select>
			{:else if field.type === 'time'}
				<input {id} data-field={field.code} type="time" bind:value onblur={onleave} disabled={locked !== undefined} aria-invalid={problem !== undefined} aria-describedby={noteId} />
			{:else}
				{#if field.negative}
					<button type="button" class="sign" aria-label="Trocar o sinal de {field.name}" disabled={locked !== undefined} onclick={changeSign}>±</button>
				{/if}
				<input
					{id}
					data-field={field.code}
					type="text"
					inputmode={field.precision > 0 ? 'decimal' : 'numeric'}
					autocomplete="off"
					enterkeyhint="next"
					bind:value
					onblur={onleave}
					disabled={locked !== undefined}
					aria-invalid={problem !== undefined}
					aria-describedby={noteId}
				/>
			{/if}
		</div>
	{/if}
	<p id={noteId} class="note" class:stored={problem === undefined && stored !== undefined} title={problem ?? stored ?? locked}>
		{#if field.counted}Vem da contagem de voltas.{:else}{problem ?? stored ?? locked ?? ''}{/if}
	</p>
</div>

<style>
	.field {
		min-width: 0;
	}
	fieldset {
		margin: 0;
		padding: 0;
		border: 0;
	}
	.label {
		display: block;
		margin-bottom: var(--space-1);
		padding: 0;
		font: 600 16px/20px var(--font-data);
		overflow-wrap: anywhere;
	}
	.control {
		display: flex;
		gap: var(--space-2);
	}
	input:not([type='checkbox']),
	select,
	.counted {
		display: block;
		width: 100%;
		min-width: 0;
		height: var(--size-touch);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		/* Below 16px an iPhone zooms the page in when the field is touched. */
		font: 600 20px/24px var(--font-data);
	}
	.counted {
		border-color: var(--line);
		background: transparent;
		line-height: 46px;
	}
	.option {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 44px;
	}
	.option input {
		flex: none;
		width: 22px;
		height: 22px;
		accent-color: var(--action);
	}
	.sign {
		flex: none;
		width: var(--size-touch);
		height: var(--size-touch);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink);
		font: 600 22px/24px var(--font-data);
		cursor: pointer;
	}
	:disabled {
		opacity: 0.55;
	}
	.wrong input:not([type='checkbox']),
	.wrong select {
		border-color: var(--danger);
		box-shadow: inset 0 0 0 1px var(--danger);
	}
	.note {
		/* Two lines, always. */
		height: 40px;
		margin-top: var(--space-1);
		overflow: hidden;
		color: var(--ink-muted);
		font: 500 15px/20px var(--font-data);
	}
	.note.stored {
		color: var(--warn);
	}
	.wrong .note {
		color: var(--danger);
	}
</style>
