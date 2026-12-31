<?php

declare(strict_types=1);

namespace Survos\Baku;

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
     * since this client opened it (a new bake). The stamp of the open is kept next to the file.
     *
     * @return bool whether it was (re)opened
     */
    public function hold(string $session, string $blend): bool
    {
        $blend = realpath($blend) ?: $blend;
        $stamp = $blend.'.baku';
        $now = ['session' => $session, 'size' => filesize($blend), 'mtime' => filemtime($blend)];
        $info = $this->call($session, 'session.info');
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
