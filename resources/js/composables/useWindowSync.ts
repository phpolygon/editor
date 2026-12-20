import { onMounted, onUnmounted, watch } from 'vue';
import * as commands from '@/bridge/commands';
import { useSceneStore } from '@/stores/scene';
import { useSelectionStore } from '@/stores/selection';
import { useProjectStore } from '@/stores/project';
import { useUiEditorStore } from '@/stores/uiEditor';
import { usePanelEditorStore } from '@/stores/panelEditor';
import { useMeshEditorStore } from '@/stores/meshEditor';
import { useMaterialEditorStore } from '@/stores/materialEditor';
import { useShaderEditorStore } from '@/stores/shaderEditor';
import { useTerrainEditorStore } from '@/stores/terrainEditor';
import { useAudioEditorStore } from '@/stores/audioEditor';
import { useComponentsStore } from '@/stores/components';
import { useExternalStore } from '@/stores/external';
import { clearMeshCache } from '@/three/meshCache';
import { clearMaterialCache } from '@/three/materialCache';
import { useToast } from '@/composables/useToast';

/** What the window reports after it ran a command sent from outside (MCP). */
export interface ExternalEvent {
    command: string;
    ok: boolean;
    /** The window is now on another project. */
    project: boolean;
    changed: ('scene' | 'ui' | 'panel')[];
    replaced: ('scene' | 'ui' | 'panel')[];
    /** Project files were written, renamed or deleted. */
    files: boolean;
    /** Meshes, materials or textures were among them. */
    assets: boolean;
    sceneName: string | null;
    prefab: string | null;
    writable: boolean;
}

/**
 * Keeps the page in step with commands that reach the window over the local
 * bridge, and tells the window about unsaved work only the page knows of.
 * Everything is read from the documents the backend holds in memory; nothing is
 * loaded from disk, so edits on screen are never thrown away here. The mesh,
 * material, shader and terrain editors keep their open document in the page
 * only: it is reloaded from its file when that changed and nothing on screen
 * would be lost (see {@link syncAsset} in assets/diskGuard).
 */
export function useWindowSync() {
    const scene = useSceneStore();
    const selection = useSelectionStore();
    const project = useProjectStore();
    const ui = useUiEditorStore();
    const panel = usePanelEditorStore();
    const external = useExternalStore();
    const { addToast } = useToast();

    async function refreshLists() {
        await Promise.all([
            scene.fetchSceneList(),
            ui.fetchLayoutList(),
            panel.fetchLayoutList(),
            useMeshEditorStore().refreshAssets(),
            useMeshEditorStore().refreshProjectMeshes(),
            useMaterialEditorStore().refreshAssets(),
            useShaderEditorStore().refreshAssets(),
            useTerrainEditorStore().refreshAssets(),
        ]);
    }

    const meshes = useMeshEditorStore();
    const materials = useMaterialEditorStore();
    const shaders = useShaderEditorStore();
    const terrain = useTerrainEditorStore();

    async function syncDocuments() {
        for (const store of [meshes, materials, shaders, terrain]) {
            await store.syncFromDisk();
        }
    }

    /** Workspace documents whose edits a write from outside would run over. */
    function unsavedAssets(): string[] {
        const open: [string, boolean, string | undefined][] = [
            ['mesh', meshes.unsaved, meshes.opened?.name],
            ['material', materials.unsaved, materials.opened?.name],
            ['shader', shaders.unsaved, shaders.opened?.name],
            ['terrain', terrain.dirty, terrain.opened?.name],
        ];
        return open.filter(([, dirty, name]) => dirty && name).map(([kind, , name]) => `${kind}:${name}`);
    }

    // Documents of the previous project stand for no file of the new one.
    watch(
        () => project.projectDir,
        (_, previous) => {
            if (!previous) return;
            for (const store of [meshes, materials, shaders, terrain, useAudioEditorStore()]) {
                store.forgetDisk();
            }
        },
    );

    async function apply(event: ExternalEvent) {
        // A scene load still in flight would overwrite what is applied here.
        while (scene.loading) await new Promise((resolve) => setTimeout(resolve, 50));

        if (event.project) {
            selection.clearSelection();
            await project.fetchProject();
            await useComponentsStore().fetchAll();
        }
        if (event.assets) {
            clearMeshCache();
            clearMaterialCache();
        }

        const state = await commands.getExternalState();
        const touched = (kind: 'scene' | 'ui' | 'panel') => event.project || event.changed.includes(kind);

        if (touched('scene')) {
            const replaced = event.project || event.replaced.includes('scene');
            if (replaced) selection.clearSelection();
            await scene.applyExternal(state.scene, {
                replaced,
                sceneName: event.sceneName,
                prefab: event.prefab,
                writable: event.writable,
            });
            selection.retain(scene.entityNames());
        } else if (event.assets) {
            await scene.preloadAssets();
        }
        if (touched('ui')) ui.applyExternal(state.ui);
        if (touched('panel')) panel.applyExternal(state.panel);
        external.revision = state.revision;

        if (event.project || event.files) {
            await refreshLists();
            external.filesRevision++;
            await syncDocuments();
        }
        if (event.assets) external.assetsRevision++;
    }

    // One at a time, in the order the commands ran.
    let queue: Promise<void> = Promise.resolve();

    function onBridge(e: Event) {
        const event = (e as CustomEvent<ExternalEvent>).detail;
        queue = queue
            .then(() => apply(event))
            .catch((error: unknown) => {
                addToast(`Could not show an external change: ${(error as Error)?.message ?? error}`, 'error');
            });
    }

    // Only the desktop driver's window has a bridge to report to.
    watch(
        () => [external.revision, scene.dirty, ui.dirty, panel.dirty, scene.editingPrefab, unsavedAssets().join('|')] as const,
        ([revision, sceneDirty, uiDirty, panelDirty, editingPrefab, assets]) => {
            if (!('vio' in window)) return;
            commands
                .reportPageState({
                    revision,
                    scene: sceneDirty,
                    ui: uiDirty,
                    panel: panelDirty,
                    editingPrefab,
                    assets: assets === '' ? [] : assets.split('|'),
                })
                .catch(() => {});
        },
        { immediate: true },
    );

    // Writers without a bridge to this page (a standalone MCP server, another
    // editor) are noticed when the user comes back to it.
    function onFocus() {
        queue = queue.then(syncDocuments).catch(() => {});
    }

    onMounted(() => {
        window.addEventListener('vio:bridge', onBridge);
        window.addEventListener('focus', onFocus);
        if (!('vio' in window)) return;
        // A reloaded page is up to date with whatever happened before it.
        commands
            .getExternalState()
            .then((state) => (external.revision = state.revision))
            .catch(() => {});
    });
    onUnmounted(() => {
        window.removeEventListener('vio:bridge', onBridge);
        window.removeEventListener('focus', onFocus);
    });
}
