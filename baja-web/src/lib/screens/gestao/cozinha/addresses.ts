/** The kitchen's pages. In no menu but that of who may open them. */
import { KITCHEN_PATH } from '#lib/site/navigation.ts';

export const listAddress = (round: number) => `${KITCHEN_PATH}?rodada=${round}`;
export const namesAddress = (round: number) => `${KITCHEN_PATH}/nomes?rodada=${round}`;
