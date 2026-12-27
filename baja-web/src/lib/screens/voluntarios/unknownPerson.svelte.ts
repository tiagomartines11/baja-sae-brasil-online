import { goto } from '$app/navigation';
import type { Screen } from '#lib/session/loadScreen.svelte.ts';
import { VOLUNTEER_PATH } from './nextStep.ts';

/** We do not know yet who this account is: /voluntarios asks, once. */
export function goWhenUnknown(screen: Screen<unknown>): void {
	const isUnknown = $derived(screen.error?.code === 'unknown_person');
	$effect(() => {
		if (isUnknown) void goto(VOLUNTEER_PATH, { replaceState: true });
	});
}
