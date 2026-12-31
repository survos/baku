<?php

declare(strict_types=1);

namespace Survos\Baku\Tests;

use PHPUnit\Framework\TestCase;
use Survos\Baku\Baku;
use Survos\Baku\BakuError;
use Survos\Baku\BakuSocket;
use Survos\Baku\BakuUnreachable;

/** BakuSocket against a scripted stand-in socket (Fixtures/fake_baku_session.php), plus Baku's routing. */
final class BakuSocketTest extends TestCase
{
    private string $root;
    /** @var resource|null */
    private $server;
    private array $pipes = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/bks-'.bin2hex(random_bytes(4)); // short: Unix socket paths max out near 104 bytes
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->server)) {
            proc_terminate($this->server);
        }
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function testCallReturnsTheResultSkippingKeepalivesAndSendsTokenAndProtocol(): void
    {
        $this->serve([[['json' => ['keepalive' => true]], ['json' => ['stage' => 'progress']],
            ['json' => ['ok' => true, 'ms' => 0.3, 'result' => ['frame' => 4, 'path' => '/x/a.jpg']]]]]);
        $r = (new BakuSocket($this->root))->call('s1', 'render.frame', ['frame' => 4, 'path' => '/x/a.jpg', 'seconds' => 0.0]);

        self::assertSame(['frame' => 4, 'path' => '/x/a.jpg'], $r);
        $req = $this->requests()[0];
        self::assertSame(6, $req['protocol']);
        self::assertSame('render.frame', $req['cmd']);
        self::assertSame('fake-token-0123456789abcdef0123', $req['token']);
        self::assertSame(['frame' => 4, 'path' => '/x/a.jpg', 'seconds' => 0.0], $req['params']);
    }

    public function testErrorEnvelopeAndFailedCheckBecomeBakuErrorsWithoutTheToken(): void
    {
        $this->serve([
            [['json' => ['ok' => false, 'ms' => 0.1, 'error' => ['code' => 'VALIDATION_ERROR', 'message' => 'bad frame', 'fix_hint' => 'use an int']]]],
            [['json' => ['ok' => true, 'ms' => 0.1, 'result' => ['ok' => false, 'error' => ['code' => 'SCENE_INVALID', 'message' => '2 errors']]]]],
            [['json' => ['error' => 'unknown field `frame`, expected `session`']]],
        ]);
        $socket = new BakuSocket($this->root);
        foreach ([['render.frame', 'VALIDATION_ERROR', 'use an int'], ['scene.validate', 'SCENE_INVALID', null], ['ext.list', 'FAILED', null]] as [$cmd, $code, $hint]) {
            try {
                $socket->call('s1', $cmd, ['frame' => 1]);
                self::fail("$cmd should fail");
            } catch (BakuError $e) {
                self::assertSame($code, $e->bakuCode);
                self::assertSame($hint, $e->fixHint);
                self::assertStringNotContainsString('fake-token', $e->getMessage());
            }
        }
    }

    public function testADroppedConnectionIsNoReplyAndAMissingSessionIsUnreachable(): void
    {
        $this->serve([[['json' => ['keepalive' => true]], 'close']]);
        $socket = new BakuSocket($this->root);
        try {
            $socket->call('s1', 'script.run', ['code' => 'return 1;']);
            self::fail('should fail');
        } catch (BakuError $e) {
            self::assertSame('NO_REPLY', $e->bakuCode);
        }

        $this->expectException(BakuUnreachable::class);
        $socket->call('parked', 'session.info');
    }

    public function testTimeoutWhileTheSessionKeepsWorking(): void
    {
        $this->serve([[['json' => ['keepalive' => true]], ['sleep' => 3]]]);
        $this->expectException(BakuError::class);
        $this->expectExceptionMessageMatches('/TIMEOUT/');
        (new BakuSocket($this->root))->call('s1', 'render.frame', [], 1.5);
    }

    public function testTimeoutFiresWhileKeepalivesKeepArriving(): void
    {
        // A busy session sends a keepalive every 200 ms for as long as it works: the limit counts from the call's
        // start, not from the last frame heard.
        $this->serve([array_merge(...array_fill(0, 20, [['json' => ['keepalive' => true]], ['sleep' => 0.2]]))]);
        $t = microtime(true);
        try {
            (new BakuSocket($this->root))->call('s1', 'scene.lint', [], 1.0);
            self::fail('expected a timeout');
        } catch (BakuError $e) {
            self::assertStringContainsString('TIMEOUT', $e->getMessage());
        }
        self::assertLessThan(2.0, microtime(true) - $t);
    }

    public function testWatchYieldsTheSnapshotWithItsMeshesThenDeltas(): void
    {
        $mesh = pack('VV', 3, 1).str_repeat("\0", 36 + 36 + 12 + 1);
        $hash = hash('sha256', $mesh);
        $this->serve([[
            ['json' => ['schema' => 'baku.scene-delta/1', 'revision' => 1, 'frame' => 1, 'objects' => [['name' => 'A']], 'removed' => [],
                'meshes' => [['mesh_hash' => $hash, 'bytes' => \strlen($mesh)]]]],
            ['raw' => base64_encode($mesh)],
            ['json' => ['idle' => true]],
            ['json' => ['revision' => 2, 'frame' => 30, 'objects' => [['name' => 'A', 'matrix_world' => []]], 'meshes' => []]],
        ]]);
        $frames = [];
        foreach ((new BakuSocket($this->root))->watch('s1', 40) as [$h, $meshes]) {
            $frames[] = [$h['revision'], $h['frame'], $meshes];
            if (2 === \count($frames)) {
                break;
            }
        }

        self::assertSame([[1, 1, [$hash => $mesh]], [2, 30, []]], $frames);
        self::assertSame(['interval_ms' => 40, 'once' => false], $this->requests()[0]['params']);
    }

    public function testPlaybackPackReadsItsBinaryAndSetFrameItsReceipt(): void
    {
        $this->serve([
            [['json' => ['schema' => 'baku.playback-pack/1', 'frame_count' => 2, 'binary_bytes' => 8]], ['raw' => base64_encode('ABCDEFGH')]],
            [['json' => ['frame' => 24]]],
        ]);
        $socket = new BakuSocket($this->root);
        [$h, $bin] = $socket->playbackPack('s1', 1, 2);
        self::assertSame(2, $h['frame_count']);
        self::assertSame('ABCDEFGH', $bin);
        self::assertSame(24, $socket->setFrame('s1', 24));
        self::assertSame(['frame_start' => 1, 'frame_end' => 2, 'include_skin' => false], $this->requests()[0]['params']);
    }

    public function testBakuRoutesRunningSessionsToTheSocketAndTheRestToBa(): void
    {
        $this->serve([[['json' => ['ok' => true, 'ms' => 0.2, 'result' => ['session_id' => 's1', 'filepath' => '']]]]]);
        $ran = [];
        $baku = new Baku(null, '/tmp', function (array $cmd) use (&$ran) {
            $ran[] = $cmd[3];

            return [0, '{"via":"ba"}', ''];
        }, true, new BakuSocket($this->root));

        self::assertSame(['session_id' => 's1', 'filepath' => ''], $baku->call('s1', 'session.info'));
        self::assertSame(['via' => 'ba'], $baku->call('s1', 'session.open', ['path' => '/x.blend']));   // lifecycle
        self::assertSame(['via' => 'ba'], $baku->call('parked', 'session.info'));                      // no socket
        self::assertSame(['session.open', 'session.info'], $ran);

        $off = new Baku(null, '/tmp', fn () => [0, '{"via":"ba"}', '']);
        self::assertNull($off->socket());
    }

    /** Start the stand-in with one reply list per connection and wait until it listens. */
    private function serve(array $plan): void
    {
        file_put_contents("$this->root/plan.json", json_encode($plan));
        $this->server = proc_open([\PHP_BINARY, __DIR__.'/Fixtures/fake_baku_session.php', $this->root, 's1', "$this->root/plan.json"],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', "$this->root/server.log", 'a']], $this->pipes);
        stream_set_timeout($this->pipes[1], 10);
        self::assertSame("ready\n", fgets($this->pipes[1]), (string) @file_get_contents("$this->root/server.log"));
    }

    /** @return list<array> */
    private function requests(): array
    {
        return array_map(fn ($l) => json_decode($l, true), file("$this->root/requests.jsonl", \FILE_IGNORE_NEW_LINES) ?: []);
    }
}
