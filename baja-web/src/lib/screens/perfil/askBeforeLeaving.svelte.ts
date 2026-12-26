/**
 * Nothing typed is lost without a question. Call it while the component is
 * being created:
 *
 *     askBeforeLeaving(() => draft.changed.length > 0);
 */
import { beforeNavigate } from '$app/navigation';

export function askBeforeLeaving(isDirty: () => boolean): void {
	// Another page of this app.
	beforeNavigate(({ willUnload, cancel }) => {
		if (isDirty() && !willUnload && !confirm('Sair sem salvar? O que você escreveu será perdido.')) cancel();
	});
	// Another site, or closing the tab: the browser asks in its own words.
	$effect(() => {
		const ask = (event: BeforeUnloadEvent) => {
			if (isDirty()) event.preventDefault();
		};
		addEventListener('beforeunload', ask);
		return () => removeEventListener('beforeunload', ask);
	});
}
