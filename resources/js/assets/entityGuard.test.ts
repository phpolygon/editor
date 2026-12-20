import { describe, expect, it, beforeEach, vi, type Mock } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';

vi.mock('@/bridge/commands', () => ({
    getAssetRevision: vi.fn(),
    getComponentRevision: vi.fn(),
    getMaterial: vi.fn(),
    saveMaterial: vi.fn(),
    saveAudio: vi.fn(),
    listMaterialAssets: vi.fn(),
    updateProperty: vi.fn(),
    getEntityHierarchy: vi.fn(),
    saveTerrain: vi.fn(),
    listTerrainAssets: vi.fn(),
    updateProperties: vi.fn(),
}));

vi.mock('@/three/materialCache', () => ({ invalidateMaterial: vi.fn(), preloadMaterials: vi.fn() }));
vi.mock('@/three/meshCache', () => ({ preloadMeshes: vi.fn() }));

const confirm = vi.fn();
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm }) }));

import * as commands from '@/bridge/commands';
import { ApiError } from '@/bridge/api';
import { useMaterialEditorStore } from '@/stores/materialEditor';
import { useAudioEditorStore } from '@/stores/audioEditor';
import { useTerrainEditorStore } from '@/stores/terrainEditor';
import { defaultMaterial } from '@/material/presets';

const mocks = commands as unknown as Record<string, Mock>;

async function openedForEntity() {
    const store = useMaterialEditorStore();
    await store.openForEntity({ entity: 'Box', componentClass: 'MeshRenderer', materialId: 'gold' });
    return store;
}

describe('Apply to Entity', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        for (const fn of Object.values(mocks)) fn.mockReset();
        confirm.mockReset();
        mocks.listMaterialAssets.mockResolvedValue({ materials: [] });
        mocks.getAssetRevision.mockResolvedValue({ revision: 'r1' });
        mocks.getComponentRevision.mockResolvedValue({ revision: 'c1' });
        mocks.getMaterial.mockResolvedValue({ ...defaultMaterial(), id: 'gold' });
        mocks.saveMaterial.mockResolvedValue({ saved: true, id: 'gold', revision: 'r2' });
        mocks.getEntityHierarchy.mockResolvedValue({ entities: [] });
    });

    it('writes without asking while the entity is as it was opened', async () => {
        const store = await openedForEntity();
        await store.applyToEntity();

        expect(confirm).not.toHaveBeenCalled();
        expect(mocks.getComponentRevision).toHaveBeenCalledWith('Box', { MeshRenderer: ['materialId'] });
        expect(mocks.updateProperty).toHaveBeenCalled();
    });

    it('asks when the entity changed since, and writes nothing when declined', async () => {
        const store = await openedForEntity();
        mocks.getComponentRevision.mockResolvedValue({ revision: 'c2' });
        confirm.mockResolvedValue(false);

        await expect(store.applyToEntity()).rejects.toThrow(/Not applied/);
        expect(mocks.saveMaterial).not.toHaveBeenCalled();
        expect(mocks.updateProperty).not.toHaveBeenCalled();
    });

    it('overwrites once agreed and takes the result as the new state', async () => {
        const store = await openedForEntity();
        mocks.getComponentRevision.mockResolvedValue({ revision: 'c2' });
        confirm.mockResolvedValue(true);

        await store.applyToEntity();
        await store.applyToEntity();

        expect(confirm).toHaveBeenCalledTimes(1);
        expect(mocks.updateProperty).toHaveBeenCalledTimes(2);
    });
});

describe('Apply to Entity from the terrain workspace', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        for (const fn of Object.values(mocks)) fn.mockReset();
        confirm.mockReset();
    });

    it('writes neither the asset nor the entity when the overwrite is declined', async () => {
        mocks.getComponentRevision.mockResolvedValueOnce({ revision: 'c1' }).mockResolvedValue({ revision: 'c2' });
        confirm.mockResolvedValue(false);
        const store = useTerrainEditorStore();
        await store.openForEntity({
            entity: 'Island',
            componentClass: 'Terrain',
            colliderComponentClass: 'HeightmapCollider3D',
            scatterComponentClass: null,
            assetName: '',
            scatterSets: [],
            component: { _class: 'Terrain', properties: { gridWidth: 9, gridDepth: 9, sizeX: 64, sizeZ: 64 } },
        });

        await expect(store.applyToEntity()).rejects.toThrow(/Not applied/);

        expect(mocks.getComponentRevision).toHaveBeenCalledWith('Island', { Terrain: null, HeightmapCollider3D: null });
        expect(mocks.saveTerrain).not.toHaveBeenCalled();
        expect(mocks.updateProperties).not.toHaveBeenCalled();
    });
});

describe('the wave synthesizer, which never loads a sound', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        for (const fn of Object.values(mocks)) fn.mockReset();
        confirm.mockReset();
    });

    it('expects no file for a name it has not written, and its own revision afterwards', async () => {
        mocks.saveAudio.mockResolvedValue({ saved: true, revision: 'a1' });
        const store = useAudioEditorStore();
        await store.save();
        await store.save();

        expect(mocks.saveAudio.mock.calls.map((call) => call[2])).toEqual(['absent', 'a1']);
    });

    it('asks before replacing a sound that is already there', async () => {
        mocks.saveAudio.mockRejectedValue(new ApiError('already exists', 409));
        confirm.mockResolvedValue(false);

        await expect(useAudioEditorStore().save()).rejects.toThrow(/Not saved/);
        expect(mocks.saveAudio).toHaveBeenCalledTimes(1);
    });
});
