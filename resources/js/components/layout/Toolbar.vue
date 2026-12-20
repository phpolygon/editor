<script setup lang="ts">
import { computed, ref } from 'vue';
import {
    FolderOpen,
    FolderInput,
    History,
    Play,
    Square,
    Hammer,
    RotateCw,
    FilePlus2,
    Save,
    Undo2,
    Redo2,
    Plus,
    Package,
    PackageOpen,
    FileCode,
    Box,
    Circle,
    Cylinder,
    Square as SquareIcon,
    Image,
    SquareDashed,
    Film,
    Terminal,
} from 'lucide-vue-next';
import * as commands from '@/bridge/commands';
import { useSceneStore } from '@/stores/scene';
import { useEditorStore } from '@/stores/editor';
import { useProjectStore } from '@/stores/project';
import { useSelectionStore } from '@/stores/selection';
import { useToast } from '@/composables/useToast';
import { useDialog } from '@/composables/useDialog';
import { WORKSPACES } from '@/workspaces';
import Button from '@/components/ui/Button.vue';
import IconButton from '@/components/ui/IconButton.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import Select from '@/components/ui/Select.vue';
import Menu from '@/components/ui/Menu.vue';
import MenuItem from '@/components/ui/MenuItem.vue';
import MenuLabel from '@/components/ui/MenuLabel.vue';
import MenuSeparator from '@/components/ui/MenuSeparator.vue';
import ToolbarGroup from '@/components/ui/ToolbarGroup.vue';
import BuildGameModal from '@/components/layout/BuildGameModal.vue';
import OpenSceneModal from '@/components/layout/OpenSceneModal.vue';
import type { PrimitiveType } from '@/bridge/commands';

const sceneStore = useSceneStore();
const editorStore = useEditorStore();
const projectStore = useProjectStore();
const selectionStore = useSelectionStore();
const { addToast } = useToast();
const { prompt, confirm } = useDialog();

const showBuild = ref(false);
const showOpenScene = ref(false);

const workspaceOptions = computed(() =>
    WORKSPACES.map((w) => ({ value: w.id, label: w.label, icon: w.icon, title: w.label })),
);

const modeOptions = [
    { value: '2d' as const, label: '2D', title: '2D scene mode' },
    { value: '3d' as const, label: '3D', title: '3D scene mode' },
];


async function loadRecent() {
    try {
        await projectStore.fetchRecent();
    } catch {
        // Non-fatal — show whatever is cached.
    }
}

async function openRecent(dir: string, name: string) {
    try {
        await projectStore.openRecent(dir);
        addToast(`Project "${projectStore.name}" opened`, 'success');
    } catch (e: any) {
        addToast(e?.message ?? `Failed to open "${name}"`, 'error');
    }
}

async function addPrimitive(type: PrimitiveType) {
    try {
        const name = await sceneStore.createPrimitive(type, selectionStore.selectedEntity ?? null);
        selectionStore.selectEntity(name);
        addToast(`Added ${type}`, 'success');
    } catch (e: any) {
        addToast(e?.message ?? `Failed to add ${type}`, 'error');
    }
}

async function addEmpty() {
    try {
        await sceneStore.createEntity('Entity', selectionStore.selectedEntity ?? null);
        addToast('Added empty entity', 'success');
    } catch (e: any) {
        addToast(e?.message ?? 'Failed to add entity', 'error');
    }
}

async function addSprite() {
    try {
        const name = await sceneStore.createSprite(selectionStore.selectedEntity ?? null);
        selectionStore.selectEntity(name);
        addToast('Added sprite', 'success');
    } catch (e: any) {
        addToast(e?.message ?? 'Failed to add sprite', 'error');
    }
}

function warnLeftEmpty(left: { entity: string; property: string; target?: string | null }[]) {
    if (left.length === 0) return;
    const list = left.slice(0, 3).map((r) => `${r.entity}.${r.property}${r.target ? ` → ${r.target}` : ''}`);
    const more = left.length > 3 ? ` and ${left.length - 3} more` : '';
    addToast(`References the prefab cannot keep were left empty: ${list.join(', ')}${more}`, 'error', 8000);
}

