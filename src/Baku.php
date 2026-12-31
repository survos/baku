<?php

declare(strict_types=1);

namespace Survos\Baku;

use Survos\BakuContracts\Hydrator;
use Survos\BakuContracts\Inventory\Collection;
use Survos\BakuContracts\Inventory\Datablock;
use Survos\BakuContracts\Inventory\IdCode;
use Survos\BakuContracts\Inventory\Image;
use Survos\BakuContracts\Inventory\Inventory;
use Survos\BakuContracts\Inventory\Library;
use Survos\BakuContracts\Inventory\ObjectEntry;
use Survos\BakuContracts\Inventory\SceneEntry;
use Survos\BakuContracts\ProgramResult;
use Survos\BakuContracts\Request\ProgramRunRequest;
use Survos\BakuContracts\SessionEntry;
use Survos\BakuContracts\SessionId;
use Symfony\Component\Process\Process;

/**
 * A warm headless Blender through Baku (https://github.com/anomalyco/baku).
 *
 * A session is one Blender editor plus a GPU worker that keep the open scene loaded between calls. Callers name their
 * sessions and leave them running, so later calls reuse them warm. call() returns what `ba --session S CMD --json`
 * prints: the command's result object. A failure raises BakuError with Baku's code and fix hint.
 *
 * Calls to a running session go straight to its socket (BakuSocket: about 0.03 ms a round trip instead of 7 ms for
 * the CLI from PHP). Session lifecycle (open, reset, shutdown) and calls to a parked session go through `ba`, which
 * resumes and recovers sessions.
 *
 * $home is a self-contained install (bin/ba, runtime/, cache/shaders, xdg/). Leave it null to use `ba` from PATH
 * with Baku's own defaults.
 */
final class Baku
{
    /** Commands that create, resume or end a session: `ba` handles them through its session manager. */
    public const LIFECYCLE = ['session.open', 'session.reset', 'session.shutdown'];

    /**
     * `ba` starts the session daemon on first use and the daemon outlives the call. PHP hands every open file to a
     * child, so a daemon started while the caller held a lock would keep that lock forever. Close every descriptor
     * above stderr before exec.
     */
    private const CLOSE_FDS = ['/bin/sh', '-c', 'for fd in $(ls /dev/fd); do [ "$fd" -gt 2 ] && eval "exec $fd>&-"; done; exec "$@"', 'ba'];

    /** @var \Closure(list<string>, array<string,string>, float): array{int, string, string} */
    private \Closure $runner;

    private ?BakuSocket $socket;

    /**
     * @param \Closure(list<string>, array<string,string>, float): array{int, string, string}|null $runner runs `ba`
     *                                                                                                     (tests pass a fake, which also turns the default socket off); returns [exit, stdout, stderr]
     */
    public function __construct(
        private ?string $home = null,
        private string $cwd = '.',
        ?\Closure $runner = null,
        bool $useSocket = true,
        ?BakuSocket $socket = null,
        private ?string $runtime = null,
    ) {
        if ('' === $this->home) {
            $this->home = null;
        }
        if ('' === $this->runtime) {
            $this->runtime = null;
        }
        // $useSocket decides, even when a socket is handed in: a container passes one whose flag is only known at runtime
        // (%env(bool:BAKU_SOCKET)%). A test's fake runner turns the default socket off.
        $this->socket = $useSocket ? ($socket ?? (null === $runner ? new BakuSocket($this->runtimeDir()) : null)) : null;
        $this->runner = $runner ?? function (array $cmd, array $env, float $timeout): array {
            $p = new Process([...self::CLOSE_FDS, ...$cmd], $this->cwd, $env, null, $timeout);
            $p->run();

            return [(int) $p->getExitCode(), $p->getOutput(), $p->getErrorOutput()];
        };
    }

    /** A session id for a name such as a scene key: Baku allows 1-64 characters from [A-Za-z0-9._-]. */
    public static function sessionId(string $prefix, string $name): string
    {
        return SessionId::for($prefix, $name);
    }

    /** The runtime root this client's sessions live under: the configured one, BAKU_HOME/runtime, or `ba`'s default. */
    public function runtimeDir(): string
    {
        return $this->runtime ?? (null === $this->home ? BakuSocket::defaultRuntime() : $this->home.'/runtime');
    }

