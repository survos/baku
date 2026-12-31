<?php

declare(strict_types=1);

namespace Survos\Baku;

use Survos\BakuContracts\Hydrator;
use Survos\BakuContracts\Request\WatchRequest;
use Survos\BakuContracts\SceneDelta;
use Survos\BakuContracts\SessionId;

/**
 * A Baku session's own socket, spoken directly (docs/protocol.md; upstream SESSION-WATCH.md).
 *
 * A running session writes `<runtime>/sessions/<name>.json` with its `socket_path` and a bearer `token`. Each
 * request is a u32 big-endian length plus a JSON object, `{"protocol":6,"cmd","params","token"}`, and replies have
 * the same framing. A command answers `{"ok":true,"result":…}` or `{"ok":false,"error":{code,message,fix_hint}}`,
 * with `{"keepalive":true}` every 200 ms while it runs. Observer calls (watch, packs) answer bare objects, skip
 * `{"idle":true}`, and end on a top-level `{"error":"…"}`. Some frames are followed by raw bytes whose lengths the
 * JSON gives.
 *
 * About 0.03 ms a round trip, against 7 ms for `ba` from PHP. A parked session has no socket: connect() throws
 * BakuUnreachable, and Baku falls back to `ba`, which resumes it. The token can run any script in the session, so
 * it never goes into an exception, a log or a reply.
 */
final class BakuSocket
{
    public const PROTOCOL = 6;

    /** No frame at all for this long means the daemon is gone (Baku's SILENCE_LIMIT; keepalives come every 200 ms). */
    private const SILENCE = 30.0;

    public function __construct(private string $runtimeDir)
    {
    }

    /** The runtime root `ba` uses: BAKU_RUNTIME_DIR, else ~/.baku. */
    public static function defaultRuntime(): string
    {
        return getenv('BAKU_RUNTIME_DIR') ?: rtrim((string) (getenv('HOME') ?: sys_get_temp_dir()), '/').'/.baku';
    }

    public function runtimeDir(): string
    {
        return $this->runtimeDir;
    }

    /** Whether the session is running with a socket now (a parked or stopped one isn't). */
    public function available(string $session): bool
    {
        try {
            $info = $this->info($session);
        } catch (BakuUnreachable) {
            return false;
        }

        return file_exists($info['socket_path']);
    }

    /**
     * One command, answered as `ba --session S CMD --json` would print it: the daemon's `result` object.
     *
     * @throws BakuUnreachable when the session has no socket to connect to (nothing was sent)
     * @throws BakuError       for a refused or failed command, a check that failed, a dropped connection or a timeout
     */
    public function call(string $session, string $command, array $params = [], float $timeout = 600, bool $failedCheckThrows = true): array
    {
        $s = $this->connect($session, $command, $params);
        try {
            $deadline = microtime(true) + $timeout;
            while (true) {
                $f = $this->frame($s, $command, $deadline);
                if (!\array_key_exists('ok', $f)) {
                    if (isset($f['error'])) {
                        throw self::observerError($command, $f['error']);
                    }
                    continue; // keepalive, idle or a progress event
                }
                if (true !== $f['ok']) {
                    $e = \is_array($f['error'] ?? null) ? $f['error'] : [];

                    throw new BakuError($command, (string) ($e['code'] ?? 'FAILED'), (string) ($e['message'] ?? 'failed'), $e['fix_hint'] ?? null);
                }
                $result = $f['result'] ?? null;
                if (!\is_array($result)) {
                    throw new BakuError($command, 'NO_JSON', 'the daemon returned '.get_debug_type($result).', not an object');
                }
                if ($failedCheckThrows && false === ($result['ok'] ?? null)) { // a check that ran and failed, such as scene.validate
                    $e = \is_array($result['error'] ?? null) ? $result['error'] : [];

                    throw new BakuError($command, (string) ($e['code'] ?? 'CHECK_FAILED'), (string) ($e['message'] ?? 'check failed'), $e['fix_hint'] ?? null);
                }

                return $result;
            }
        } finally {
            fclose($s);
        }
    }

