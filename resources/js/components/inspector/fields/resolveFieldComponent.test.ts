import { describe, expect, it } from 'vitest';
import type { PropertySchemaDTO } from '@/types';
import { resolveFieldComponent } from './resolveFieldComponent';
import AssetField from './AssetField.vue';
import MaterialAssetField from './MaterialAssetField.vue';
import StringField from './StringField.vue';

function resolve(editorHint: string) {
    return resolveFieldComponent({ type: 'string', editorHint } as PropertySchemaDTO);
}

describe('resolveFieldComponent asset hints', () => {
    it('offers the file browser for file assets', () => {
        expect(resolve('asset')).toBe(AssetField);
        expect(resolve('asset:texture')).toBe(AssetField);
    });

    it('keeps the material picker', () => {
        expect(resolve('asset:material')).toBe(MaterialAssetField);
    });

    it('keeps mesh ids as plain text', () => {
        expect(resolve('asset:mesh')).toBe(StringField);
    });
});
