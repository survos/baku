<?php

declare(strict_types=1);

namespace Survos\Baku\Tests;

use PHPUnit\Framework\TestCase;
use Survos\Baku\Baku;
use Survos\Baku\BakuError;
use Survos\Baku\BakuSocket;

final class BakuTest extends TestCase
{
    public function testCommandAndEnvFromHome(): void
    {
        $baku = new Baku('/opt/baku', '/tmp', fn () => [0, '{}', '']);
        self::assertSame(['/opt/baku/bin/ba', '--session', 'stills-ab', 'render.frame', '--json',
            '{"frame":4,"camera":"cam TWO:MS:ANN,LIZ:","path":"/x/02a.jpg","seconds":0.0}'],
            $baku->command('stills-ab', 'render.frame', ['frame' => 4, 'camera' => 'cam TWO:MS:ANN,LIZ:', 'path' => '/x/02a.jpg', 'seconds' => 0.0]));
        self::assertSame(['/opt/baku/bin/ba', '--session', 's', 'session.info'], $baku->command('s', 'session.info'));
        self::assertSame('/opt/baku/runtime', $baku->env()['BAKU_RUNTIME_DIR']);
        self::assertSame('/opt/baku/cache/shaders', $baku->env()['BAKU_CACHE_DIR']);

        $plain = new Baku('', '/tmp', fn () => [0, '{}', '']);
        self::assertSame('ba', $plain->command('s', 'session.ping')[0]);
        self::assertSame([], $plain->env());
    }

    public function testSessionIdFitsBakuRules(): void
    {
        self::assertSame('stills-75a5ac14851dbba38fdba981', Baku::sessionId('stills', substr(str_repeat('75a5ac14851dbba38fdba981', 3), 0, 24)));
        $long = Baku::sessionId('stills', str_repeat('a', 80).' x/y');
        self::assertSame(64, strlen($long));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', Baku::sessionId('stills', 'scene 02/b'));
    }

    public function testRenderFrameDecodesResultAndSendsAttachNone(): void
    {
        $sent = null;
        $baku = new Baku('/opt/baku', '/tmp', function (array $cmd, array $env, float $timeout) use (&$sent) {
            $sent = json_decode(end($cmd), true);

            return [0, '{"path":"/x/02a.jpg","frame":4,"width":960,"height":540,"bytes":1234,"render_ms":120.5,"stats":{}}'."\n", ''];
        });
        $r = $baku->renderFrame('s', ['frame' => 4, 'path' => '/x/02a.jpg']);
        self::assertSame('/x/02a.jpg', $r['path']);
        self::assertSame(960, $r['width']);
        self::assertSame('none', $sent['attach']);
    }

    public function testProgramSendsBloodWithArgsAndDecodesTheResult(): void
    {
        $sent = null;
        $cmd = null;
        $baku = new Baku('/opt/baku', '/tmp', function (array $c) use (&$sent, &$cmd) {
            $cmd = $c;
            $sent = json_decode(end($c), true);

            return [0, '{"ok":true,"backend":"direct-engine","cache_hit":true,"compile_ms":0.05,"dlopen_exec_ms":0.5,"previews":["/x/a.png"],"stdout":"hi"}'."\n", ''];
        });
        $r = $baku->program('s', 'pub fn run(s: baku.Scene) {}', ['x' => 1.5, 'loop' => true]);
        self::assertContains('program.run', $cmd);
        self::assertSame('pub fn run(s: baku.Scene) {}', $sent['code']);
        self::assertSame(['x=1.5', 'loop=true'], $sent['args']);
        self::assertArrayNotHasKey('path', $sent);
        self::assertTrue($r->ok);
        self::assertTrue($r->cacheHit);
        self::assertSame(0.5, $r->execMs);
        self::assertSame(['/x/a.png'], $r->previews);
        self::assertSame('hi', $r->stdout);
    }

