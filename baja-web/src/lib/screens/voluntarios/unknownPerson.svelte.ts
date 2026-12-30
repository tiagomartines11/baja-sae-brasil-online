import { goto } from '$app/navigation';
import type { Screen } from '#lib/session/loadScreen.svelte.ts';
import { VOLUNTEER_PATH } from './nextStep.ts';

/** We do not know yet who this account is, or nobody may register yet: /voluntarios asks, once, or says so. */
export function goWhenUnknown(screen: Screen<unknown>): void {
	const isUnknown = $derived(screen.error?.code === 'unknown_person' || screen.error?.code === 'registration_closed');
	$effect(() => {
		if (isUnknown) void goto(VOLUNTEER_PATH, { replaceState: true });
	});
}
