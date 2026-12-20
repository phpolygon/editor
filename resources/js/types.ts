// ─── Entity & Scene ─────────────────────────────────────────────────────────

export interface EntityNode {
    name: string;
    components: ComponentData[];
    children: EntityNode[];
    expanded?: boolean;
    /**
     * Prefab class this entity is an instance of. Its `components` are then the
     * authored OVERRIDES on top of what the prefab's build() produces, not the
     * entity's full component set.
     */
    prefab?: string;
    /**
     * The id references point at. In a document only referenced entities carry
     * one; in a running game's world snapshot every entity does.
     */
    id?: number;
}

export interface ComponentData {
    _class: string;
    properties: Record<string, unknown>;
}

export interface SceneData {
    name: string;
    entities: EntityNode[];
    dirty: boolean;
    /** A large scene: `entities` is only the first page of `entityCount`. */
    truncated?: boolean;
    entityCount?: number;
    /** Why the loaded scene cannot be saved, or null. */
    readOnly?: string | null;
    /** Something went wrong without making the request fail. */
    warning?: string;
}

// ─── Component Schema ───────────────────────────────────────────────────────

export interface PropertySchemaDTO {
    name: string;
    type: string;
    default: unknown;
    editorHint?: string;
    min?: number;
    max?: number;
    step?: number;
    options?: string[];
    nullable?: boolean;
    /** FQCN of the element class for arrays of nested #[Serializable] objects. */
    elementType?: string;
    /** The value holds entity ids; an array property holds several. */
    entityRef?: boolean;
    /** List positions mean something, so an entry is emptied, not removed. */
    positional?: boolean;
}

export interface ComponentSchemaDTO {
    className: string;
    shortName: string;
    category: string;
    description?: string;
    properties: PropertySchemaDTO[];
}

// ─── API Responses ──────────────────────────────────────────────────────────

export interface ApiResponse<T = unknown> {
    ok: boolean;
    data: T;
    error?: string;
}

export interface CommandResponse<T = unknown> {
    ok: boolean;
    data: T;
    error?: string;
}

// ─── Asset Browser ───���────────────────────────���────────────────────────────

export interface AssetFileEntry {
    name: string;
    isDir: boolean;
    size: number;
    ext: string | null;
}

export interface AssetListResponse {
    files: AssetFileEntry[];
    path: string;
}

export interface HierarchyResponse {
    entities: EntityNode[];
}

export interface ComponentListResponse {
    categories: Record<string, ComponentSchemaDTO[]>;
}

export interface SchemaResponse {
    schema: ComponentSchemaDTO;
}

// ─── Project ────────────────────────────────────────────────────────────────

export interface ProjectConfig {
    name: string;
    projectDir: string;
    scenesPath: string;
    assetsPath: string;
    entryScene: string;
    scenes: string[];
}

// ─── Vec / Color ────────────────────────────────────────────────────────────

export interface Vec2 {
    x: number;
    y: number;
}

export interface Vec3 {
    x: number;
    y: number;
    z: number;
}

export interface Color {
    r: number;
    g: number;
    b: number;
    a: number;
}

// ─── Mesh / Material ────────────────────────────────────────────────────────

export interface MeshListEntry {
    id: string;
    version: number;
    pending: boolean;
}

export interface MeshListResponse {
    meshes: MeshListEntry[];
}

export interface MeshData {
    id: string;
    version: number;
    vertices: number[];
    normals: number[];
    uvs: number[];
    indices: number[];
    vertexCount: number;
    triangleCount: number;
}

export interface MaterialData {
    id: string;
    albedo: Color;
    roughness: number;
    metallic: number;
    emission: Color;
    alpha: number;
    shader: string;
    albedoTexture: string | null;
    clearcoat: number;
    clearcoatRoughness: number;
    normalIntensity: number;
    useEnvironmentMap: boolean;
    normalPattern: string | null;
    surfacePattern: string | null;
}
