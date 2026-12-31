<!--
	The fields of one card, to fill in. The same ones in "Meu perfil" and in the
	page that asks a new volunteer for what is missing.

	`only` leaves just some of them, by name.
-->
<script lang="ts">
	import type { CardDraft } from '../cardDraft.svelte.ts';
	import ChoiceField from './ChoiceField.svelte';
	import type { Profile } from '../cards.ts';
	import CourseFields from './CourseFields.svelte';
	import FieldFrame from './FieldFrame.svelte';
	import PhoneField from './PhoneField.svelte';
	import PhotoField from './PhotoField.svelte';
	import TeamsFields from './TeamsFields.svelte';
	import TextField from './TextField.svelte';

	let { draft, only, privacy }: { draft: CardDraft; only?: string[]; privacy: Profile['privacy'] } = $props();

	const card = $derived(draft.card);
	const has = (field: string) => field in card.fields && (only === undefined || only.includes(field));

	function toggleArea(area: string, isOn: boolean) {
		if (card.code !== 'work') return;
		const chosen = draft.read('areas') as string[];
		// In the order of the list, not the order of the touches.
		draft.write('areas', card.data.area_options.filter((other) => (other === area ? isOn : chosen.includes(other))));
	}
</script>

{#if card.code === 'contact'}
	{#if has('phone')}<PhoneField {draft} path="phone" />{/if}
{:else if card.code === 'identity'}
	{#if has('name')}<TextField {draft} path="name" label="Nome completo" maxlength={200} autocomplete="name" />{/if}
	{#if has('nickname')}<TextField {draft} path="nickname" label="Como prefere ser chamado" maxlength={60} autocomplete="nickname" />{/if}
	{#if has('cpf')}
		{#if card.data.cpf !== null}<p class="on-file">CPF que temos: <strong>{card.data.cpf}</strong>. Para trocar, escreva o novo. Para manter, deixe em branco.</p>{/if}
		<TextField {draft} path="cpf" label="CPF" maxlength={20} inputmode="numeric" autocomplete="off" disabled={draft.read('has_no_cpf') === true} />
		<label class="choice foreigner">
			<input type="checkbox" checked={draft.read('has_no_cpf') === true} onchange={(event) => draft.write('has_no_cpf', event.currentTarget.checked)} />
			Sou estrangeiro e não tenho CPF
		</label>
	{/if}
{:else if card.code === 'photo'}
	{#if has('photo')}<PhotoField {draft} {privacy} />{/if}
{:else if card.code === 'education'}
	{#if has('items')}<CourseFields {draft} levels={card.data.levels} oldLevels={card.data.old_levels} />{/if}
{:else if card.code === 'work'}
	{#if has('company')}<TextField {draft} path="company" label="Empresa" maxlength={120} autocomplete="organization" />{/if}
	{#if has('city')}<TextField {draft} path="city" label="Cidade" maxlength={100} autocomplete="address-level2" />{/if}
	{#if has('areas')}
		<FieldFrame {draft} path="areas" label="Áreas de experiência" why={card.fields.areas.why} isOptional={!card.fields.areas.is_required} isGroup>
			{#snippet children({ describedBy })}
				<div class="areas">
					{#each card.data.area_options as area (area)}
						<label class="choice">
							<input
								type="checkbox"
								aria-describedby={describedBy}
								checked={(draft.read('areas') as string[]).includes(area)}
								onchange={(event) => toggleArea(area, event.currentTarget.checked)}
							/>
							{area}
						</label>
					{/each}
				</div>
			{/snippet}
		</FieldFrame>
	{/if}
	{#if has('other_areas')}<TextField {draft} path="other_areas" label="Outras áreas" maxlength={200} autocomplete="off" />{/if}
{:else if card.code === 'teams'}
	{#if has('text')}<TeamsFields {draft} />{/if}
{:else if card.code === 'preferences'}
	{#if has('receives_invitations')}
		<ChoiceField {draft} path="receives_invitations" label="Convites por e-mail" options={[{ value: true, label: 'Quero receber' }, { value: false, label: 'Não quero' }]} />
	{/if}
	{#if has('shirt')}
		<ChoiceField {draft} path="shirt" label="Tamanho de camiseta" options={card.data.shirt_options.map((size) => ({ value: size, label: size }))} />
	{/if}
{/if}

<style>
	.on-file {
		margin-bottom: var(--space-3);
	}
	.foreigner {
		margin-bottom: var(--space-4);
	}
	.areas {
		display: grid;
		gap: var(--space-2);
	}
</style>
