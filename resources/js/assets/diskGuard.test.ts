import { describe, expect, it, beforeEach, vi, type Mock } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';

vi.mock('@/bridge/commands', () => ({
    getAssetRevision: vi.fn(),
    getMaterial: vi.fn(),
    saveMaterial: vi.fn(),
    listMaterialAssets: vi.fn(),
}));

vi.mock('@/three/materialCache', () => ({ invalidateMaterial: vi.fn(), preloadMaterials: vi.fn() }));
vi.mock('@/three/meshCache', () => ({ preloadMeshes: vi.fn() }));

const confirm = vi.fn();
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm }) }));

import * as commands from '@/bridge/commands';
import { ApiError } from '@/bridge/api';
import { useMaterialEditorStore } from '@/stores/materialEditor';
import { defaultMaterial } from '@/material/presets';

const mocks = commands as unknown as Record<string, Mock>;

const gold = (roughness: number) => ({ ...defaultMaterial(), id: 'gold', roughness });

async function opened() {
    const store = useMaterialEditorStore();
    await store.load('gold');
    return store;
}

describe('workspace documents and their files', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        for (const fn of Object.values(mocks)) fn.mockReset();
        confirm.mockReset();
        mocks.listMaterialAssets.mockResolvedValue({ materials: [] });
        mocks.getAssetRevision.mockResolvedValue({ revision: 'r1' });
        mocks.getMaterial.mockResolvedValue(gold(0.1));
        mocks.saveMaterial.mockResolvedValue({ saved: true, id: 'gold', revision: 'r2' });
    });

    it('saves expecting the revision it loaded, then the one it wrote', async () => {
        const store = await opened();
        await store.save();
        await store.save();

        expect(mocks.saveMaterial.mock.calls.map((call) => call[1])).toEqual(['r1', 'r2']);
    });

    it('asks before overwriting and writes nothing when declined', async () => {
        const store = await opened();
        mocks.saveMaterial.mockRejectedValue(new ApiError('changed outside', 409));
        confirm.mockResolvedValue(false);

        await expect(store.save()).rejects.toThrow(/Not saved/);
        expect(mocks.saveMaterial).toHaveBeenCalledTimes(1);
    });

    it('overwrites once the user agrees', async () => {
        const store = await opened();
        mocks.saveMaterial.mockRejectedValueOnce(new ApiError('changed outside', 409));
        confirm.mockResolvedValue(true);

        await store.save();

        expect(mocks.saveMaterial.mock.calls[1][1]).toBeUndefined();
    });

    it('reloads a clean document whose file changed', async () => {
        const store = await opened();
        mocks.getAssetRevision.mockResolvedValue({ revision: 'r9' });
        mocks.getMaterial.mockResolvedValue(gold(0.9));

        await store.syncFromDisk();

        expect(store.material.roughness).toBe(0.9);
        expect(store.unsaved).toBe(false);
    });

    it('keeps unsaved edits and still expects the old revision', async () => {
        const store = await opened();
        store.material.roughness = 0.5;
        mocks.getAssetRevision.mockResolvedValue({ revision: 'r9' });
        mocks.getMaterial.mockResolvedValue(gold(0.9));

        await store.syncFromDisk();

        expect(store.material.roughness).toBe(0.5);
        expect(store.unsaved).toBe(true);
        await store.save();
        expect(mocks.saveMaterial.mock.calls[0][1]).toBe('r1');
    });

    it('keeps edits made while the changed file was being read', async () => {
        const store = await opened();
        mocks.getAssetRevision.mockResolvedValue({ revision: 'r9' });
        mocks.getMaterial.mockImplementation(async () => {
            store.material.roughness = 0.5;
            return gold(0.9);
        });

        await store.syncFromDisk();

        expect(store.material.roughness).toBe(0.5);
    });
});
