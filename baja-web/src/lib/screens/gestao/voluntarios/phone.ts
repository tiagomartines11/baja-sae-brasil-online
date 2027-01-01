/**
 * Whether the window is narrow. For what CSS alone can't do, like drawing a menu
 * closed. 899px is where the pages of the allocation put things side by side.
 */
import { MediaQuery } from 'svelte/reactivity';

export const phone = new MediaQuery('max-width: 899px');
