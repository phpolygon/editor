import { defineStore } from 'pinia';
import { ref } from 'vue';

/**
 * Counts changes made from outside the window: panels that keep their own list
 * of files watch `filesRevision`, the viewport watches `assetsRevision`.
 */
export const useExternalStore = defineStore('external', () => {
    const filesRevision = ref(0);
    const assetsRevision = ref(0);
    /** The last outside change to the documents that is on screen. */
    const revision = ref(0);

    return { filesRevision, assetsRevision, revision };
});
