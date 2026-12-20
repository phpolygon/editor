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
 * material, shader, terrain and audio editors keep their open document in the
 * page only: just their asset lists are refreshed.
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
        () => [external.revision, scene.dirty, ui.dirty, panel.dirty, scene.editingPrefab] as const,
        ([revision, sceneDirty, uiDirty, panelDirty, editingPrefab]) => {
            if (!('vio' in window)) return;
            commands
                .reportPageState({ revision, scene: sceneDirty, ui: uiDirty, panel: panelDirty, editingPrefab })
                .catch(() => {});
        },
        { immediate: true },
    );

    onMounted(() => {
        window.addEventListener('vio:bridge', onBridge);
        if (!('vio' in window)) return;
        // A reloaded page is up to date with whatever happened before it.
        commands
            .getExternalState()
            .then((state) => (external.revision = state.revision))
            .catch(() => {});
    });
    onUnmounted(() => window.removeEventListener('vio:bridge', onBridge));
}
