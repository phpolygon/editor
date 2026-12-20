<script setup lang="ts">
import { ref } from 'vue';
import PanelHeader from '@/components/layout/PanelHeader.vue';
import HierarchyNode from './HierarchyNode.vue';
import { useSceneStore } from '@/stores/scene';
import { useToast } from '@/composables/useToast';

const sceneStore = useSceneStore();
const { addToast } = useToast();
const newEntityName = ref('');
const showInput = ref(false);
const rootDragOver = ref(false);
const search = ref('');

async function addRootEntity() {
    if (!showInput.value) {
        showInput.value = true;
        return;
    }
    const name = newEntityName.value.trim();
    if (!name) return;
    await sceneStore.createEntity(name);
    newEntityName.value = '';
    showInput.value = false;
    addToast(`Entity "${name}" created`, 'info');
}

function cancelAdd() {
    showInput.value = false;
    newEntityName.value = '';
}

// Root-level drop: reparent to root (null parent)
function onRootDragOver(e: DragEvent) {
    e.preventDefault();
    if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
    rootDragOver.value = true;
}

function onRootDragLeave() {
    rootDragOver.value = false;
}

async function onRootDrop(e: DragEvent) {
    e.preventDefault();
    rootDragOver.value = false;
    const entityName = e.dataTransfer?.getData('text/plain');
    if (!entityName) return;

    try {
        await sceneStore.reparentEntity(entityName, null);
    } catch {
        addToast('Reparent failed', 'error');
    }
}
</script>

<template>
    <div class="flex flex-col h-full bg-editor-panel">
        <PanelHeader title="Hierarchy" />

        <div v-if="sceneStore.totalEntities !== null" class="p-1 border-b border-editor-border" data-testid="large-scene">
            <input
                v-model="search"
                class="w-full bg-editor-input border border-editor-border text-editor-text text-xs px-1 py-0.5 rounded focus:border-editor-accent focus:outline-none"
                placeholder="Search name, component or prefab (Enter)"
                @keyup.enter="sceneStore.searchEntities(search)"
            />
            <div class="text-[11px] text-editor-muted pt-1">
                Large scene: {{ sceneStore.entities.length }} of {{ sceneStore.totalEntities.toLocaleString('en') }} entities listed. Prefab instances are drawn without their geometry.
            </div>
        </div>

        <div
            class="flex-1 overflow-y-auto p-1"
            :class="{ 'bg-editor-accent/5': rootDragOver }"
            @dragover="onRootDragOver"
            @dragleave="onRootDragLeave"
            @drop="onRootDrop"
        >
            <HierarchyNode
                v-for="node in sceneStore.entities"
                :key="node.name"
                :node="node"
                :depth="0"
            />
            <div
                v-if="sceneStore.entities.length === 0"
                class="text-xs text-editor-muted p-2"
            >
                {{ sceneStore.loading ? 'Loading...' : 'No scene loaded' }}
            </div>
        </div>

        <!-- Add entity -->
        <div class="border-t border-editor-border p-1">
            <div v-if="showInput" class="flex gap-1">
                <input
                    v-model="newEntityName"
                    class="flex-1 bg-editor-input border border-editor-border text-editor-text text-xs px-1 py-0.5 rounded focus:border-editor-accent focus:outline-none"
                    placeholder="Entity name"
                    @keyup.enter="addRootEntity"
                    @keyup.escape="cancelAdd"
                />
                <button
                    class="text-xs px-1 hover:bg-editor-hover rounded"
                    @click="addRootEntity"
                >
                    OK
                </button>
            </div>
            <button
                v-else
                class="w-full text-xs py-1 rounded hover:bg-editor-hover active:bg-editor-active"
                @click="addRootEntity"
            >
                + Add Entity
            </button>
        </div>
    </div>
</template>