    public function testInventoryMapsASessionIntoTheContracts(): void
    {
        $raw = ['source' => '/w/stage.blend', 'datablocks' => [
            ['id_type' => 'OBJECT', 'name' => 'Crate', 'library' => 'props.blend', 'users' => 1],
            ['id_type' => 'MESH', 'name' => 'Crate', 'library' => 'props.blend', 'users' => 1],
            ['id_type' => 'CAMERA', 'name' => 'Front', 'library' => null, 'users' => 2],
            ['id_type' => 'SCREEN', 'name' => 'Layout', 'library' => null, 'users' => 1],
        ], 'libraries' => [['name' => 'props.blend', 'path' => '//props.blend']],
            'images' => [['name' => 'Poster', 'path' => '//textures/poster.png', 'source' => 'FILE', 'packed' => false, 'library' => null]],
            'collections' => [['name' => 'Props', 'objects' => ['Crate'], 'children' => [], 'library' => 'props.blend']],
            'objects' => [['name' => 'Crate', 'type' => 'MESH', 'data' => ['MESH', 'Crate'], 'parent' => null, 'location' => [1, -0.0, 0.5],
                'rotation' => [0, 0, 0], 'scale' => [2, 2, 2], 'materials' => ['Wood'], 'library' => 'props.blend']],
            'scenes' => [['name' => 'Scene', 'frame_start' => 1, 'frame_end' => 48, 'fps' => 30, 'camera' => 'Front',
                'collection' => ['name' => 'Scene', 'objects' => ['Front'], 'children' => ['Props'], 'library' => null]]],
        ];
        $baku = new Baku('/opt/baku', '/tmp', function (array $c) use ($raw) {
            return \in_array('session.info', $c, true)
                ? [0, '{"blender_version":"5.3.0"}', '']
                : [0, json_encode(['result' => $raw]), ''];
        });
        $inv = $baku->inventory('s');
        self::assertSame('5.3', $inv->blenderVersion);
        self::assertSame(['Camera' => 1, 'Mesh' => 1, 'Object' => 1], $inv->counts);
        self::assertSame(['ME:Crate', 'OB:Crate'], $inv->libraries[0]->linked);
        self::assertFalse($inv->libraries[0]->found);
        self::assertSame('ME:Crate', $inv->objects[0]->data);
        self::assertSame([1.0, 0.0, 0.5], $inv->objects[0]->location);
        self::assertSame(2, $inv->datablocks[2]->users);
        self::assertSame('Front', $inv->scenes[0]->camera);
        self::assertSame(['Props'], $inv->scenes[0]->collection?->children);
        self::assertTrue($inv->images[0]->isMissing());
    }

    public function testProgramRefusesTwoSources(): void
    {
        $baku = new Baku('/opt/baku', '/tmp', fn () => self::fail('nothing should be sent'));
        $this->expectException(\InvalidArgumentException::class);
        $baku->program('s', new \Survos\BakuContracts\Request\ProgramRunRequest(code: 'x', path: '/a.blood'));
    }

    public function testFramesRenderInOneScriptWithQualitySetOnce(): void
    {
        $cmd = null;
        $baku = new Baku(null, '/tmp', function (array $c) use (&$cmd) {
            $cmd = $c;

            return [0, '{"result":[{"path":"/x/a.jpg","frame":4},{"path":"/x/b.jpg","frame":98}],"summary":{}}', ''];
        });
        $r = $baku->renderFrames('s', [['frame' => 4, 'path' => '/x/a.jpg'], ['frame' => 98, 'path' => '/x/b.jpg', 'attach' => 'small']], 60);
        self::assertSame(['/x/a.jpg', '/x/b.jpg'], array_column($r, 'path'));
        self::assertSame('script.run', $cmd[3]);
        $sent = json_decode($cmd[5], true);
        self::assertSame(60, $sent['params']['quality']);
        self::assertSame([['frame' => 4, 'path' => '/x/a.jpg', 'attach' => 'none'], ['frame' => 98, 'path' => '/x/b.jpg', 'attach' => 'small']], $sent['params']['frames']);
        self::assertStringContainsString('i.quality = was', $sent['code']);

        $baku->renderFrame('s', ['frame' => 4, 'path' => '/x/a.jpg', 'quality' => 70]);   // one frame with quality: the same script
        self::assertSame('script.run', $cmd[3]);
        self::assertSame(70, json_decode($cmd[5], true)['params']['quality']);
        $baku->renderFrames('s', [['frame' => 4, 'path' => '/x/a.jpg']]);
        self::assertNull(json_decode($cmd[5], true)['params']['quality']);
    }

