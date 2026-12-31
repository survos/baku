# survos/baku

A PHP client for [Baku](https://github.com/anomalyco/baku), the warm headless Blender. It talks to a running
session over the session's own Unix socket (about 0.03 ms a call, against 7 ms for running `ba`), follows the
evaluated scene as it changes, and falls back to the `ba` CLI for sessions that are parked or not yet open.

No framework needed. For Symfony, install `survos/baku-bundle`. The objects on the wire are DTOs in
`survos/baku-contracts`.

```php
use Survos\Baku\Baku;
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

| Class | What |
|---|---|
| `Baku` | Any command. Running sessions go to the socket, the rest (and `session.open`, `reset`, `shutdown`) to `ba`. `check()` runs `scene.validate` and `scene.lint` without throwing on failed checks. `renderFrame()` / `renderFrames()` insist on absolute paths. |
| `BakuSocket` | The socket itself: `call()`, `send(dto)`, `watch()` / `deltas()`, `snapshot()`, `setFrame()`, `playbackPack()`. Never puts the token in a message. |
| `SceneState` | Applies a snapshot and its deltas, and says what was added, changed and removed. |
| `BakuError`, `BakuUnreachable` | A command that failed (code, message, fix hint); a session with no socket right now. |

See [docs/protocol.md](docs/protocol.md) for the wire, the binary protocols and measurements.

Tests run without Baku: a stand-in session server (`tests/Fixtures/fake_baku_session.php`) answers on a real socket.