    /** The direct socket client, for watch, seek and playback packs; null when the socket is turned off. */
    public function socket(): ?BakuSocket
    {
        return $this->socket;
    }

    /** @return list<string> */
    public function command(string $session, string $command, array $params = []): array
    {
        $cmd = [null === $this->home ? 'ba' : $this->home.'/bin/ba', '--session', $session, $command];
        if ([] !== $params) {
            array_push($cmd, '--json', json_encode($params, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION));
        }

        return $cmd;
    }

    /** @return array<string,string> */
    public function env(): array
    {
        $env = [];
        if (null !== $this->home) {
            $h = $this->home;
            $env = ['BAKU_RUNTIME_DIR' => "$h/runtime", 'BAKU_CACHE_DIR' => "$h/cache/shaders",
                'XDG_CONFIG_HOME' => "$h/xdg/config", 'XDG_STATE_HOME' => "$h/xdg/state"];
        }
        if (null !== $this->runtime) {
            $env['BAKU_RUNTIME_DIR'] = $this->runtime;
        }

        return $env;
    }

    public function call(string $session, string $command, array $params = [], float $timeout = 600): array
    {
        if (null !== $this->socket && !\in_array($command, self::LIFECYCLE, true)) {
            try {
                return $this->socket->call($session, $command, $params, $timeout);
            } catch (BakuUnreachable) {
                // parked or not started: `ba` resumes it, and later calls take the socket
            }
        }
        [$exit, $out, $err] = ($this->runner)($this->command($session, $command, $params), $this->env(), $timeout);

        return self::decode($command, $exit, $out, $err);
    }

    /**
     * Sessions `ba` knows, with their state (running, parked …), and whether each has a socket now.
     *
     * @return list<SessionEntry>
     */
    public function sessions(): array
    {
        [$exit, $out, $err] = ($this->runner)([null === $this->home ? 'ba' : $this->home.'/bin/ba', 'session.list'], $this->env(), 30);
        $list = self::decode('session.list', $exit, $out, $err);
        $rows = [];
        foreach ($list['entries'] ?? [] as $e) {
            $rows[] = new SessionEntry((string) $e['session'], (string) ($e['state'] ?? 'unknown'), isset($e['pid']) ? (int) $e['pid'] : null,
                isset($e['started_at']) ? (float) $e['started_at'] : null, null !== $this->socket && $this->socket->available((string) $e['session']));
        }

        return $rows;
    }

    /**
     * The scene's health: scene.validate (drivers, cycles, missing images, zero scale, render settings) and, with
     * $lint, scene.lint (crossings and containment over frames such as "1:48"). Returns the reports even when they
     * find errors: check `ok` and `issues` / `findings`.
     *
     * @return array{ok: bool, validate: array, lint?: array}
     */
    public function check(string $session, ?string $lintFrames = null, array $validate = [], array $lint = []): array
    {
        $out = ['validate' => $this->report($session, 'scene.validate', $validate)];
        if (null !== $lintFrames) {
            $out['lint'] = $this->report($session, 'scene.lint', ['frames' => $lintFrames] + $lint);
        }

        return ['ok' => !\in_array(false, array_map(static fn (array $r): bool => (bool) ($r['ok'] ?? true), $out), true)] + $out;
    }

    public static function decode(string $command, int $exit, string $out, string $err = '', bool $failedCheckThrows = true): array
    {
        $json = json_decode(trim($out), true);
        if (!\is_array($json)) {
            $json = json_decode(trim($err), true); // `ba` writes its own errors (PARSE_ERROR …) to stderr
            $err = \is_array($json) ? '' : $err;
        }
        if (!\is_array($json)) {
            throw new BakuError($command, 'NO_JSON', trim($err ?: $out) ?: "exit $exit", null, $exit);
        }
        $failedCheck = false === ($json['ok'] ?? null) && !isset($json['error']);
        if ($failedCheck && !$failedCheckThrows) {
            return $json;
        }
        if (false === ($json['ok'] ?? null) || isset($json['error']) || 0 !== $exit) {
            $e = \is_array($json['error'] ?? null) ? $json['error'] : [];

            throw new BakuError($command, (string) ($e['code'] ?? 'FAILED'), (string) ($e['message'] ?? trim($err) ?: "exit $exit"), $e['fix_hint'] ?? null, $exit);
        }

        return $json;
    }

