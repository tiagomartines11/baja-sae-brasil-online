/**
 * The notifications' part of our API (docs/app-api.md). Nobody logs in to
 * receive, so these calls do not pass through `session`: a session that ends
 * must not stop them. What an organiser does goes through it as usual.
 */
import { callApp, type NotificationDevice, type NotificationDeviceAnswer, type NotificationsAnswer } from '#lib/api/appClient.ts';
import type { Subscribed } from './browserPush.ts';

export const loadNotifications = (evt: string | null, signal?: AbortSignal) =>
	callApp<NotificationsAnswer>(evt === null ? '/notifications' : `/notifications?evt=${evt}`, { signal });

/** Every answer is the device as the server has it now; null when it does not. */
async function ask(action: string, body: Record<string, unknown>): Promise<NotificationDevice | null> {
	return (await callApp<NotificationDeviceAnswer>(`/notifications/device/${action}`, { method: 'POST', body })).device;
}

/**
 * @param previous the address it had: the new one keeps what that one followed
 * @param event what a device that is new starts to follow
 */
export const saveDevice = ({ address, p256dh, auth }: Subscribed, previous: string | null, event: string | null) =>
	ask('save', { address, p256dh, auth, previous, event });
export const readDevice = (address: string) => ask('read', { address });
export const removeDevice = (address: string) => ask('remove', { address });
export const sendTest = (address: string) => ask('send-test', { address });
/** @param team null: the event in general */
export const follow = (address: string, event: string, team: number | null, follows: boolean) => ask('follow', { address, event, team, follows });
