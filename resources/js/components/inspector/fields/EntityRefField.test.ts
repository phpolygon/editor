import { beforeEach, describe, expect, it } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import EntityRefField from './EntityRefField.vue';
import Select from '@/components/ui/Select.vue';
import { useSceneStore } from '@/stores/scene';
import { resolveFieldComponent } from './resolveFieldComponent';
import type { PropertySchemaDTO } from '@/types';

function node(name: string, id?: number) {
    return { name, id, components: [], children: [] };
}

function field(props: Record<string, unknown>) {
    return mount(EntityRefField, { props: { label: 'source', modelValue: null, ...props } });
}

/** The pickers, typed loosely: the test only reads props and emits. */
function selects(wrapper: ReturnType<typeof field>): VueWrapper<any>[] {
    return wrapper.findAllComponents(Select) as unknown as VueWrapper<any>[];
}

describe('EntityRefField', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        useSceneStore().entities = [node('Lever', 3), node('entity_7'), node('Lamp')];
    });

    it('is what every reference property gets', () => {
        for (const type of ['int', '?int', 'array']) {
            expect(resolveFieldComponent({ type, entityRef: true } as PropertySchemaDTO)).toBe(EntityRefField);
        }
    });

    it('shows the target by name, including a numbered one', () => {
        expect(selects(field({ modelValue: 3 }))[0].props('modelValue')).toBe('Lever');
        expect(selects(field({ modelValue: 7 }))[0].props('modelValue')).toBe('entity_7');
        expect(selects(field({ modelValue: 99 }))[0].props('modelValue')).toBe('#99');
    });

    it('sends the picked name, and null for none', () => {
        const wrapper = field({ modelValue: 3 });
        const [select] = selects(wrapper);
        select.vm.$emit('update:modelValue', 'Lamp');
        select.vm.$emit('update:modelValue', ' none');

        expect(wrapper.emitted('update:modelValue')).toEqual([['Lamp'], [null]]);
    });

    it('edits a list entry by entry', async () => {
        const wrapper = field({ modelValue: [3, 99], list: true });
        const rows = selects(wrapper);

        rows[0].vm.$emit('update:modelValue', 'Lamp');
        rows[2].vm.$emit('update:modelValue', 'Lever');
        await wrapper.find('[data-testid="entity-ref-remove"]').trigger('click');

        expect(wrapper.emitted('update:modelValue')).toEqual([[['Lamp', 99]], [[3, 99, 'Lever']], [[99]]]);
    });

    it('empties a positional slot but drops a plain list entry', () => {
        const positional = field({ modelValue: [3, 99], list: true, positional: true });
        const plain = field({ modelValue: [3, 99], list: true });
        selects(positional)[0].vm.$emit('update:modelValue', ' none');
        selects(plain)[0].vm.$emit('update:modelValue', ' none');

        expect(positional.emitted('update:modelValue')).toEqual([[[0, 99]]]);
        expect(plain.emitted('update:modelValue')).toEqual([[[99]]]);
    });

    it('keeps the keys of a map', async () => {
        const wrapper = field({ modelValue: { head: 3 }, list: true });
        await wrapper.find('[data-testid="entity-ref-key"]').setValue('arm');
        selects(wrapper)[1].vm.$emit('update:modelValue', 'Lamp');

        expect(wrapper.emitted('update:modelValue')).toEqual([[{ head: 3, arm: 'Lamp' }]]);
    });
});