    /**
     * Have the session hold $blend, opening it only when the session holds another file or the file changed on disk
     * since this client opened it (a new bake). The stamp of the open is kept next to the file. A session that isn't
     * running is started by the open.
     *
     * @return bool whether it was (re)opened
     */
    public function hold(string $session, string $blend): bool
    {
        $blend = realpath($blend) ?: $blend;
        $stamp = $blend.'.baku';
        $now = ['session' => $session, 'size' => filesize($blend), 'mtime' => filemtime($blend)];
        try {
            $info = $this->call($session, 'session.info');
        } catch (BakuError $e) {
            // Baku dev never starts a session for a read-only query, as 0.7.5 did: a session that isn't running
            // holds nothing yet, and session.open below starts it.
            if ('NOT_FOUND' !== $e->bakuCode) {
                throw $e;
            }
            $info = [];
        }
        $was = is_file($stamp) ? json_decode((string) file_get_contents($stamp), true) : null;
        if (($info['filepath'] ?? '') === $blend && $was === $now) {
            return false;
        }
        $this->call($session, 'session.open', ['path' => $blend]);
        file_put_contents($stamp, json_encode($now)."\n");

        return true;
    }

    /**
     * script.run with inline code and return its value (Baku 0.7.x: Psychoscript; Blood builds: `ba run`), read from
     * result_file when it is over Baku's inline limit.
     */
    public function script(string $session, string $code, array $params = [], float $timeout = 600): mixed
    {
        return self::result($this->call($session, 'script.run', ['code' => $code] + ([] === $params ? [] : ['params' => $params]), $timeout));
    }

    /**
     * script.run on a program file: its relative imports resolve next to it and in $modulePaths (read only); fs
     * writes only under $root. Returns the program's value, read from result_file when it is over Baku's 32 KiB
     * inline limit.
     *
     * @param list<string> $modulePaths
     */
    public function run(string $session, string $path, string $root, array $modulePaths, array $params = [], float $timeout = 900): mixed
    {
        return self::result($this->call($session, 'script.run', ['path' => $path, 'root' => $root, 'module_paths' => array_values(array_unique($modulePaths)),
            'timeout_ms' => (int) ($timeout * 1000)] + ([] === $params ? [] : ['params' => $params]), $timeout + 60));
    }

    /**
     * program.run (Baku dev): compile a Blood program and run it in place on the session's live scene. Pass Blood
     * source, or a ProgramRunRequest for a .blood file, inputs or previews. $args (key=value, or a map) reach the
     * program through baku.arg_*, so one compiled program serves many calls. The scene changes in memory; save it
     * with session.save. Baku 0.7.5 has no program.run (UNKNOWN_COMMAND); use script() there.
     *
     * @param array<string, scalar> $args
     */
    public function program(string $session, string|ProgramRunRequest $program, array $args = [], float $timeout = 900): ProgramResult
    {
        $request = \is_string($program) ? new ProgramRunRequest(code: $program) : $program;
        if ([] !== $args) {
            $request = $request->withArgs($args);
        }
        if (!$request->hasOneSource()) {
            throw new \InvalidArgumentException('program.run takes exactly one of code, path or plugin.');
        }

        return ProgramResult::fromArray($this->call($session, Hydrator::command($request), Hydrator::toWire($request), $timeout));
    }

