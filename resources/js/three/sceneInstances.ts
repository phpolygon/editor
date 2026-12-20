import * as THREE from 'three';
import type { SceneInstanceGroup } from '@/bridge/commands';
import { loadMesh } from './meshCache';
import { loadMaterial, placeholderMaterial } from './materialCache';

const STRIDE = 10;

export function decodeFloats(base64: string): Float32Array {
    const binary = atob(base64);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
    return new Float32Array(bytes.buffer);
}

/**
 * A large scene drawn as one instanced mesh per mesh and material. An overview:
 * single instances cannot be picked or moved.
 */
export async function buildSceneInstances(groups: SceneInstanceGroup[]): Promise<THREE.Group> {
    const root = new THREE.Group();
    root.name = '__instances';
    const matrix = new THREE.Matrix4();
    const position = new THREE.Vector3();
    const rotation = new THREE.Quaternion();
    const scale = new THREE.Vector3();

    for (const group of groups) {
        const geometry = await loadMesh(group.meshId);
        if (!geometry) continue;
        const material = (group.materialId ? await loadMaterial(group.materialId) : null) ?? placeholderMaterial();
        const mesh = new THREE.InstancedMesh(geometry, material, group.count);
        const values = decodeFloats(group.transforms);
        for (let i = 0; i < group.count; i++) {
            const at = i * STRIDE;
            position.fromArray(values, at);
            rotation.fromArray(values, at + 3);
            scale.fromArray(values, at + 7);
            mesh.setMatrixAt(i, matrix.compose(position, rotation, scale));
        }
        mesh.computeBoundingSphere();
        root.add(mesh);
    }

    return root;
}
