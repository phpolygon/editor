/**
 * A workspace opened from an entity edits a copy of its component values.
 * "Apply to Entity" must not silently write that copy over values that changed
 * since (MCP, another window, the inspector).
 */
import * as commands from '@/bridge/commands';
import { useDialog } from '@/composables/useDialog';

export interface EntityState {
    entity: string;
    /** Component class => the properties applying writes, null for all of them. */
    components: Record<string, string[] | null>;
    revision: string | null;
}

async function revisionOf(entity: string, components: EntityState['components']): Promise<string | null> {
    try {
        return (await commands.getComponentRevision(entity, components)).revision ?? null;
    } catch {
        return null;
    }
}

export async function entityState(entity: string, components: EntityState['components']): Promise<EntityState> {
    return { entity, components, revision: await revisionOf(entity, components) };
}

/** Throws when the values changed and the user does not want them overwritten. */
export async function confirmEntityUnchanged(state: EntityState | null): Promise<void> {
    if (!state?.revision) return;
    const revision = await revisionOf(state.entity, state.components);
    // Unreadable (entity gone): writing reports that itself.
    if (revision === null || revision === state.revision) return;

    const message = `"${state.entity}" was changed after it was opened here. Nothing was written.`;
    const overwrite = await useDialog().confirm({
        title: `Overwrite "${state.entity}"?`,
        message,
        confirmLabel: 'Overwrite',
        danger: true,
    });
    if (!overwrite) throw new Error(`Not applied: ${message}`);
}
