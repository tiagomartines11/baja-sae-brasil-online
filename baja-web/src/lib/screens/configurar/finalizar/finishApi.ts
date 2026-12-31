/** The screen "Finalizar evento", and what the API answers it (docs/app-api.yaml). */
import type { components } from '#lib/api/app-api.d.ts';

type Schemas = components['schemas'];
export type FinishPage = Schemas['EventFinishPage'];
export type FinishAnswer = Schemas['EventFinishAnswer'];
export type FinishCheck = Schemas['EventFinishCheck'];
export type FinishNotice = Schemas['EventFinishNotice'];
export type FinishContents = Schemas['EventFinishContents'];
export type Ended = NonNullable<FinishPage['ended']>;

const query = (values: Record<string, string>) => new URLSearchParams(values).toString();
export const finishAddress = (event: string) => `/configurar?${query({ evt: event, tipo: 'finalizar' })}`;
export const finishPath = (event: string) => `/event/finish?${query({ evt: event })}`;
export const recalculatePath = (event: string) => `/event/finish/recalculate?${query({ evt: event })}`;
export const reopenPath = (event: string) => `/event/reopen?${query({ evt: event })}`;
