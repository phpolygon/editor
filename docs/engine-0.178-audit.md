# Engine 0.178 audit: what the editor does not expose yet

Status 2026-12-20, editor branch `chore/engine-0.178`, engine `v0.39.1` → `v0.178.0`.
Sizes: **S** up to a day, **M** a few days, **L** one to several weeks (rough estimates, not measured).

Method: a real `ComponentRegistry` extraction over the engine's `src/` before and after the bump; scene and
prefab-class round trips of all 108 serializable components with default and non-default values; the other items
by comparing engine classes with the editor's catalogs. "Verified" means it was run, "read" means it was
concluded from the source only.

## Numbers

| | 0.39.1 | 0.178.0 |
|---|---|---|
| Components the registry finds | 57 | 108 (52 new, `CharacterDnaComponent` removed) |
| Inspector properties | 287 | 755 |
| Non-string properties that land in a plain text field | 25 | 81 |
| Systems in the engine | 42 | 84 |
| Extraction errors | 0 | 0 |

Component classes without `#[Serializable]` (invisible to the editor): `Conversation`, `FigureFacing`, `IdleLook`.

New components by category:

- **Motion (12):** Crane, CranePart, Grazer, RouteFollower, RouteObstacle, Signals, SignalSpin, SignalSwitch, SignalTrack, SignalTrackItem, TransportItem, TransportRun
- **Rendering (16):** AgingVolume, BedGrowth, DecalVolume, FogVolume, FoliageInstances, GrassBender, GrassField, HeatSource, HeightFog, Outline, PlanarMirror, SkinnedMeshRenderer, SlotStack, SurfaceText, Swarm, WaterDisturber
- **Gameplay (8):** GateActivator, HaulerBrain, MeleeAttack, Perception, RollerShutter, ShooterIntent, SquadMember, WeaponReliability
- **Animation (5):** FigureBodyPart, HaulLink, HumanoidHaul, HumanoidWalker, PosePlayer
- **Lighting (4):** EmissiveAreaLight, InteriorVolume, LightCone, RectAreaLight
- **Staging (4):** StagedDemonstration, StagedMover, StagedPart, StagedSignal
- **Activity (2):** ActivityRegion, Relevance. **UI (1):** ProgressBoard

## Ranked list

### 1. Saving can destroy or break a scene (verified) — S to M, engine first

**Status: the editor side is fixed on this branch; the scene path needs the next engine release.** The findings
below describe the state before the fix.

- The editor now runs every generated PHP scene before writing it (`SceneRoundTripCheck`). With engine 0.178.0 a
  scene with `RouteFollower`, `SignalTrack` or `TransportRun` is **not saved** (error, file and document unchanged).
- The prefab class generator is fixed and needs no engine release.
- The engine fix is on `fix/scene-codegen-roundtrip` in the engine repository (not released). With it, the same
  scenes save completely; the editor needs no change.
- With 0.178.0 a scene with a tagged or persistent **child** entity is refused too: that engine writes neither for
  children, so the old editor dropped them silently. Fixed by the same engine branch.
- Also found: a prefab instance without a stored position was saved as a scene that does not load (missing `use`
  of `Vec3`; the editor now fills the position in).

- `RouteFollower.points` and `SignalTrack.points`: the generated scene and prefab class pass the stored flat floats
  to a constructor that expects `list<Vec3>`. The file loads with PHP warnings and every point is lost. The save
  command reports nothing.
- `TransportRun`: the generated **scene** passes the stored arrays to `?TransportEquipment` parameters. Loading
  throws a `TypeError`, even for a freshly added component with default values. The **prefab class** loads but
  drops `manual` and `machine` when they hold values.
- `Billboard.mode` and `Camera3DComponent.projectionType` are dropped by the editor's prefab class generator:
  both are non-backed enums, which `PrefabClassGenerator::renderEnum` skips. This already happens on 0.39.1.
- Editor lacks: nothing detects these; `DroppedPropertyDetector` only knows the empty-constructor case.
- Depends on: the engine's `PhpCodeGenerator` for the scene path (new engine release) and the editor's
  `PrefabClassGenerator::constructorArgs` for the prefab path. A save-time round-trip check in the editor would
  catch this whole class of bug.

The other 103 serializable components came back unchanged on both paths. Array properties other than the two
point lists were only tested with defaults and with a list of two strings, not with realistic content.

### 2. Inspector field types — M, editor only

- 81 properties that are not strings get `StringField`: 34 arrays, 22 enums, 19 `Vec3` without an editor hint,
  3 `Color`, 2 `Rect`, 1 `Quaternion`. Cause: the resolver matches `Vec3`/`Color`/`Quaternion` by short name while
  the schema carries the fully qualified class name, and there is no enum, rect or list editor.
- Read, not run (`FieldResolver.vue` passes the value and the schema through unchanged): typing into such a field
  sends a string for an array or object property, which would break the saved scene.
- Lacks: enum dropdown (the schema has to send the cases), FQCN matching, rect editor, point-list editor,
  read-only fallback for unknown types.
- Depends on: nothing. Point-list editing pays off most together with viewport gizmos (item 9).

### 3. Speech synthesis — L

- Engine: `Audio/Speech` (Chatterbox, VoxCPM2, MOSS-TTS, Python runner, Docker and SSH workers, manifest, cache),
  CLI `speech:setup`, `speech:sync`, `speech:design`; `Audio/Dsp/Voice` (voice chain, vocoder, pitch, matching).
