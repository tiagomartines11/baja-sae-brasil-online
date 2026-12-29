<!-- The settings of the field, or repeated group, chosen in "Campos". Each change goes to the config's text at once. -->
<script lang="ts">
	import { FIELD_TYPES, addOption, codesOf, isOn, keyOf, moveItem, optionRows, setSetting, setType, valueJson, type FieldItem, type FieldType } from './provaModel.ts';
	import { readJson, type JsonDocument, type Path } from './jsonEdit.ts';

	let {
		json,
		item,
		items,
		isCounted,
		used,
		codeError,
		onchange,
		oncode,
		onrepeat,
		online
	}: {
		json: JsonDocument;
		item: FieldItem;
		items: FieldItem[];
		/** The lap counting writes it. */
		isCounted: boolean;
		/** "Usado em 2 fórmulas...". */
		used: string;
		codeError: string;
		/** The whole new text, and which box changed it. */
		onchange: (text: string, mark: string) => void;
		oncode: (code: string) => void;
		onrepeat: (times: number) => void;
		/** Goes to a part in the JSON. */
		online: (path: Path) => void;
	} = $props();

	const id = $props.id();
	const mark = (name: string) => `${keyOf(item.path)}.${name}`;
	const set = (name: string, value: string | null) => onchange(setSetting(json, item.path, name, value), mark(name));
	const text = (name: string) => (typeof item.values[name] === 'string' || typeof item.values[name] === 'number' ? String(item.values[name]) : '');

	const rows = $derived(item.type.startsWith('enum') ? optionRows(item) : null);
	const list = $derived<Path>([...item.path, 'options']);
	const codes = $derived(item.isInner ? codesOf(item, items).filter((code) => !code.endsWith('_lista')) : []);
	const togetherWith = $derived(
		items.filter((one) => one !== item && one.kind === 'field' && one.isInner === item.isInner && (!item.isInner || one.path[1] === item.path[1]) && text('xor') !== '' && one.values.xor === item.values.xor).map((one) => one.name || one.code)
	);
	const pass = $derived(text('pass') || '1');

	let decimalsError = $state('');
	function setDecimals(typed: string) {
		const isRight = typed === '' || (/^\d{1,2}$/.test(typed) && Number(typed) <= 12);
		decimalsError = isRight ? '' : 'De 0 a 12.';
		if (isRight) set('precision', typed === '' ? null : String(Number(typed)));
	}
	const setOption = (index: number, value: string, part?: 0 | 1) =>
		onchange(json.replace(part === undefined ? [...list, index] : [...list, index, part], part === 1 ? valueJson(value) : JSON.stringify(value)), mark(`option${index}.${part}`));

	let codeBox = $state<HTMLInputElement>();
	/** Shows the code the field has, in the place of what was typed. */
	export function resetCode() {
		if (codeBox) codeBox.value = item.code;
	}
</script>

