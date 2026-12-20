import { describe, expect, it } from 'vitest';
import { decodeFloats } from './sceneInstances';

describe('decodeFloats', () => {
    it('reads the little-endian float32 values the backend packs', () => {
        const bytes = new Uint8Array(new Float32Array([1.5, -2, 0.25]).buffer);

        expect(Array.from(decodeFloats(btoa(String.fromCharCode(...bytes))))).toEqual([1.5, -2, 0.25]);
    });
});
