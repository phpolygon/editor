import { describe, expect, it, beforeEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { ApiError } from '@/bridge/api';
import { useProjectStore } from './project';

function respond(status: number, body: unknown) {
    vi.stubGlobal(
        'fetch',
        vi.fn().mockResolvedValue({ ok: status < 400, status, json: async () => body }),
    );
}

describe('useProjectStore.pickCreateFolder', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.unstubAllGlobals();
    });

    it('returns the chosen folder', async () => {
        respond(200, { ok: true, data: { dir: 'D:\\games' } });

        await expect(useProjectStore().pickCreateFolder()).resolves.toBe('D:\\games');
    });

    it('returns null when the dialog is cancelled', async () => {
        respond(422, { ok: false, error: 'No folder selected' });

        await expect(useProjectStore().pickCreateFolder()).resolves.toBeNull();
    });

    it('still reports other failures', async () => {
        respond(500, { ok: false, error: 'boom' });

        await expect(useProjectStore().pickCreateFolder()).rejects.toBeInstanceOf(ApiError);
    });
});