{#if item.kind === 'other'}
	<p>Este item não é um campo, e esta tela não mostra o que há nele. Ele fica como está. <button type="button" class="link" onclick={() => online(item.path)}>Ver no JSON</button></p>
{:else if item.kind === 'group'}
	<div class="grid">
		<div class="wide">
			<label for="{id}-group">Nome de cada repetição</label>
			<input id="{id}-group" type="text" autocomplete="off" value={item.name} oninput={(event) => set('nome', JSON.stringify(event.currentTarget.value))} aria-describedby="{id}-group-help" />
			<p class="help" id="{id}-group-help">O juiz lê "{item.name || 'Repetição'} 1", "{item.name || 'Repetição'} 2"...</p>
		</div>
		<div>
			<label for="{id}-times">Quantas vezes</label>
			<select id="{id}-times" value={text('repetir')} onchange={(event) => { onrepeat(Number(event.currentTarget.value)); event.currentTarget.value = text('repetir'); }}>
				{#each Array.from({ length: 20 }, (_, index) => String(index + 1)) as times (times)}<option value={times}>{times}</option>{/each}
			</select>
			<p class="help"></p>
		</div>
	</div>
	<p class="used">{used}</p>
{:else}
	<div class="grid">
		<div>
			<label for="{id}-code">Código do campo</label>
			<!-- Taken when the person leaves it: or presses Enter: letter by letter, every half code would be a change of its own. -->
			<input
				bind:this={codeBox}
				id="{id}-code"
				class="code"
				type="text"
				autocomplete="off"
				autocapitalize="characters"
				spellcheck="false"
				value={item.code}
				readonly={isCounted}
				onchange={(event) => oncode(event.currentTarget.value.trim())}
				aria-invalid={codeError !== ''}
				aria-describedby="{id}-code-help"
			/>
			<p class="help" class:bad={codeError !== ''} id="{id}-code-help">
				{#if codeError !== ''}{codeError}{:else if isCounted}Quem escreve nele é a contagem de voltas.{:else if codes.length > 0}Nas fórmulas: ${codes[0]}{codes.length > 1 ? ` a $${codes.at(-1)}` : ''}, ${item.code}_lista{:else}Nas fórmulas: ${item.code}{/if}
			</p>
		</div>
		<div>
			<label for="{id}-type">Tipo</label>
			<select id="{id}-type" value={item.type} disabled={isCounted} onchange={(event) => onchange(setType(json, item, event.currentTarget.value as FieldType), '')}>
				{#each Object.entries(FIELD_TYPES) as [type, name] (type)}<option value={type}>{name}</option>{/each}
			</select>
			<p class="help"></p>
		</div>
		<div class="wide">
			<label for="{id}-name">Nome do campo</label>
			<input id="{id}-name" type="text" autocomplete="off" value={item.name} oninput={(event) => set('name', JSON.stringify(event.currentTarget.value))} aria-describedby="{id}-name-help" />
			<p class="help" id="{id}-name-help">O que o juiz lê.</p>
		</div>
		{#if item.type === 'number'}
			<div>
				<label for="{id}-decimals">Casas decimais</label>
				<input id="{id}-decimals" type="text" inputmode="numeric" autocomplete="off" value={text('precision')} placeholder="0" oninput={(event) => setDecimals(event.currentTarget.value)} aria-invalid={decimalsError !== ''} aria-describedby="{id}-decimals-help" />
				<p class="help" class:bad={decimalsError !== ''} id="{id}-decimals-help">{decimalsError || 'Vazio: só número inteiro.'}</p>
			</div>
		{/if}
		{#if !item.isInner}
			<div>
				<label for="{id}-pass">Etapa (pass)</label>
				<select id="{id}-pass" value={pass} onchange={(event) => set('pass', event.currentTarget.value)} aria-describedby="{id}-pass-help">
					{#each Array.from({ length: 10 }, (_, index) => String(index + 1)) as number (number)}<option value={number}>{number}</option>{/each}
					{#if !/^([1-9]|10)$/.test(pass)}<option value={pass}>{pass}</option>{/if}
				</select>
				<p class="help" id="{id}-pass-help">{pass === '2' ? 'Abre quando a etapa 1 está completa.' : 'O juiz salva uma etapa completa.'}</p>
			</div>
		{/if}
		<div>
			<label for="{id}-xor">Só um destes</label>
			<select id="{id}-xor" value={text('xor')} onchange={(event) => set('xor', event.currentTarget.value === '' ? null : JSON.stringify(event.currentTarget.value))} aria-describedby="{id}-xor-help">
				<option value="">Não</option>
				<option value="A">Grupo A</option>
				<option value="B">Grupo B</option>
				{#if !['', 'A', 'B'].includes(text('xor'))}<option value={text('xor')}>{text('xor')} (não funciona)</option>{/if}
			</select>
			<p class="help" id="{id}-xor-help" title={togetherWith.join(', ')}>{text('xor') === '' ? 'Preencher um trava os outros do grupo.' : togetherWith.length === 0 ? 'Nenhum outro campo neste grupo.' : `Este, ou: ${togetherWith.join(', ')}`}</p>
		</div>
	</div>
	<div class="ticks">
		{#if item.type === 'number'}
			<label><input type="checkbox" checked={isOn(item.values.negative)} onchange={(event) => set('negative', event.currentTarget.checked ? 'true' : null)} /> Só zero ou negativo</label>
		{/if}
		{#if item.type === 'enum'}
			<label><input type="checkbox" checked={isOn(item.values.multiple)} onchange={(event) => set('multiple', event.currentTarget.checked ? 'true' : null)} /> Pode escolher várias</label>
		{/if}
		<label><input type="checkbox" checked={isOn(item.values.sensitive)} onchange={(event) => set('sensitive', event.currentTarget.checked ? 'true' : null)} /> Não avisar as equipes</label>
	</div>
	<p class="used">{used}</p>
	{#if item.type.startsWith('enum')}
		<h3>Opções</h3>
		{#if rows === null}
			<p>As opções estão escritas de um jeito que esta tela não mostra. Elas ficam como estão. <button type="button" class="link" onclick={() => online(list)}>Ver no JSON</button></p>
		{:else}
			<ol class="options">
				{#each rows as row, index (index)}
					<li>
						<input type="text" aria-label="Opção {index + 1}" autocomplete="off" value={row.label} oninput={(event) => setOption(index, event.currentTarget.value, item.type === 'enum' ? undefined : 0)} />
						{#if item.type === 'enum-assoc'}
							<input type="text" class="value" aria-label="Valor da opção {index + 1}" autocomplete="off" value={row.value} onchange={(event) => setOption(index, event.currentTarget.value, 1)} />
						{/if}
						<button type="button" class="small" aria-label="Subir a opção {index + 1}" disabled={index === 0} onclick={() => onchange(moveItem(json, [...list, index], -1).text, '')}>↑</button>
						<button type="button" class="small" aria-label="Descer a opção {index + 1}" disabled={index === rows.length - 1} onclick={() => onchange(moveItem(json, [...list, index], 1).text, '')}>↓</button>
						<button type="button" class="small" aria-label="Remover a opção {index + 1}" onclick={() => onchange(json.remove([...list, index]), '')}>×</button>
					</li>
				{/each}
			</ol>
			<button type="button" class="button" onclick={() => onchange(readJson(addOption(json, item)).text, '')}>Nova opção</button>
		{/if}
	{/if}
{/if}

<style>
	.grid {
		display: grid;
		grid-template-columns: repeat(2, minmax(0, 1fr));
		gap: 0 var(--space-4);
	}
	.wide {
		grid-column: 1 / -1;
	}
	label,
	h3 {
		font: 600 15px/20px var(--font-data);
	}
	h3 {
		margin: var(--space-3) 0 var(--space-2);
	}
	input[type='text'],
	select {
		display: block;
		width: 100%;
		min-width: 0;
		height: 40px;
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	input[readonly],
	:disabled {
		opacity: 0.6;
	}
	/* One line, always there. */
	.help {
		height: 24px;
		overflow: hidden;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	.bad {
		color: var(--danger);
	}
	.ticks {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-6);
	}
	.ticks label {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-height: 36px;
	}
	.ticks input {
		width: 20px;
		height: 20px;
		accent-color: var(--action);
	}
	.used {
		min-height: 48px;
		padding-top: var(--space-1);
		color: var(--ink-muted);
		font-size: 15px;
	}
	.options {
		display: grid;
		gap: var(--space-1);
		margin: 0 0 var(--space-3);
		padding: 0;
		list-style: none;
	}
	.options li {
		display: flex;
		gap: var(--space-1);
	}
	.options .value {
		flex: 0 0 72px;
	}
	.small {
		flex: none;
		width: 36px;
		height: 40px;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink);
		font: 600 18px/20px var(--font-data);
		cursor: pointer;
	}
	.link {
		padding: 0;
		border: 0;
		background: none;
		color: var(--link);
		font: inherit;
		text-decoration: underline;
		cursor: pointer;
	}
	@media (pointer: coarse) {
		.small {
			width: 44px;
			height: 44px;
		}
		.ticks label {
			min-height: 44px;
		}
	}
</style>