    /**
     * What the open scene holds, in the same shape survos/blend reads from a .blend file: data blocks by type (with
     * user counts, which a file doesn't keep), linked libraries and whether their files exist, images, collections,
     * objects with their transforms now (animation at the current frame applied) and scenes. Linked data appears
     * in full, as Blender loaded it.
     *
     * Baku 0.7.5 (script.run). The dev build has no script.run and needs a Blood version (not written yet).
     */
    public function inventory(string $session, bool $includeUi = false): Inventory
    {
        $raw = self::result($this->call($session, 'script.run', ['code' => self::INVENTORY], 300));
        $version = $this->call($session, 'session.info')['blender_version'] ?? null;
        $source = (string) ($raw['source'] ?? '');
        $dir = \dirname($source);

        $datablocks = $counts = $linked = [];
        foreach ($raw['datablocks'] ?? [] as $d) {
            $code = IdCode::fromIdType((string) $d['id_type']);
            $type = IdCode::type($code);
            if ('Library' === $type || (!$includeUi && \in_array($type, IdCode::UI_TYPES, true))) {
                continue;
            }
            $datablocks[] = new Datablock($type, $code, (string) $d['name'], $d['library'] ?? null, $d['users'] ?? null);
            $counts[$type] = ($counts[$type] ?? 0) + 1;
            if (null !== ($d['library'] ?? null)) {
                $linked[$d['library']][] = $code.':'.$d['name'];
            }
        }
        ksort($counts);
        $libraries = array_map(static function (array $l) use ($dir, $linked) {
            $resolved = IdCode::resolve((string) $l['path'], $dir);

            $keys = $linked[$l['name']] ?? [];
            sort($keys);

            return new Library((string) $l['name'], (string) $l['path'], $resolved, null === $resolved ? null : is_file($resolved), $keys);
        }, $raw['libraries'] ?? []);
        $images = array_map(static function (array $i) use ($dir) {
            $resolved = IdCode::resolve((string) $i['path'], $dir);
            $found = null === $resolved || 'GENERATED' === $i['source'] ? null : is_file($resolved);

            return new Image((string) $i['name'], (string) $i['path'], $i['source'] ?? null, (bool) $i['packed'], $resolved, $found, $i['library'] ?? null);
        }, $raw['images'] ?? []);
        $round = static fn (array $v) => array_map(static fn ($f) => 0.0 == $f ? 0.0 : round((float) $f, 6), $v);
        $objects = array_map(static fn (array $o) => new ObjectEntry(
            name: (string) $o['name'],
            type: (string) $o['type'],
            data: null === $o['data'] ? null : IdCode::fromIdType((string) $o['data'][0]).':'.$o['data'][1],
            parent: $o['parent'] ?? null,
            location: $round($o['location']),
            rotation: $round($o['rotation']),
            scale: $round($o['scale']),
            materials: $o['materials'] ?? [],
            library: $o['library'] ?? null,
        ), $raw['objects'] ?? []);

        return new Inventory(
            source: $source,
            blenderVersion: null === $version ? null : implode('.', \array_slice(explode('.', (string) $version), 0, 2)),
            counts: $counts,
            libraries: $libraries,
            scenes: array_map(static fn (array $s) => Hydrator::hydrate(SceneEntry::class, $s), $raw['scenes'] ?? []),
            collections: array_map(static fn (array $c) => new Collection(...$c), $raw['collections'] ?? []),
            objects: $objects,
            images: $images,
            datablocks: $datablocks,
        );
    }

    /**
     * A script.run answer's value. Over Baku's inline limit the value is not in `result` but written to the JSON file
     * named by `result_file`.
     */
    private static function result(array $r): mixed
    {
        if (null === ($r['result'] ?? null) && isset($r['result_file'])) {
            $json = @file_get_contents((string) $r['result_file']);
            if (false === $json) {
                throw new BakuError('script.run', 'RESULT_FILE', sprintf('script.run wrote its result to %s, which can\'t be read', $r['result_file']));
            }

            return json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        }

        return $r['result'] ?? null;
    }

    /**
     * render.frame. Pass an absolute path: `ba` resolves a relative one against its own working directory, the socket
     * against the daemon's. quality (1-100) sets the JPEG quality, as in renderFrames().
     */
    public function renderFrame(string $session, array $params, float $timeout = 600): array
    {
        $quality = $params['quality'] ?? null;
        unset($params['quality']);
        if (null === $quality) {
            return $this->call($session, 'render.frame', self::frame($params), $timeout);
        }

        return $this->renderFrames($session, [$params], $quality, $timeout)[0];
    }

