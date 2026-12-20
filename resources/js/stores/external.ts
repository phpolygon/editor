import { defineStore } from 'pinia';
import { ref } from 'vue';

/**
 * Counts changes to project files made from outside the window. Panels that
 * keep their own list of files watch it and fetch again.
 */
export const useExternalStore = defineStore('external', () => {
    const filesRevision = ref(0);
    /** The last outside change to the documents that is on screen. */
    const revision = ref(0);

    return { filesRevision, revision };
});