async function saveAsPrefab() {
    const selected = selectionStore.selectedEntity;
    if (!selected) return;
    const name = await prompt({
        title: 'Save as prefab snapshot',
        message: 'Name for the reusable prefab:',
        value: selected,
        placeholder: 'prefab_name',
    });
    if (name === null) return;
    try {
        const result = await sceneStore.savePrefab(selected, name || null);
        addToast(`Saved prefab: ${result.name}`, 'success');
        warnLeftEmpty(result.unresolvedReferences ?? []);
    } catch (e: any) {
        addToast(e?.message ?? 'Failed to save prefab', 'error');
    }
}

/**
 * Turn one of the project's legacy `.prefab.json` snapshots into a class.
 *
 * The JSON file stays put — scenes that already inlined a copy of it still
 * work; converting changes what new placements get.
 */
async function convertPrefabAsset() {
    // `path` is already relative to assets/ — the same form the converter and
    // the spawner take.
    let prefabs: { name: string; path: string }[] = [];
    try {
        const listed = await commands.listPrefabs();
        prefabs = listed.prefabs ?? [];
    } catch {
        prefabs = [];
    }

    if (prefabs.length === 0) {
        addToast('This project has no assets/prefabs/*.prefab.json to convert', 'info');
        return;
    }

    const which = await prompt({
        title: 'Convert JSON prefab',
        message: `Which prefab? (${prefabs.map((p) => p.name).join(', ')})`,
        value: prefabs[0].name,
        placeholder: 'prefab name',
    });
    if (which === null) return;

    const match = prefabs.find((p) => p.name === which);
    if (!match) {
        addToast(`No prefab named "${which}"`, 'error');
        return;
    }

    try {
        const result = await commands.convertPrefabAsset(match.path);
        addToast(`Converted to ${result.className} — place it from the prefab palette`, 'success');
    } catch (e: any) {
        addToast(e?.message ?? 'Failed to convert the prefab', 'error');
    }
}

/**
 * Save the selection as a PHP prefab class — the reusable kind: scenes
 * reference it and the engine rebuilds its geometry on load, so editing the
 * prefab reaches every placement.
 */
async function saveAsPrefabClass() {
    const selected = selectionStore.selectedEntity;
    if (!selected) return;
    const name = await prompt({
        title: 'Save as prefab class',
        message: 'Class name for the prefab:',
        value: selected,
        placeholder: 'StreetLantern',
    });
    if (name === null) return;
    try {
        const result = await sceneStore.createPrefabClass(selected, { className: name || undefined });
        addToast(
            `${result.replaced ? 'Updated' : 'Created'} prefab class: ${result.className}`,
            'success',
        );
        warnLeftEmpty(result.unresolvedReferences ?? []);
    } catch (e: any) {
        addToast(e?.message ?? 'Failed to create the prefab class', 'error');
    }
}

/**
 * Start or stop the game.
 *
 * Saves a dirty scene first: the game loads scene files from disk, so playing
 * without saving would silently run the previous state — the single most
 * confusing thing a Play button can do.
 */
async function togglePlay() {
    if (editorStore.playing) {
        await editorStore.stop();
        addToast('Game stopped', 'info');
        return;
    }

    if (!projectStore.opened) {
        addToast('Open a project before playing', 'error');
        return;
    }

    if (sceneStore.dirty) {
        try {
            // A dropped property means the game is about to run without it —
            // worth saying before the play session starts.
            const warning = await sceneStore.save();
            if (warning) addToast(warning, 'error');
        } catch (e: any) {
            addToast(e?.message ?? 'Could not save the scene before playing', 'error');
            return;
        }
    }

    const started = await editorStore.play();
    if (started) addToast('Game started', 'success');
    else if (editorStore.playError) addToast(editorStore.playError, 'error');
}

async function rebuild() {
    try {
        await sceneStore.reload();
        addToast('Scene rebuilt', 'success');
    } catch (e: any) {
        addToast(e?.message ?? 'Rebuild failed', 'error');
    }
}

async function openProject() {
    try {
        await projectStore.openProjectWithDialog();
        addToast(`Project "${projectStore.name}" opened`, 'success');
    } catch (e: any) {
        if (e?.message !== 'No directory selected') {
            addToast(e?.message ?? 'Failed to open project', 'error');
        }
    }
}