    /**
     * Several render.frame calls in one script.run (Baku 0.7.x, Psychoscript), one result per frame, in order.
     *
     * $quality (1-100) is the JPEG quality, which render.frame can't override. It is set on the scene once for the
     * batch and put back afterwards. Changing it makes Baku ship the scene to its GPU worker again (about 0.9 s on a
     * large scene), so set it once per batch, never per frame.
     *
     * @param list<array> $frames render.frame params
     *
     * @return list<array>
     */
    public function renderFrames(string $session, array $frames, ?int $quality = null, float $timeout = 900): array
    {
        if (null !== $quality && ($quality < 1 || $quality > 100)) {
            throw new \InvalidArgumentException("JPEG quality must be 1-100, not $quality");
        }
        if ([] === $frames) {
            return [];
        }

        return $this->script($session, self::FRAMES, ['quality' => $quality, 'frames' => array_map(self::frame(...), $frames)], $timeout) ?? [];
    }

    private function report(string $session, string $command, array $params): array
    {
        if (null !== $this->socket) {
            try {
                return $this->socket->call($session, $command, $params, 600, failedCheckThrows: false);
            } catch (BakuUnreachable) {
            }
        }
        [$exit, $out, $err] = ($this->runner)($this->command($session, $command, $params), $this->env(), 600);

        return self::decode($command, $exit, $out, $err, failedCheckThrows: false);
    }

    private static function frame(array $params): array
    {
        if (isset($params['path']) && !str_starts_with($params['path'], '/')) {
            throw new \InvalidArgumentException("render.frame needs an absolute path, not {$params['path']}");
        }

        return $params + ['attach' => 'none'];
    }

    /** Psychoscript for inventory(): plain data, shaped like the Inventory DTO. */
    private const INVENTORY = <<<'JS'
const KINDS = ['actions', 'armatures', 'cache_files', 'cameras', 'collections', 'curves', 'fonts', 'grease_pencils',
  'hair_curves', 'images', 'lattices', 'lights', 'lightprobes', 'linestyles', 'masks', 'materials', 'meshes', 'metaballs',
  'movieclips', 'node_groups', 'objects', 'particles', 'pointclouds', 'scenes', 'shape_keys', 'sounds', 'speakers',
  'texts', 'textures', 'volumes', 'worlds'];
const lib = id => id && id.library ? id.library.name : null;
const names = list => [...list].map(x => x.name);
const coll = c => ({name: c.name, objects: names(c.objects), children: names(c.children), library: lib(c)});
const out = {source: D.filepath, blender_version: null, datablocks: [], libraries: [], scenes: [], collections: [], objects: [], images: []};
for (const k of KINDS) {
  const list = D[k];
  if (!list) continue;
  for (const id of list) out.datablocks.push({id_type: id.id_type, name: id.name, library: lib(id), users: id.users});
}
for (const l of D.libraries) out.libraries.push({name: l.name, path: l.filepath});
for (const c of D.collections) out.collections.push(coll(c));
for (const o of D.objects) out.objects.push({
  name: o.name, type: o.type, data: o.data ? [o.data.id_type, o.data.name] : null, parent: o.parent ? o.parent.name : null,
  location: [...o.location], rotation: [...o.rotation_euler], scale: [...o.scale],
  materials: [...o.material_slots].map(s => s.material ? s.material.name : null).filter(n => n !== null), library: lib(o)});
for (const i of D.images) out.images.push({name: i.name, path: i.filepath, source: i.source, packed: !!i.packed_file || i.packed_files.length > 0, library: lib(i)});
for (const s of D.scenes) out.scenes.push({
  name: s.name, frame_start: s.frame_start, frame_end: s.frame_end, fps: s.render.fps / s.render.fps_base,
  width: Math.round(s.render.resolution_x * s.render.resolution_percentage / 100),
  height: Math.round(s.render.resolution_y * s.render.resolution_percentage / 100),
  camera: s.camera ? s.camera.name : null, world: s.world ? s.world.name : null, engine: s.render.engine,
  collection: Object.assign(coll(s.collection), {name: s.name, library: null})});
return out;
JS;

    private const FRAMES = <<<'JS'
        const i = C.scene.render.image_settings, was = i.quality;
        if (params.quality !== null && params.quality !== was) i.quality = params.quality;
        try {
          const out = [];
          for (const f of params.frames) out.push(await ba.render.frame(f));
          return out;
        } finally { if (i.quality !== was) i.quality = was; }
        JS;
}
