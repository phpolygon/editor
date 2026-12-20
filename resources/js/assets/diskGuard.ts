/**
 * The mesh, material, shader, terrain and audio workspaces (and the textures
 * the mesh import and the terrain bake write) keep their open
 * document in the page only, while other writers (MCP, another window) change
 * the same files. A workspace remembers the revision it loaded or wrote; saving
 * passes it back, so the backend refuses to overwrite a change nobody saw here.
 */
import { ApiError } from '@/bridge/api';
import * as commands from '@/bridge/commands';
import { useDialog } from '@/composables/useDialog';
import { useToast } from '@/composables/useToast';

export type AssetKind = 'mesh' | 'material' | 'shader' | 'terrain' | 'audio' | 'texture';

/** The file a workspace document stands for, as the page last saw it. */
export interface OpenedAsset {
    name: string;
    revision: string;
}

/** The revision of an asset without a file (see AssetRevision in the backend). */
export const ABSENT = 'absent';

/** The file name the backend derives from an asset name. */
export function fileName(name: string): string {
    return Array.from(new TextEncoder().encode(name), (byte) => {
        const char = String.fromCharCode(byte);
        return /[A-Za-z0-9_-]/.test(char) ? char : '_';
    }).join('');
}

/** Null when the revision cannot be read; saving then treats the file as unseen. */
async function revisionOf(kind: AssetKind, name: string): Promise<string | null> {
    try {
        return (await commands.getAssetRevision(kind, name)).revision ?? null;
    } catch {
        return null;
    }
}

/** Call BEFORE reading the content: a change in between is then still noticed. */
export async function openedAsset(kind: AssetKind, name: string): Promise<OpenedAsset | null> {
    const revision = await revisionOf(kind, name);
    return revision === null ? null : { name: fileName(name), revision };
}

/** What a successful save leaves the document standing for. */
export function writtenAsset(name: string, result: { revision?: string }): OpenedAsset {
    return { name: fileName(name), revision: result.revision ?? ABSENT };
}

/**
 * Write an asset unless that would overwrite something this document has not
 * seen; then ask first. A document saved under another name than the opened one
 * expects no file there.
 */
export async function guardedSave<T>(
    kind: AssetKind,
    name: string,
    opened: OpenedAsset | null,
    write: (expectedRevision?: string) => Promise<T>,
): Promise<T> {
    try {
        return await write(opened && opened.name === fileName(name) ? opened.revision : ABSENT);
    } catch (error) {
        if (!(error instanceof ApiError) || error.status !== 409) throw error;

        const overwrite = await useDialog().confirm({
            title: `Overwrite ${kind} "${fileName(name)}"?`,
            message: error.message,
            confirmLabel: 'Overwrite',
            danger: true,
        });
        if (!overwrite) throw new Error(`Not saved: ${error.message}`);

        return await write(undefined);
    }
}

/** Changes already reported while the document had unsaved edits. */
const reported = new Set<string>();

/**
 * Catch up with the file behind an open document: reload it when nothing on
 * screen would be lost, else keep the screen and say so.
 */
export async function syncAsset(options: {
    kind: AssetKind;
    opened: () => OpenedAsset | null;
    isDirty: () => boolean;
    /** Must leave the document alone if it was edited while reading. */
    reload: (name: string) => Promise<unknown>;
    /** The file was deleted; the document on screen stays, as a new one. */
    gone: () => void;
}): Promise<void> {
    const doc = options.opened();
    if (!doc) return;
    const revision = await revisionOf(options.kind, doc.name);
    if (revision === null || revision === doc.revision || options.opened() !== doc) return;

    const { addToast } = useToast();
    const label = `The ${options.kind} "${doc.name}"`;

    if (options.isDirty()) {
        const key = `${options.kind}:${doc.name}:${revision}`;
        if (reported.has(key)) return;
        reported.add(key);
        addToast(`${label} changed on disk. Your unsaved version was kept; saving asks before overwriting.`, 'error');
    } else if (revision === ABSENT) {
        options.gone();
        addToast(`${label} was deleted on disk. It stays open here, unsaved.`, 'info');
    } else {
        await options.reload(doc.name);
        addToast(`${label} changed on disk and was reloaded.`, 'info');
    }
}
