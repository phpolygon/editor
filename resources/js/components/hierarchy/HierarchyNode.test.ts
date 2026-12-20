// @vitest-environment happy-dom
import { beforeEach, describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { useContextMenu } from '@/composables/useContextMenu';
import { useSelectionStore } from '@/stores/selection';
import HierarchyNode from './HierarchyNode.vue';

const node = { name: 'Player', components: [], children: [] };

describe('HierarchyNode context menu', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        useContextMenu().hide();
    });

    it('selects the entity and opens the menu on right click', async () => {
        const selection = useSelectionStore();
        selection.selectEntity('Other');

        const wrapper = mount(HierarchyNode, { props: { node, depth: 0 } });
        await wrapper.find('[draggable="true"]').trigger('contextmenu');

        expect(selection.selectedEntities).toEqual(['Player']);
        expect(useContextMenu().visible.value).toBe(true);
        expect(useContextMenu().items.value.map((item) => item.label)).toContain('Rename');
    });
});