async function importProject() {
    try {
        const { created } = await projectStore.importProjectWithDialog();
        addToast(
            created
                ? `Project "${projectStore.name}" imported`
                : `Project "${projectStore.name}" opened`,
            'success',
        );
    } catch (e: any) {
        if (e?.message !== 'No directory selected') {
            addToast(e?.message ?? 'Failed to import project', 'error');
        }
    }
}

async function newScene() {
    const name = await prompt({
        title: 'New scene',
        message: 'Scene name (authored in the editor, saved as PHP):',
        placeholder: 'main_level',
    });
    if (!name) return;
    try {
        await sceneStore.createScene(name);
        addToast(`Scene "${sceneStore.name}" created`, 'success');
    } catch (e: any) {
        addToast(e?.message ?? 'Failed to create scene', 'error');
    }
}

async function save() {
    // While a prefab is open the store writes the prefab class instead; say so,
    // because "Scene saved" would be a lie about what just happened.
    const prefab = sceneStore.editingPrefab;

    if (prefab && !sceneStore.prefabWritable) {
        const ok = await confirm({
            title: 'Prefab was edited by hand',
            message:
                'Saving regenerates this prefab and discards the changes made to its file directly. Continue?',
            confirmLabel: 'Overwrite',
            danger: true,
        });
        if (!ok) return;
    }

    try {
        const warning = await sceneStore.save();
        if (warning) addToast(warning, 'error');
        else addToast(prefab ? 'Prefab saved — every instance follows it' : 'Scene saved', 'success');
    } catch (e: any) {
        addToast(e?.message ?? 'Save failed', 'error');
    }
}

/**
 * Write the scene with prefab references expanded.
 *
 * Separate from Save on purpose: the flattened file no longer follows its
 * prefabs, so it is something you ask for explicitly.
 */
async function exportFlattened() {
    try {
        const result = await sceneStore.exportFlattened();
        const kept = result.notFlattened?.length ?? 0;
        addToast(
            kept > 0
                ? `Exported flattened — ${result.flattened} expanded, ${kept} kept as references`
                : `Exported flattened — ${result.flattened} prefab instances expanded`,
            kept > 0 ? 'info' : 'success',
        );
        if (result.warning) addToast(result.warning, 'info');
    } catch (e: any) {
        addToast(e?.message ?? 'Flattened export failed', 'error');
    }
}

/** Leave prefab editing and return to the scene it was opened from. */
async function closePrefab() {
    try {
        if (sceneStore.dirty) await sceneStore.save();
        const returned = await sceneStore.closePrefab();
        addToast(
            returned ? 'Back to the scene' : 'Prefab closed — no scene was open to return to',
            returned ? 'info' : 'info',
        );
    } catch (e: any) {
        addToast(e?.message ?? 'Failed to leave the prefab', 'error');
    }
}

async function switchScene(sceneName: string) {
    if (!sceneName || sceneName === sceneStore.name) return;
    if (
        sceneStore.dirty &&
        !(await confirm({
            title: 'Unsaved changes',
            message: 'You have unsaved changes that will be lost. Continue?',
            confirmLabel: 'Discard & switch',
            danger: true,
        }))
    ) {
        return;
    }
    try {
        await sceneStore.load(sceneName);
        addToast(`Scene "${sceneName}" loaded`, 'success');
    } catch (e: any) {
        addToast(e?.message ?? 'Failed to load scene', 'error', 10000);
    }
}
</script>

