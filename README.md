# survos/baku

A PHP client for [Baku](https://github.com/anomalyco/baku), the warm headless Blender. It talks to a running
session over the session's own Unix socket (about 0.03 ms a call, against 7 ms for running `ba`), follows the
evaluated scene as it changes, and falls back to the `ba` CLI for sessions that are parked or not yet open.

No framework needed. For Symfony, install `survos/baku-bundle`. The objects on the wire are DTOs in
`survos/baku-contracts`.

```php
use Survos\Baku\Baku;
use Survos\BakuContracts\Request\ProgramRunRequest;
use Survos\BakuContracts\Request\RenderFrameRequest;

$baku = new Baku(home: getenv('BAKU_HOME') ?: null);     // or null for `ba` on PATH and ~/.baku
$baku->call('s1', 'session.open', ['path' => '/abs/scene.blend']);   // lifecycle goes through `ba`
$info = $baku->call('s1', 'session.info');                          // the socket, when the session runs

$r = $baku->socket()->send('s1', new RenderFrameRequest(frame: 24, camera: 'purse', preset: 'workbench', path: '/abs/out/purse-24.png'));

// The scene as it changes: a snapshot, then a delta per edit or seek.
foreach ($baku->socket()->deltas('s1') as [$delta, $meshes]) {
    printf("r%d frame %d, %d objects changed\n", $delta->revision, $delta->frame, count($delta->objects));
}
```

## Changing the scene: JavaScript on 0.7.5, Blood on dev

The live scene changes through one command per Baku version, over the same socket. `session.save` writes it to a
`.blend` (`copy: true` keeps the open file current).

```php
// Baku 0.7.5: JavaScript (Psychoscript) with bpy's D and C.
$baku->script('s1', 'D.objects["Ball"].location.z = 2');

// Baku dev: a Blood program, compiled by the session and cached by source hash. Arguments reach it through
// baku.arg_f32 / arg_str / arg_u32 / arg_i32 / arg_bool, so changing them doesn't recompile.
$src = <<<'BLOOD'
pub fn run(s: baku.Scene) needs { baku.Baku } fails { baku.BaError } {
    let _ = s.sphere("Probe", 0.3, 32)?.at(baku.arg_f32("x", 0.0), 0.0, 2.0)?
}
BLOOD;
$r = $baku->program('s1', $src, ['x' => 1.5]);       // ProgramResult: ok, cacheHit, compileMs, execMs, stdout, previews
$baku->program('s1', new ProgramRunRequest(path: '/abs/scene.blood', render: '/abs/out/check.png'));
```

Each version refuses the other's command with `UNKNOWN_COMMAND`. A Blood compile error is a `BakuError` with code
`SCRIPT_ERROR` and the line and column. On Tumble (dev build febb7509) the first compile took 1.6 s and a cached run
about 250 ms over the socket, 0.5 ms of it the program itself.

| Class | What |
|---|---|
| `Baku` | Any command. Running sessions go to the socket, the rest (and `session.open`, `reset`, `shutdown`) to `ba`. `check()` runs `scene.validate` and `scene.lint` without throwing on failed checks. `renderFrame()` / `renderFrames()` insist on absolute paths. `script()` runs JavaScript (0.7.5), `program()` Blood (dev). `inventory()` lists what the open scene holds, in the same shape `survos/blend` reads from a file. |
| `BakuSocket` | The socket itself: `call()`, `send(dto)`, `watch()` / `deltas()`, `snapshot()`, `setFrame()`, `playbackPack()`. Never puts the token in a message. |
| `SceneState` | Applies a snapshot and its deltas, and says what was added, changed and removed. |
| `BakuError`, `BakuUnreachable` | A command that failed (code, message, fix hint); a session with no socket right now. |

See [docs/protocol.md](docs/protocol.md) for the wire, the binary protocols and measurements.

Tests run without Baku: a stand-in session server (`tests/Fixtures/fake_baku_session.php`) answers on a real socket.