    /**
     * session.watch: the full scene first, then one patch per change, in order, for as long as the caller iterates.
     * Each item is [header, meshes]: the `baku.scene-delta/1` JSON and the raw mesh buffers it announced, by hash
     * (positions, normals, triangle indices, edge masks; see SESSION-WATCH.md). A mesh is sent once per watch.
     * Breaking out of the loop closes the stream.
     *
     * @return \Generator<int, array{array, array<string,string>}>
     */
    public function watch(string $session, int $intervalMs = 100, bool $once = false): \Generator
    {
        $s = $this->connect($session, 'session.watch', ['interval_ms' => $intervalMs, 'once' => $once]);
        try {
            while (true) {
                $h = $this->observed($s, 'session.watch', null);
                if (null === $h) {
                    return;
                }
                $meshes = [];
                foreach ($h['meshes'] ?? [] as $m) {
                    $meshes[$m['mesh_hash']] = $this->exact($s, (int) $m['bytes'], 'session.watch', null);
                }
                yield [$h, $meshes];
                if ($once) {
                    return;
                }
            }
        } finally {
            fclose($s);
        }
    }

    /**
     * A request DTO (survos/baku-contracts) sent as its #[Command]: render.frame and other ordinary commands.
     * Validate it first with symfony/validator if it came from outside.
     */
    public function send(string $session, object $request, float $timeout = 600): array
    {
        return $this->call($session, Hydrator::command($request), Hydrator::toWire($request), $timeout);
    }

    /**
     * session.watch as typed frames: [SceneDelta, raw meshes by hash].
     *
     * @return \Generator<int, array{SceneDelta, array<string,string>}>
     */
    public function deltas(string $session, WatchRequest $request = new WatchRequest()): \Generator
    {
        foreach ($this->watch($session, $request->intervalMs, $request->once) as [$h, $meshes]) {
            yield [SceneDelta::fromArray($h), $meshes];
        }
    }

    /** @return array{array, array<string,string>} the scene as one watch frame would give it */
    public function snapshot(string $session): array
    {
        foreach ($this->watch($session, once: true) as $frame) {
            return $frame;
        }

        throw new BakuError('scene.snapshot', 'NO_REPLY', 'the session closed the stream before the snapshot');
    }

    /** scene.set_frame: evaluates the scene at $frame and wakes every watcher. Returns the frame it reports. */
    public function setFrame(string $session, int $frame): int
    {
        $s = $this->connect($session, 'scene.set_frame', ['frame' => $frame]);
        try {
            return (int) ($this->observed($s, 'scene.set_frame', microtime(true) + 60)['frame'] ?? $frame);
        } finally {
            fclose($s);
        }
    }

    /**
     * scene.playback_pack: per-frame world matrices, visibility, lenses and bone palettes for frames $start-$end
     * (at most 4,096, inside the scene). Returns [header, binary]: `offsets` in the header index into binary.
     *
     * @return array{array, string}
     */
    public function playbackPack(string $session, int $start, int $end, bool $skin = false, float $timeout = 120): array
    {
        $s = $this->connect($session, 'scene.playback_pack', ['frame_start' => $start, 'frame_end' => $end, 'include_skin' => $skin]);
        try {
            $deadline = microtime(true) + $timeout;
            $h = $this->observed($s, 'scene.playback_pack', $deadline)
                ?? throw new BakuError('scene.playback_pack', 'NO_REPLY', 'the session closed the stream');

            return [$h, $this->exact($s, (int) $h['binary_bytes'], 'scene.playback_pack', $deadline)];
        } finally {
            fclose($s);
        }
    }

    /** @return array{socket_path: string, token: string, protocol: int} */
    private function info(string $session): array
    {
        if (!SessionId::isValid($session)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a Baku session name (1-64 of [A-Za-z0-9._-]).', $session));
        }
        $file = "$this->runtimeDir/sessions/$session.json";
        $raw = is_file($file) ? @file_get_contents($file) : false;
        $info = false === $raw ? null : json_decode($raw, true);
        if (!\is_array($info) || !\is_string($info['socket_path'] ?? null) || !\is_string($info['token'] ?? null)) {
            throw new BakuUnreachable($session, 'no running session file');
        }

        return $info + ['protocol' => self::PROTOCOL];
    }