    public function testQualityOutOfRangeAndRelativeFramePathsAreRefused(): void
    {
        $baku = new Baku(null, '/tmp', fn () => [0, '{}', '']);
        foreach ([fn () => $baku->renderFrames('s', [['path' => '/x/a.jpg']], 0), fn () => $baku->renderFrames('s', [['path' => 'a.jpg']])] as $bad) {
            try {
                $bad();
                self::fail('expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRelativeRenderPathIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Baku('/opt/baku', '/tmp', fn () => [0, '{}', '']))->renderFrame('s', ['path' => 'stills/02a.jpg']);
    }

    public function testScriptReturnsItsResult(): void
    {
        $baku = new Baku(null, '/tmp', fn () => [0, '{"result":[{"shot":"02a","frame":4}],"summary":{"elapsed_ms":3}}', '']);
        self::assertSame([['shot' => '02a', 'frame' => 4]], $baku->script('s', 'return 1'));
    }

    public function testScriptReadsAResultOverTheInlineLimitFromItsFile(): void
    {
        // Over Baku's inline limit, script.run leaves `result` null and names a JSON file instead.
        $file = tempnam(sys_get_temp_dir(), 'baku-result-');
        file_put_contents($file, '{"entities":[{"id":"char:ANN","objects":50}]}');
        $answer = json_encode(['result' => null, 'result_file' => $file, 'summary' => ['elapsed_ms' => 9]]);
        try {
            $baku = new Baku(null, '/tmp', fn () => [0, $answer, '']);
            self::assertSame(['entities' => [['id' => 'char:ANN', 'objects' => 50]]], $baku->script('s', 'return big'));
            self::assertSame(['entities' => [['id' => 'char:ANN', 'objects' => 50]]], $baku->run('s', '/abs/p.js', '/abs', []));
        } finally {
            unlink($file);
        }
    }

    public function testFramesOverTheInlineLimitComeBackFromTheFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'baku-result-');
        file_put_contents($file, '[{"path":"/abs/0001.jpg","render_ms":120}]');
        try {
            $baku = new Baku(null, '/tmp', fn () => [0, json_encode(['result' => null, 'result_file' => $file]), '']);
            self::assertSame([['path' => '/abs/0001.jpg', 'render_ms' => 120]], $baku->renderFrames('s', [['frame' => 1, 'path' => '/abs/0001.jpg']], 70));
        } finally {
            unlink($file);
        }
    }

    public function testAnUnreadableResultFileIsAnError(): void
    {
        $baku = new Baku(null, '/tmp', fn () => [0, '{"result":null,"result_file":"/nonexistent/baku-result.json"}', '']);
        $this->expectException(BakuError::class);
        $this->expectExceptionMessage('/nonexistent/baku-result.json');
        $baku->script('s', 'return big');
    }

    public function testErrorEnvelopeBecomesBakuError(): void
    {
        $baku = new Baku(null, '/tmp', fn () => [2, '{"error":{"code":"UNKNOWN_COMMAND","message":"Unknown command \'session.nonsense\'","fix_hint":"Did you mean: session.info","retryable":false},"ok":false}', '']);
        try {
            $baku->call('s', 'session.nonsense');
            self::fail('expected BakuError');
        } catch (BakuError $e) {
            self::assertSame('UNKNOWN_COMMAND', $e->bakuCode);
            self::assertSame('Did you mean: session.info', $e->fixHint);
            self::assertSame(2, $e->getCode());
        }
    }

    public function testBaErrorsOnStderrKeepTheirCode(): void
    {
        $baku = new Baku(null, '/tmp', fn () => [2, '', '{"error":{"code":"PARSE_ERROR","message":"unknown argument","fix_hint":"Usage: ba session.list","retryable":false},"ok":false}']);
        try {
            $baku->call('s', 'session.list');
            self::fail('expected BakuError');
        } catch (BakuError $e) {
            self::assertSame('PARSE_ERROR', $e->bakuCode);
        }
    }

    public function testSessionsListTakesNoParameters(): void
    {
        $baku = new Baku(null, '/tmp', function (array $cmd) use (&$sent) {
            $sent = $cmd;

            return [0, '{"entries":[{"session":"a","state":"parked"},{"session":"b","state":"running","pid":7}],"sessions":["a","b"]}', ''];
        });
        $rows = $baku->sessions();
        self::assertSame(['ba', 'session.list'], $sent);
        self::assertSame(['a', 'b'], array_map(fn ($r) => $r->session, $rows));
        self::assertTrue($rows[1]->isRunning());
        self::assertFalse($rows[1]->socket); // an injected runner means no socket
    }

    public function testUseSocketFalseIgnoresAHandedInSocket(): void
    {
        $socket = new BakuSocket(sys_get_temp_dir());
        self::assertNull((new Baku(null, '/tmp', fn () => [0, '{}', ''], false, $socket))->socket());
        self::assertSame($socket, (new Baku(null, '/tmp', fn () => [0, '{}', ''], true, $socket))->socket());
    }

    public function testNonJsonOutputIsAnError(): void
    {
        $this->expectException(BakuError::class);
        $this->expectExceptionMessage('NO_JSON');
        (new Baku(null, '/tmp', fn () => [127, '', 'ba: command not found']))->call('s', 'session.ping');
    }

    public function testHoldOpensOnceUntilTheFileChanges(): void
    {
        $dir = sys_get_temp_dir().'/baku-test-'.getmypid();
        @mkdir($dir);
        $blend = "$dir/scene.blend";
        file_put_contents($blend, 'one');
        $blend = realpath($blend);
        $open = null;
        $calls = [];
        $baku = new Baku(null, '/tmp', function (array $cmd) use (&$calls, &$open) {
            $calls[] = $cmd[3];
            if ('session.open' === $cmd[3]) {
                $open = json_decode($cmd[5], true)['path'];
            }

            return [0, json_encode('session.info' === $cmd[3] ? ['filepath' => $open ?? ''] : ['path' => $open]), ''];
        });
        try {
            self::assertTrue($baku->hold('s', $blend));
            self::assertFalse($baku->hold('s', $blend));   // warm: same file, unchanged
            file_put_contents($blend, 'two, a new bake');
            clearstatcache();
            self::assertTrue($baku->hold('s', $blend));
            self::assertSame(['session.info', 'session.open', 'session.info', 'session.info', 'session.open'], $calls);
        } finally {
            @unlink($blend);
            @unlink("$blend.baku");
            @rmdir($dir);
        }
    }

    public function testHoldStartsASessionThatIsNotRunning(): void
    {
        $dir = sys_get_temp_dir().'/baku-test-new-'.getmypid();
        @mkdir($dir);
        $blend = "$dir/scene.blend";
        file_put_contents($blend, 'one');
        $blend = realpath($blend);
        $calls = [];
        $baku = new Baku(null, '/tmp', function (array $cmd) use (&$calls, $blend) {
            $calls[] = $cmd[3];
            if ('session.info' === $cmd[3]) { // Baku dev: read-only queries never start a daemon
                return [1, '', json_encode(['ok' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => "session 's' is not running"]])];
            }

            return [0, json_encode(['path' => $blend]), ''];
        });
        try {
            self::assertTrue($baku->hold('s', $blend));
            self::assertSame(['session.info', 'session.open'], $calls);
        } finally {
            @unlink($blend);
            @unlink("$blend.baku");
            @rmdir($dir);
        }
    }
}
