import { describe, expect, it, beforeEach, afterEach, vi, type Mock } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { defineComponent, h } from 'vue';
import { flushPromises, mount } from '@vue/test-utils';

vi.mock('@/bridge/commands', () => ({
    getExternalState: vi.fn(),
    reportPageState: vi.fn(),
    listScenes: vi.fn(),
    loadScene: vi.fn(),
    expandScene: vi.fn(),
    getMeshes: vi.fn(),
    getMaterials: vi.fn(),
    listUiLayouts: vi.fn(),
    listPanelLayouts: vi.fn(),
    loadUiLayout: vi.fn(),
    listMeshAssets: vi.fn(),
    listMeshes: vi.fn(),
    listMaterialAssets: vi.fn(),
    listShaderAssets: vi.fn(),
    listTerrainAssets: vi.fn(),
}));

import * as commands from '@/bridge/commands';
import { useWindowSync, type ExternalEvent } from './useWindowSync';
import { useSceneStore } from '@/stores/scene';
import { useSelectionStore } from '@/stores/selection';
import { useUiEditorStore } from '@/stores/uiEditor';
import { useExternalStore } from '@/stores/external';
import { usePanelEditorStore } from '@/stores/panelEditor';

const mocks = commands as unknown as Record<string, Mock>;

const event = (over: Partial<ExternalEvent> = {}): ExternalEvent => ({
    command: 'create_entity',
    ok: true,
    project: false,
    changed: ['scene'],
    replaced: [],
    files: false,
    assets: false,
    sceneName: null,
    prefab: null,
    writable: true,
    ...over,
});

const entity = (name: string) => ({ name, components: [], children: [] });

const state = (over: Record<string, unknown> = {}) => ({
    revision: 1,
    scene: { name: 'Main', entities: [entity('Kept'), entity('New')], unsaved: true },
    ui: null,
    panel: null,
    ...over,
});

let wrapper: ReturnType<typeof mount>;

async function send(detail: ExternalEvent) {
    window.dispatchEvent(new CustomEvent('vio:bridge', { detail }));
    await flushPromises();
}

describe('useWindowSync', () => {
    beforeEach(async () => {
        setActivePinia(createPinia());
        localStorage.clear();
        for (const fn of Object.values(mocks)) fn.mockReset().mockResolvedValue({});
        mocks.expandScene.mockResolvedValue({ expanded: false });
        mocks.getExternalState.mockResolvedValue(state({ revision: 0 }));
        (window as unknown as { vio: object }).vio = {};
        wrapper = mount(defineComponent({ setup: () => (useWindowSync(), () => h('div')) }));
        await flushPromises();
        mocks.getExternalState.mockResolvedValue(state());
    });

    afterEach(() => {
        wrapper.unmount();
        delete (window as unknown as { vio?: object }).vio;
    });

    it('shows an outside edit without loading the scene from disk', async () => {
        const scene = useSceneStore();
        useSelectionStore().selectEntities(['Kept', 'Gone']);

        await send(event());

        expect(scene.entities.map((e) => e.name)).toEqual(['Kept', 'New']);
        expect(scene.dirty).toBe(true);
        expect(useSelectionStore().selectedEntities).toEqual(['Kept']);
        expect(mocks.loadScene).not.toHaveBeenCalled();
    });

    it('reports what is unsaved together with the revision on screen', async () => {
        await send(event());

        expect(mocks.reportPageState).toHaveBeenLastCalledWith(
            expect.objectContaining({ revision: 1, scene: true, ui: false }),
        );
    });

    it('takes over a replaced scene and its file name', async () => {
        const scene = useSceneStore();
        useSelectionStore().selectEntities(['Kept']);

        await send(event({ command: 'load_scene', replaced: ['scene'], sceneName: 'Level1' }));

        expect(scene.sourceName).toBe('Level1');
        expect(useSelectionStore().selectedEntities).toEqual([]);
    });

    it('opens a prefab session opened from outside, keeping it read only when hand edited', async () => {
        const scene = useSceneStore();

        await send(event({ command: 'load_prefab_class', replaced: ['scene'], prefab: 'Game\\Crate', writable: false }));

        expect(scene.editingPrefab).toBe('Game\\Crate');
        expect(scene.prefabWritable).toBe(false);
    });

    it('leaves documents alone that the command did not touch', async () => {
        const ui = useUiEditorStore();
        ui.name = 'Mine';
        ui.dirty = true;

        await send(event());

        expect(ui.name).toBe('Mine');
        expect(ui.dirty).toBe(true);
    });

    it('refreshes the file lists after files were written', async () => {
        mocks.listUiLayouts.mockResolvedValue({ layouts: ['Hud'] });

        await send(event({ command: 'save_material', changed: [], files: true, assets: true }));

        expect(useUiEditorStore().layoutList).toEqual(['Hud']);
        expect(useExternalStore().filesRevision).toBe(1);
        expect(useExternalStore().assetsRevision).toBe(1);
        expect(mocks.getMeshes).toHaveBeenCalledTimes(1);
    });

    it('keeps the viewport caches when other files were written', async () => {
        await send(event({ command: 'save_scene', files: true }));

        expect(useExternalStore().filesRevision).toBe(1);
        expect(useExternalStore().assetsRevision).toBe(0);
    });

    it('shows a panel layout changed from outside', async () => {
        const panel = usePanelEditorStore();
        const elements = { title: { x: 1, y: 2, w: 3, h: 4 } };
        mocks.getExternalState.mockResolvedValue(state({ panel: { name: 'Hud', elements, unsaved: true } }));

        await send(event({ changed: ['panel'] }));

        expect(panel.name).toBe('Hud');
        expect(Object.keys(panel.elements)).toEqual(['title']);
        expect(panel.dirty).toBe(true);
    });
});