<template>
    <div class="flex items-center gap-1 px-2 h-11 bg-editor-panel border-b border-editor-border shrink-0">
        <!-- Project -->
        <ToolbarGroup>
            <Button :icon="FolderOpen" @click="openProject">Open</Button>
            <Button
                :icon="FolderInput"
                title="Create the editor manifest for an existing PHPolygon project folder"
                @click="importProject"
            >
                Import
            </Button>
            <Menu align="left" width="min-w-[260px] max-w-[440px]">
                <template #trigger="{ toggle }">
                    <IconButton
                        :icon="History"
                        label="Recent projects"
                        @click="() => { loadRecent(); toggle(); }"
                    />
                </template>
                <template #default="{ close }">
                    <MenuLabel>Recent projects</MenuLabel>
                    <div v-if="projectStore.recent.length === 0" class="px-3 py-2 text-xs text-editor-muted">
                        No recent projects
                    </div>
                    <MenuItem
                        v-for="r in projectStore.recent"
                        :key="r.dir"
                        :icon="FolderOpen"
                        @click="() => { openRecent(r.dir, r.name); close(); }"
                    >
                        <span class="block truncate">{{ r.name }}</span>
                        <span class="block text-[10px] text-editor-muted truncate" dir="rtl">{{ r.dir }}</span>
                    </MenuItem>
                </template>
            </Menu>
        </ToolbarGroup>

        <!-- Workspace switcher -->
        <ToolbarGroup>
            <SegmentedControl
                :model-value="editorStore.workspace"
                :options="workspaceOptions"
                @update:model-value="editorStore.setWorkspace"
            />
        </ToolbarGroup>

        <!-- Play + rebuild -->
        <ToolbarGroup :divider="editorStore.workspace === 'scene'">
            <Button
                :icon="editorStore.playing ? Square : Play"
                :variant="editorStore.playing ? 'danger' : 'success'"
                :disabled="editorStore.playStarting"
                @click="togglePlay"
            >
                {{ editorStore.playing ? 'Stop' : editorStore.playStarting ? 'Starting…' : 'Play' }}
            </Button>
            <IconButton
                v-if="projectStore.opened"
                :icon="Terminal"
                :active="editorStore.consoleOpen"
                label="Game output — stdout and errors from the running game"
                @click="editorStore.toggleConsole()"
            />
            <IconButton
                v-if="projectStore.opened"
                :icon="Hammer"
                label="Build game — package the project into a standalone executable"
                @click="showBuild = true"
            />
            <IconButton
                v-if="editorStore.workspace === 'scene'"
                :icon="RotateCw"
                label="Rebuild: reload the scene from PHP (re-runs build(), re-captures meshes/materials)"
                :disabled="sceneStore.loading || !sceneStore.name"
                @click="rebuild"
            />
        </ToolbarGroup>

        <span
            v-if="sceneStore.readOnly && !sceneStore.editingPrefab"
            class="inline-flex items-center h-7 px-2 rounded-md bg-amber-500/15 text-amber-300 text-xs whitespace-nowrap"
            data-testid="scene-read-only"
            :title="sceneStore.readOnly"
        >Read-only</span>

        <BuildGameModal v-model="showBuild" />
        <OpenSceneModal v-model="showOpenScene" @select="switchScene" />

        <!-- Scene-only controls -->
        <template v-if="editorStore.workspace === 'scene'">
            <!-- Editing a prefab is a different mode: what is open is not a
                 scene, and saving reaches every instance of it. -->
            <ToolbarGroup v-if="sceneStore.editingPrefab">
                <span
                    class="inline-flex items-center gap-1.5 h-7 px-2 rounded-md bg-editor-accent/15
                           text-editor-accent text-xs font-medium"
                    :title="sceneStore.editingPrefab"
                >
                    <FileCode :size="13" />
                    Prefab: {{ sceneStore.name }}
                    <span v-if="!sceneStore.prefabWritable" class="text-amber-400">(hand-edited)</span>
                </span>
                <IconButton
                    :icon="Save"
                    label="Save prefab — updates every instance"
                    :disabled="sceneStore.loading"
                    @click="save"
                />
                <Button :icon="Undo2" title="Back to the scene" @click="closePrefab">
                    Close
                </Button>
            </ToolbarGroup>

            <ToolbarGroup v-else>
                <Button
                    :icon="FilePlus2"
                    :disabled="!projectStore.opened"
                    title="Create a new scene"
                    @click="newScene"
                >
                    New Scene
                </Button>
                <IconButton
                    :icon="Save"
                    label="Save scene (Ctrl+S)"
                    :disabled="sceneStore.loading || !sceneStore.name"
                    @click="save"
                />
                <IconButton
                    :icon="PackageOpen"
                    label="Export flattened — writes prefab contents into the scene instead of references"
                    :disabled="sceneStore.loading || !sceneStore.name"
                    @click="exportFlattened"
                />
                <IconButton
                    :icon="Undo2"
                    label="Undo (Ctrl+Z)"
                    :disabled="sceneStore.loading || !sceneStore.name"
                    @click="sceneStore.undoAction()"
                />
                <IconButton
                    :icon="Redo2"
                    label="Redo (Ctrl+Shift+Z)"
                    :disabled="sceneStore.loading || !sceneStore.name"
                    @click="sceneStore.redoAction()"
                />
            </ToolbarGroup>

            <!-- Scene selector -->
            <ToolbarGroup>
                <Button
                    :icon="Film"
                    :disabled="!projectStore.opened"
                    :title="sceneStore.name ? `Current scene: ${sceneStore.name} — click to open another` : 'Open a scene'"
                    @click="showOpenScene = true"
                >
                    {{ sceneStore.name || 'Open Scene…' }}
                </Button>
                <span
                    v-if="sceneStore.dirty"
                    class="w-2 h-2 rounded-full bg-editor-accent shrink-0"
                    title="Unsaved changes"
                />
            </ToolbarGroup>

            <!-- Create + prefab -->
            <ToolbarGroup>
                <Menu align="left" width="min-w-[180px]">
                    <template #trigger="{ toggle }">
                        <Button :icon="Plus" :disabled="!sceneStore.name" @click="toggle">Create</Button>
                    </template>
                    <template #default="{ close }">
                        <MenuItem :icon="SquareDashed" @click="() => { addEmpty(); close(); }">
                            Empty Entity
                        </MenuItem>
                        <template v-if="sceneStore.mode === '2d'">
                            <MenuSeparator />
                            <MenuLabel>2D</MenuLabel>
                            <MenuItem :icon="Image" @click="() => { addSprite(); close(); }">Sprite</MenuItem>
                        </template>
                        <template v-else>
                            <MenuSeparator />
                            <MenuLabel>3D Primitive</MenuLabel>
                            <MenuItem :icon="Box" @click="() => { addPrimitive('box'); close(); }">Box</MenuItem>
                            <MenuItem :icon="Circle" @click="() => { addPrimitive('sphere'); close(); }">Sphere</MenuItem>
                            <MenuItem :icon="Cylinder" @click="() => { addPrimitive('cylinder'); close(); }">Cylinder</MenuItem>
                            <MenuItem :icon="SquareIcon" @click="() => { addPrimitive('plane'); close(); }">Plane</MenuItem>
                        </template>
                    </template>
                </Menu>
                <Menu align="left" width="min-w-[260px]">
                    <template #trigger="{ toggle }">
                        <Button
                            :icon="Package"
                            :disabled="!selectionStore.selectedEntity"
                            :title="selectionStore.selectedEntity ? 'Save selection as a prefab' : 'Select an entity first'"
                            @click="toggle"
                        >
                            Prefab
                        </Button>
                    </template>
                    <template #default="{ close }">
                        <MenuItem
                            :icon="FileCode"
                            @click="() => { saveAsPrefabClass(); close(); }"
                        >
                            Save selection as prefab
                        </MenuItem>
                        <MenuSeparator />
                        <MenuLabel>Legacy</MenuLabel>
                        <!-- JSON prefabs are copies: editing one reaches nothing
                             already placed. Kept for the projects that have them,
                             with a way out. -->
                        <MenuItem
                            :icon="Package"
                            @click="() => { saveAsPrefab(); close(); }"
                        >
                            Save as JSON snapshot (copy)
                        </MenuItem>
                        <MenuItem
                            :icon="FileCode"
                            @click="() => { convertPrefabAsset(); close(); }"
                        >
                            Convert a JSON prefab to a class…
                        </MenuItem>
                    </template>
                </Menu>
            </ToolbarGroup>

            <!-- 2D / 3D mode -->
            <ToolbarGroup :divider="false">
                <SegmentedControl
                    :model-value="sceneStore.mode"
                    :options="modeOptions"
                    :disabled="!sceneStore.name"
                    @update:model-value="sceneStore.setMode"
                />
            </ToolbarGroup>
        </template>

        <div class="flex-1" />

        <span class="text-xs font-medium text-editor-muted pr-1">PHPolygon Editor</span>
    </div>
</template>
