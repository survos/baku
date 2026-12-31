<?php

declare(strict_types=1);

namespace Survos\Baku;

/**
 * The scene as a session.watch stream describes it: apply the snapshot, then each delta, and read the current state.
 *
 * Follows SESSION-WATCH.md: apply `removed`, then merge `objects` by name (a missing field keeps its last value),
 * replace `outliner` and `cameras` when present, keep camera, frame and blend path unless sent (`camera: null`
 * clears the camera). Mesh buffers are kept by hash for the life of the state, as the stream sends each one once.
 */
final class SceneState
{
    /** @var array<string, array> visible evaluated mesh objects, by name */
    public array $objects = [];
    /** @var array<string, string> raw mesh buffers by hash (decode with Mesh::decode) */
    public array $meshes = [];
    public ?array $camera = null;
    /** @var list<array> every camera, as the snapshot gives them */
    public array $cameras = [];
    /** @var list<array> every scene object: name, object_type, parent, collections */
    public array $outliner = [];
    public int $frame = 0;
    public int $revision = 0;
    public ?int $frameStart = null;
    public ?int $frameEnd = null;
    public ?float $fps = null;
    public string $blendPath = '';

    /**
     * Apply one watch frame. Returns what changed: names of objects added, changed and removed, and whether the
     * camera or frame moved, for a compact report to a person or an agent.
     *
     * @param array<string, string> $meshes the frame's raw buffers by hash
     *
     * @return array{added: list<string>, changed: list<string>, removed: list<string>, frame: bool, camera: bool}
     */
    public function apply(array $header, array $meshes = []): array
    {
        $diff = ['added' => [], 'changed' => [], 'removed' => [], 'frame' => false, 'camera' => false];
        foreach ($header['removed'] ?? [] as $name) {
            if (isset($this->objects[$name])) {
                unset($this->objects[$name]);
                $diff['removed'][] = $name;
            }
        }
        foreach ($header['objects'] ?? [] as $o) {
            $name = (string) $o['name'];
            $diff[isset($this->objects[$name]) ? 'changed' : 'added'][] = $name;
            $this->objects[$name] = $o + ($this->objects[$name] ?? []);
        }
        $this->meshes += $meshes;
        if (\array_key_exists('camera', $header) && $header['camera'] !== $this->camera) {
            $this->camera = $header['camera'];
            $diff['camera'] = true;
        }
        if (isset($header['frame']) && (int) $header['frame'] !== $this->frame) {
            $this->frame = (int) $header['frame'];
            $diff['frame'] = true;
        }
        foreach (['cameras' => 'cameras', 'outliner' => 'outliner', 'blend_path' => 'blendPath'] as $key => $prop) {
            if (\array_key_exists($key, $header)) {
                $this->$prop = $header[$key];
            }
        }
        $this->revision = (int) ($header['revision'] ?? $this->revision);
        $this->frameStart = isset($header['frame_start']) ? (int) $header['frame_start'] : $this->frameStart;
        $this->frameEnd = isset($header['frame_end']) ? (int) $header['frame_end'] : $this->frameEnd;
        $this->fps = isset($header['fps']) ? (float) $header['fps'] : $this->fps;

        return $diff;
    }

    /** An object's world position (the translation column of its column-major matrix), or null. */
    public function position(string $name): ?array
    {
        $m = $this->objects[$name]['matrix_world'] ?? null;

        return \is_array($m) && 16 === \count($m) ? [$m[12], $m[13], $m[14]] : null;
    }
}
