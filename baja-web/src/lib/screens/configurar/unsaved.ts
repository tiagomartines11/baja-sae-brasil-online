/** Asks before the person leaves a page with something typed and not saved. */
import { beforeNavigate } from '$app/navigation';

/** Call while the component is being made. */
export function askBeforeLosing(isUnsaved: () => boolean) {
	beforeNavigate((navigation) => {
		if (!isUnsaved()) return;
		// "leave": the browser itself asks, when the tab closes or another site opens.
		if (navigation.type === 'leave' || !confirm('O que você digitou não foi salvo. Sair mesmo assim?')) navigation.cancel();
	});
}

export const sameContent = (a: { name: string; provas: string[]; text: string }, b: { name: string; provas: string[]; text: string }) =>
	a.name === b.name && a.text === b.text && a.provas.join() === b.provas.join();

/** The clock of this device, as "10:32". */
export const clock = () => new Date().toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
