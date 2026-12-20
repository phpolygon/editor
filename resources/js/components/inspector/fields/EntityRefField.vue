<script setup lang="ts">
/**
 * Picker for an #[EntityRef] property. The value holds entity ids; picking
 * sends the target's NAME, which the backend turns into an id (giving the
 * target one if it has none).
 */
import { computed, ref, watch } from 'vue';
import { X, Plus } from 'lucide-vue-next';
import EntityPicker from '@/components/ui/EntityPicker.vue';
import { findEntities } from '@/bridge/commands';
import { useSceneStore } from '@/stores/scene';
import type { EntityNode } from '@/types';

const props = withDefaults(defineProps<{
    label: string;
    modelValue: unknown;
    /** An array property: a list, or a map from a name to an entity. */
    list?: boolean;
    positional?: boolean;
}>(), { list: false, positional: false });

const emit = defineEmits<{ 'update:modelValue': [value: unknown] }>();

const scene = useSceneStore();

/** Targets outside the loaded page of a large scene, looked up by id. */
const found = ref(new Map<number, string>());

watch(
    [() => props.modelValue, () => scene.entities, () => scene.totalEntities],
    async () => {
        if (scene.totalEntities === null) {
            found.value = new Map();
            return;
        }
        const value = props.modelValue;
        const ids = (typeof value === 'object' && value !== null ? Object.values(value) : [value])
            .filter((id): id is number => typeof id === 'number' && id !== 0);
        if (ids.length === 0) return;
        try {
            const { entities } = await findEntities({ ids });
            found.value = new Map(entities.flatMap((e) => (e.id === null ? [] : [[e.id, e.name] as const])));
        } catch {
            // They stay shown by number.
        }
    },
    { immediate: true },
);

/** An entity goes by its `id`, else by the number of an `entity_<n>` name. */
const namesById = computed(() => {
    const names = new Map<number, string>();
    const numbered = new Map<number, string>();
    const all: string[] = [];
    const walk = (nodes: EntityNode[]) => {
        for (const node of nodes) {
            all.push(node.name);
            const match = /^entity_([1-9]\d*)$/.exec(node.name);
            if (typeof node.id === 'number') names.set(node.id, node.name);
            else if (match) numbered.set(Number(match[1]), node.name);
            walk(node.children);
        }
    };
    walk(scene.entities);
    // A large scene shows a page: a number in a name there may be the explicit
    // id of an entity outside it, so only the backend can tell.
    if (scene.totalEntities === null) {
        for (const [id, name] of numbered) if (!names.has(id)) names.set(id, name);
    }
    for (const [id, name] of found.value) if (!names.has(id)) names.set(id, name);
    return { names, all };
});

const NONE = ' none';

const options = computed(() => [
    { value: NONE, label: '— none —' },
    ...namesById.value.all.map((name) => ({ value: name, label: name })),
]);

/** What the select shows for a stored id; an unknown one stays visible. */
function selected(id: unknown): string {
    if (typeof id !== 'number' || id === 0) return NONE;
    return namesById.value.names.get(id) ?? `#${id}`;
}

/** A large scene lists only a page, so a named target outside it is no surprise. */
function looksUnknown(value: string): boolean {
    return scene.totalEntities === null || value.startsWith('#');
}

function optionsFor(id: unknown) {
    const value = selected(id);
    return options.value.some((o) => o.value === value)
        ? options.value
        : [...options.value, { value, label: looksUnknown(value) ? `${value} (not listed)` : value }];
}

/** The value to send for a picked option; an unlisted id is sent back as it is. */
function picked(option: string, previous: unknown): unknown {
    if (option === NONE) return null;
    return option === selected(previous) ? previous : option;
}

const isMap = computed(
    () => typeof props.modelValue === 'object' && props.modelValue !== null && !Array.isArray(props.modelValue),
);

const rows = computed<[string, unknown][]>(() =>
    typeof props.modelValue === 'object' && props.modelValue !== null ? Object.entries(props.modelValue) : [],
);

const newKey = ref('');

function emitRows(next: [string, unknown][], map = isMap.value) {
    emit('update:modelValue', map ? Object.fromEntries(next) : next.map(([, value]) => value));
}

function setRow(index: number, option: string) {
    // Only a position or a name is worth keeping empty.
    if (option === NONE && !props.positional && !isMap.value) return removeRow(index);
    const next: [string, unknown][] = rows.value.map(([key, value]) => [key, value]);
    const value = picked(option, next[index][1]);
    next[index][1] = value ?? 0;
    emitRows(next);
}

function removeRow(index: number) {
    emitRows(rows.value.filter((_, i) => i !== index));
}

/** A name starts (or extends) a map; without one the list grows. */
function addRow(option: string) {
    if (option === NONE && !props.positional) return;
    const value = option === NONE ? 0 : option;
    const key = newKey.value.trim();
    const map = isMap.value || (key !== '' && rows.value.length === 0);
    if (map && key === '') return;
    emitRows([...rows.value, [map ? key : String(rows.value.length), value]], map);
    newKey.value = '';
}
</script>

<template>
    <div class="flex items-start gap-2 py-0.5 text-xs">
        <span class="w-24 shrink-0 truncate text-editor-muted pt-1.5" :title="label">{{ label }}</span>

        <EntityPicker
            v-if="!list"
            class="flex-1 min-w-0"
            data-testid="entity-ref"
            :model-value="selected(modelValue)"
            :options="optionsFor(modelValue)"
            @update:model-value="(option) => emit('update:modelValue', picked(option, modelValue))"
        />

        <div v-else class="flex-1 min-w-0 flex flex-col gap-1">
            <div v-for="([key, value], index) in rows" :key="key" class="flex items-center gap-1">
                <span class="shrink-0 max-w-16 truncate text-editor-muted" :title="key">{{ key }}</span>
                <EntityPicker
                    class="flex-1 min-w-0"
                    data-testid="entity-ref-row"
                    :model-value="selected(value)"
                    :options="optionsFor(value)"
                    @update:model-value="(option) => setRow(index, option)"
                />
                <button
                    class="shrink-0 text-editor-muted hover:text-red-400"
                    title="Remove entry"
                    data-testid="entity-ref-remove"
                    @click="removeRow(index)"
                >
                    <X :size="12" />
                </button>
            </div>
            <div class="flex items-center gap-1">
                <Plus :size="12" class="shrink-0 text-editor-muted" />
                <input
                    v-if="isMap || rows.length === 0"
                    v-model="newKey"
                    class="w-20 h-7 px-1 rounded-md bg-editor-input border border-editor-border"
                    :placeholder="isMap ? 'name' : 'name (map)'"
                    data-testid="entity-ref-key"
                />
                <EntityPicker
                    class="flex-1 min-w-0"
                    data-testid="entity-ref-add"
                    :model-value="''"
                    :options="options"
                    placeholder="add entity…"
                    @update:model-value="addRow"
                />
            </div>
        </div>
    </div>
</template>
