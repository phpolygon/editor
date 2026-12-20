import { afterEach, beforeEach, describe, expect, it, vi, type Mock } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';

vi.mock('@/bridge/commands', () => ({
    findEntities: vi.fn(),
    updateProperty: vi.fn(),
    getEntity: vi.fn(),
    getEntityHierarchy: vi.fn(),
}));

import * as commands from '@/bridge/commands';
import EntityRefField from './EntityRefField.vue';
import { useSceneStore } from '@/stores/scene';

const mocks = commands as unknown as Record<string, Mock>;

const lamp = (source: number) => ({
    name: 'Lamp',
    components: [{ _class: 'SignalSwitch', properties: { source } }],
    children: [],
});

describe('EntityRefField in a scene too large to load', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        for (const fn of Object.values(mocks)) fn.mockReset();
        const scene = useSceneStore();
        scene.totalEntities = 50000;
        // The page: neither target is on it.
        scene.entities = [lamp(7), { name: 'entity_7', components: [], children: [] }];
        mocks.findEntities.mockImplementation(async (query) =>
            query.ids
                ? { total: 1, entities: [{ name: 'FarLever', id: 7 }] }
                : { total: 900, entities: [{ name: `Far_${query.search}`, id: null }] },
        );
    });

    afterEach(() => vi.useRealTimers());

    it('names a target outside the page by asking for its id', async () => {
        const wrapper = mount(EntityRefField, { props: { label: 'source', modelValue: 7 } });
        await flushPromises();

        expect(wrapper.find('[data-testid="entity-picker-toggle"]').text()).toBe('FarLever');
    });

    it('searches the whole scene and picks a result', async () => {
        vi.useFakeTimers();
        const wrapper = mount(EntityRefField, { props: { label: 'source', modelValue: null } });
        await wrapper.find('[data-testid="entity-picker-toggle"]').trigger('click');
        await vi.advanceTimersByTimeAsync(0);

        const search = wrapper.find('[data-testid="entity-picker-search"]');
        await search.setValue('do');
        await search.setValue('door');
        await vi.advanceTimersByTimeAsync(200);

        // Once on opening, once for what was typed last.
        expect(mocks.findEntities.mock.calls.map((call) => call[0].search)).toEqual(['', 'door']);
        expect(wrapper.text()).toContain('1 of 900');
        await wrapper.find('[data-testid="entity-picker-result"]').trigger('click');
        expect(wrapper.emitted('update:modelValue')).toEqual([['Far_door']]);
    });

    it('keeps the inspected entity when its reference is set', async () => {
        const scene = useSceneStore();
        mocks.getEntity.mockResolvedValue({ entities: [lamp(9)] });

        await scene.setEntityReference('Lamp', 'SignalSwitch', 'source', 'FarDoor');

        expect(mocks.getEntityHierarchy).not.toHaveBeenCalled();
        expect(scene.findEntity('Lamp')?.components[0].properties.source).toBe(9);
    });
});