    /** @return resource */
    private function connect(string $session, string $command, array $params)
    {
        $info = $this->info($session);
        if (self::PROTOCOL !== (int) $info['protocol']) {
            throw new BakuUnreachable($session, "the session speaks protocol {$info['protocol']}, this client ".self::PROTOCOL);
        }
        $s = @stream_socket_client('unix://'.$info['socket_path'], $no, $why, 5);
        if (false === $s) {
            throw new BakuUnreachable($session, "can't connect: $why");
        }
        stream_set_timeout($s, 1);
        $body = json_encode(['protocol' => self::PROTOCOL, 'cmd' => $command, 'params' => (object) $params, 'token' => $info['token']],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
        $frame = pack('N', \strlen($body)).$body;
        for ($sent = 0; $sent < \strlen($frame); $sent += $n) {
            $n = @fwrite($s, substr($frame, $sent));
            if (false === $n || 0 === $n) {
                fclose($s);

                throw new BakuUnreachable($session, "the socket closed before $command was sent");
            }
        }

        return $s;
    }

    /** The next observer reply, skipping idle heartbeats; null on a clean end of stream. */
    private function observed($s, string $command, ?float $deadline): ?array
    {
        while (true) {
            $f = $this->frame($s, $command, $deadline, eofOk: true);
            if (null === $f) {
                return null;
            }
            if (isset($f['idle']) || isset($f['keepalive'])) {
                continue;
            }
            if (isset($f['error'])) {
                throw self::observerError($command, $f['error']);
            }

            return $f;
        }
    }

    /** @return ($eofOk is true ? array|null : array) */
    private function frame($s, string $command, ?float $deadline, bool $eofOk = false): ?array
    {
        $head = $this->exact($s, 4, $command, $deadline, $eofOk);
        if (null === $head) {
            return null;
        }
        $f = json_decode($this->exact($s, unpack('N', $head)[1], $command, $deadline), true);
        if (!\is_array($f)) {
            throw new BakuError($command, 'NO_JSON', 'the session sent a frame that is not a JSON object');
        }

        return $f;
    }

    /** @return ($eofOk is true ? string|null : string) */
    private function exact($s, int $n, string $command, ?float $deadline, bool $eofOk = false): ?string
    {
        $buf = '';
        $heard = microtime(true);
        while (\strlen($buf) < $n) {
            // Checked on every pass, not only when a read comes back empty: a busy session sends a keepalive every
            // 200 ms, so a reader that waits for silence before looking at the clock never times out.
            if (null !== $deadline && microtime(true) > $deadline) {
                throw new BakuError($command, 'TIMEOUT', 'no answer in time; the session may still be working on it');
            }
            $chunk = fread($s, min(1 << 20, $n - \strlen($buf)));
            if (false !== $chunk && '' !== $chunk) {
                $buf .= $chunk;
                $heard = microtime(true);
                continue;
            }
            if (feof($s)) {
                if ($eofOk && '' === $buf) {
                    return null;
                }

                throw new BakuError($command, 'NO_REPLY', 'the session closed the connection mid-reply; a command that changes the scene may or may not have run');
            }
            if (microtime(true) - $heard > self::SILENCE) {
                throw new BakuError($command, 'NO_REPLY', sprintf('the session went silent for %d s', self::SILENCE));
            }
        }

        return $buf;
    }

    private static function observerError(string $command, mixed $error): BakuError
    {
        return \is_array($error)
            ? new BakuError($command, (string) ($error['code'] ?? 'FAILED'), (string) ($error['message'] ?? 'failed'), $error['fix_hint'] ?? null)
            : new BakuError($command, 'FAILED', (string) $error);
    }
}
