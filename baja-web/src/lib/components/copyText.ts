/**
 * Copies what is in a text box. Call it right in the answer to a press: a
 * browser refuses to copy at any other moment.
 *
 * @returns whether it was copied. If not, the box is left selected, for the
 *   person to copy by hand
 */
export async function copyText(box: HTMLTextAreaElement): Promise<boolean> {
	try {
		await navigator.clipboard.writeText(box.value);
		return true;
	} catch {
		// Refused, or there is no clipboard here: browsers only have it on https. The older way still works.
		box.focus();
		box.select();
		return document.execCommand('copy');
	}
}
