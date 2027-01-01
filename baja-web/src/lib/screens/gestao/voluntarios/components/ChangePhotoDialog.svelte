<!--
	HR puts another photo in the place of the person's: a file, a picture taken
	now, or the same photo cut again. The person reads why beside it, and may
	send another; their approval, sign-ups and places stay.

	Two steps: which picture, and then the square and the reason. It sends the
	photo that was on the screen: if it is another one by now, the server
	refuses, and the page behind loads again and shows it.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { photoAddress } from '#lib/screens/perfil/cards.ts';
	import PhotoCrop from '#lib/screens/perfil/photo/PhotoCrop.svelte';
	import { ACCEPTED, PhotoProblem, readPhoto } from '#lib/screens/perfil/photo/readPhoto.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, type ManagedProgram, type Registration } from '../words.ts';

	let { program, record, ondone, onclose }: { program: ManagedProgram; record: Registration; ondone: () => void; onclose: () => void } = $props();
	// svelte-ignore state_referenced_locally (on purpose: what was on the screen when it opened)
	const [id, name, photo, hasEmail] = [record.id, record.name, record.photo?.photo ?? null, record.emails.length > 0];
	/** The one being cut. */
	let picture = $state.raw<ImageBitmap | null>(null);
	let problem = $state('');
	let reason = $state('');

	async function open(read: () => Promise<Blob>) {
		problem = '';
		try {
			picture = await readPhoto(await read());
		} catch (cause) {
			problem = cause instanceof PhotoProblem ? cause.message : 'Não deu certo. Tente de novo em instantes.';
		}
	}
	function choose(event: Event & { currentTarget: HTMLInputElement }) {
		const field = event.currentTarget;
		const file = field.files?.[0];
		field.value = ''; // the same file again must also be a change
		if (file !== undefined) void open(async () => file);
	}
	const cutAgain = (code: string) =>
		open(async () => {
			const answer = await fetch(photoAddress(code, 'large'));
			if (!answer.ok) throw new PhotoProblem('Esta foto não existe mais. Feche e recarregue a página.');
			return answer.blob();
		});

	async function save(cut: string) {
		if (reason.trim() === '') throw new ApiError('Escreva o motivo. A pessoa vai ler.', 0, null);
		try {
			await session.send('POST', `${API}/registration/change-photo?prog=${program.id}`, { id, photo, picture: cut, reason: reason.trim() });
		} catch (cause) {
			if (cause instanceof ApiError && cause.code === 'out_of_date') ondone();
			throw cause;
		}
		ondone();
	}
	function close() {
		picture?.close();
		onclose();
	}
</script>

{#if picture === null}
	<ConfirmDialog title="{photo === null ? 'Colocar uma foto de' : 'Trocar a foto de'} {name}" onclose={close}>
		<p>Escolha a foto. Depois você ajusta o quadrado e escreve o motivo.</p>
		<label class="button">
			<input type="file" class="visually-hidden" accept={ACCEPTED} onchange={choose} />
			Escolher um arquivo
		</label>
		<!-- Only where there is a camera at hand: elsewhere it would open the same window. -->
		<label class="button camera">
			<input type="file" class="visually-hidden" accept={ACCEPTED} capture="environment" onchange={choose} />
			Tirar foto
		</label>
		{#if photo !== null}<button type="button" class="button" onclick={() => cutAgain(photo)}>Recortar a foto atual</button>{/if}
		<p class="problem" role="alert">{problem}</p>
	</ConfirmDialog>
{:else}
	<PhotoCrop {picture} title="Ajuste a foto de {name}" errorLines={3} {save} onclose={close}>
		<label class="reason">
			<span>Motivo, em poucas palavras. A pessoa vai ler</span>
			<textarea class="input" rows="3" maxlength="500" bind:value={reason}></textarea>
		</label>
		<p>
			A pessoa lê o motivo no perfil, ao lado da foto nova, e pode enviar outra. {hasEmail ? 'Ela recebe um e-mail que só diz que há novidade.' : 'Não há e-mail neste cadastro: ela só vai saber quando entrar no site.'} O cadastro, as inscrições
			e as vagas dela não mudam.
		</p>
	</PhotoCrop>
{/if}

<style>
	/* The field itself is not seen, so its label shows where the keyboard is. */
	label {
		position: relative;
	}
	label:has(:focus-visible):not(.reason) {
		outline: 2px solid var(--focus);
		outline-offset: 2px;
	}
	.camera {
		display: none;
	}
	@media (hover: none) and (pointer: coarse) {
		.camera {
			display: inline-flex;
		}
	}
	/* Always the same height, so that a message does not push the button. */
	.problem {
		min-height: 48px;
		color: var(--danger);
		font-size: 15px;
		line-height: 24px;
	}
	.reason {
		display: grid;
		gap: var(--space-1);
	}
</style>
