<script setup lang="ts">
/**
 * Choose an entity by name. A scene small enough to be loaded as a whole gets
 * a select of all of them; a large one, of which the page holds only a part,
 * searches the backend.
 */
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import Select from '@/components/ui/Select.vue';
import { findEntities } from '@/bridge/commands';
import { useSceneStore } from '@/stores/scene';

const props = defineProps<{
    modelValue: string;
    /** The choices of a small scene. Those of a large one that are not loaded entities (none) lead the results. */
    options: ReadonlyArray<{ value: string; label: string }>;
    /** Shown for an empty value: a picker that only adds. */
    placeholder?: string;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

const scene = useSceneStore();
const large = computed(() => scene.totalEntities !== null);

const open = ref(false);
const query = ref('');
const matches = ref<string[]>([]);
const total = ref(0);
const failed = ref(false);
const input = ref<HTMLInputElement | null>(null);

const label = computed(() =>
    props.modelValue === ''
        ? (props.placeholder ?? '')
        : (props.options.find((o) => o.value === props.modelValue)?.label ?? props.modelValue),
);

/** The "none" entry of the options: the one choice that is no entity name. */
const none = computed(() => props.options.find((o) => o.value === ' none'));

// Only the answer to the latest query counts.
let request = 0;
let timer: ReturnType<typeof setTimeout> | undefined;

async function search() {
    const mine = ++request;
    try {
        const result = await findEntities({ search: query.value });
        if (mine !== request) return;
        matches.value = result.entities.map((e) => e.name);
        total.value = result.total;
        failed.value = false;
    } catch {
        if (mine !== request) return;
        matches.value = [];
        total.value = 0;
        failed.value = true;
    }
}

function typed() {
    clearTimeout(timer);
    // What is listed answers an older query.
    request++;
    matches.value = [];
    total.value = 0;
    timer = setTimeout(search, 200);
}

async function toggle() {
    if (open.value) return close();
    open.value = true;
    query.value = '';
    matches.value = [];
    total.value = 0;
    failed.value = false;
    await nextTick();
    input.value?.focus();
    await search();
}

function close() {
    open.value = false;
    clearTimeout(timer);
    request++;
}

function pick(value: string) {
    close();
    emit('update:modelValue', value);
}

function pickFirst() {
    if (matches.value.length > 0) pick(matches.value[0]);
}

onBeforeUnmount(close);
</script>

<template>
    <Select
        v-if="!large"
        :model-value="modelValue"
        :options="options"
        :placeholder="placeholder"
        @update:model-value="(value) => emit('update:modelValue', value)"
    />
    <div v-else class="min-w-0 flex flex-col gap-1" @keydown.esc.stop="close">
        <button
            type="button"
            class="h-7 px-2 truncate text-left text-xs rounded-md bg-editor-input border border-editor-border"
            :title="label"
            :aria-expanded="open"
            data-testid="entity-picker-toggle"
            @click="toggle"
        >
            {{ label }}
        </button>
        <div v-if="open" class="flex flex-col rounded-md bg-editor-elevated border border-editor-border">
            <input
                ref="input"
                v-model="query"
                class="h-7 px-2 m-1 text-xs rounded-md bg-editor-input border border-editor-border"
                placeholder="search entities…"
                data-testid="entity-picker-search"
                @input="typed"
                @keydown.enter.prevent="pickFirst"
            />
            <ul class="max-h-48 overflow-auto">
                <li v-if="none">
                    <button type="button" class="w-full px-2 py-0.5 text-left hover:bg-editor-accent/20" @click="pick(none.value)">
                        {{ none.label }}
                    </button>
                </li>
                <li v-for="name in matches" :key="name">
                    <button
                        type="button"
                        class="w-full px-2 py-0.5 truncate text-left hover:bg-editor-accent/20"
                        data-testid="entity-picker-result"
                        @click="pick(name)"
                    >
                        {{ name }}
                    </button>
                </li>
            </ul>
            <p v-if="failed" class="px-2 py-1 text-red-400">The search failed.</p>
            <p v-else-if="total > matches.length" class="px-2 py-1 text-editor-muted">
                {{ matches.length }} of {{ total }} — type to narrow down
            </p>
        </div>
    </div>
</template>