- Editor lacks: everything. The audio workspace only has the sfxr/wave synthesizer.
- Depends on: Python or Docker on the machine. A plan exists (`SPEECH-SYNTHESIZER-PLAN.md`, not committed,
  in the main checkout); its engine column describes v0.61.2 and is out of date. Checked by name search in 0.178:
  its phase E1 (model parameters with `parameterSchema()`) is there; no `SpeechSession` (E2), no `pronunciation` or
  `closeSentences` (E3), no `VoiceProfile::schema()` (E4).

### 4. Mesh animation — L

- Engine: `PoseRig`, `PoseClip`, `PoseLibrary`, `BakedClipSet`, facial `Blink`/`LookAt`/`ExpressionSet`,
  `SkinnedMeshData` and registry, `VatBaker`, `MorphTargets`; components `PosePlayer`, `SkinnedMeshRenderer`,
  `HumanoidWalker`, `SignalSpin`/`SignalTrack`, `Crane`, `RollerShutter`, `Staged*`.
- Editor lacks: rig view, clip timeline, preview. The viewport draws none of the skinned or signal-driven motion.
- Depends on: a serialisable clip and rig format (read: clips are built in PHP code today), items 1 and 2.

### 5. UI widgets — M

- Engine: 25 widget classes. Editor catalog: 10.
- Lacks: Callout, Checkbox, Dropdown, Image, MenuButton, ProgressBar, Repeater, ScrollView, Separator, Slider,
  Stack, Stepper, TextArea, TextInput, Toggle. All 15 round-trip through `WidgetSerializer` (verified with default
  instances). Also `Menu/*`, focus styles and `UI/Accessibility`.
- Fields of kind `other` have no editor at all, for example `Label.color`, `Label.fontSize`, `focusable`,
  `styleOverride`, `TabView.tabs`, `BarChart.series`.
- Depends on: `RecordingRenderer2D` preview per widget; the binding contract in the `ui-design` skill.

### 6. Materials — M to L

- Engine: `Material` has 109 constructor parameters. The editor handles 14 keys (`MaterialData`,
  `ProjectAssetCache::materialToArray`).
- Lacks: everything else, for example ORM/normal/emission textures, two-sided, alpha cutoff, glass, frost,
  wetness, grime, window lights, grass and foliage wind, fur and hair, triplanar, splat layers, tessellation.
- Risk (read): re-saving a material read from a scene's registry writes only those 14 keys.
- Depends on: a Three.js preview will not match most looks; an engine-rendered preview would (item 9).

### 7. Mesh generators and geometry — S (nodes), M (generators)

- Engine: `ProceduralMeshEvaluator` now also has `lathe` and `ellipseLoft`; the editor's mesh node panel does not
  offer them. **S**
- 24 `*Mesh` classes with `generate()` (bevel box, beam, tube loft, hull loft, sweep, sphere zone, hair, bird,
  car body …), plus `CatmullClark`, decimation, `WallWithOpenings`. Only the 8 basic primitives are nodes. These
  need evaluator nodes in the engine first. **M**
- `MeshData.tangents` is not part of the editor's mesh DTO.

### 8. Engine prefabs, roofs, doors, vegetation — M

- Engine: `Prefab/` door, roof and furniture builders, palm trees, `Vehicles/Car`, `Vegetation/` plant generator
  and grass, `Scene/Layout` sockets, mount lines and zones.
- Editor lacks: the prefab palette scans project classes only; no parameter UI for builders, no plant editor,
  no socket overlay.

### 9. Viewport fidelity and gizmos — L

- New visual components (fog, decals, grass, foliage, mirrors, area lights, light cones, swarms, surface text,
  outline) are not drawn in the Three.js viewport.
- Post processing (`ImageLook`, colour LUTs, tone mapping, sun shafts, heat haze), graphics settings and effect
  registry have no editor UI.
- Options: more Three.js approximations, or a vio-rendered preview using the engine itself.

### 10. Systems, gameplay and navigation — M

- 84 systems; `SystemRegistry` exists but is never filled, so there is no system list or configuration.
- Navigation: `NavGrid`, `NavMesh` baking and steering without bake or overlay view.
- `Perception`, `SquadMember`, `MeleeAttack`, `WeaponReliability` are editable as plain fields only.

### 11. Smaller items — S each

- Locale tools (`LocaleMatcher`), input map and rebinding editor, camera flight and timeline beats, audio export as
  OGG/Opus/FLAC (engine `Audio/Codec`; the editor writes WAV only), terrain `CoastField`.
- The build UI (and the engine CLI) still offer PHP 8.4 although the engine requires `>=8.5`.

## Packaging and runtime notes

- A packaged Electron build ships `nativephp/php-bin` (8.5.6, NTS, **no vio, no parallel**). Editing works
  without vio (PHPUnit passes that way), but Play and the helper commands run on that binary (`PHP_BINARY`), so a
  game cannot open a window from the packaged editor. Scene and prefab round trips also ran on this binary with
  the same result as on the development PHP. `php-bin-vio/bin/php.exe` (8.5.5 ZTS, vio 2.50.1) via
  `NATIVEPHP_PHP_BINARY_PATH=php-bin-vio/` avoids this (the highest vio floor found in the engine source is 2.40.0). The engine already required `ext-vio` in 0.39.1.
  Not verified: an actual `native:build`, and whether a game build from the packaged editor needs vio.
- NativePHP picks the bundled PHP by the building machine's `major.minor`. Building with PHP 8.4 or older now
  fails at runtime (`platform_check.php` requires 8.5).
- In-process scene loading uses the editor's engine, not the project's. A project pinned to an older engine that
  references `CharacterDnaComponent` will not load.
- The engine writes `game.log` into its own package directory (`vendor/phpolygon/phpolygon/`) when the editor boots it
  headless; 0.39.1 did too. A packaged build should exclude the file, and a write-protected install needs
  `PHPOLYGON_PATH_LOGS`. There is no CI in this repository.
