# Baku's session socket

What `BakuSocket` speaks, written down from Baku 0.7.5 and dev (`febb7509`, 2026-12-30). Upstream's own spec is
[SESSION-WATCH.md](https://github.com/anomalyco/baku/blob/dev/SESSION-WATCH.md); the remote-edit half is
[REMOTE-EDIT.md](https://github.com/anomalyco/baku/blob/dev/REMOTE-EDIT.md), and the binary wire is defined in
[crates/ba-ui-rpc/src/binary.rs](https://github.com/anomalyco/baku/blob/dev/crates/ba-ui-rpc/src/binary.rs).

## Finding a session

Every running session writes `<runtime>/sessions/<name>.json`:

```json
{"session_id": "s1", "socket_path": "/…/runtime/sockets/s1.sock", "token": "<32 chars>", "started_at": 1767100000.1, "log_file": "…", "protocol": 6}
```

The runtime is `$BAKU_RUNTIME_DIR`, else `~/.baku` (a self-contained install sets it to `<home>/runtime`). The
socket is mode 0600. **The token is a bearer credential for everything the session can do, `script.run`
included**: never log it, print it or send it to a browser. There is no port and no TCP listener.

A **parked** session (Baku's idle state) has no socket and no file. The first `ba --session NAME …` call resumes it
(about 1.4 s for an empty session); an observer never does. `Baku::call()` falls back to `ba` for that reason:
`BakuSocket` throws `BakuUnreachable` when there is no socket, and the call goes through the CLI, which wakes it.

Session names are 1–64 characters from `[A-Za-z0-9._-]`, starting with a letter or digit. `SessionId::isValid()`
checks one before any file is read.

## Frames

- **Frame:** a u32 big-endian length, then that many bytes of UTF-8 JSON (32 MiB cap). Watch and preview replies
  follow some frames with raw bytes, whose lengths the JSON gives.
- **Request:** `{"protocol":6,"cmd":"render.frame","params":{…},"token":"…","id":"optional"}`. Any other protocol
  number is refused before anything runs. Parameters are checked strictly: an unknown field is an error that names
  the expected ones.
- **Command reply:** `{"ok":true,"ms":0.27,"result":{…},"build":"<daemon commit>"}`, or `"ok":false` with
  `{"error":{"code","message","fix_hint","retryable","details"}}` (`ErrorBody`). A check that ran and failed, such
  as `scene.validate`, answers `"ok":false` with no `error`; `call(..., failedCheckThrows: false)` returns it.
- **Keepalive and progress:** while a command runs, the daemon writes `{"keepalive":true}` every 200 ms. Silence for
  30 s means the daemon is gone. Other frames without `ok` are progress events.
- **Observer replies** (`session.watch`, `scene.*`, `ext.*`) have no `ok`: a bare object, `{"idle":true}` heartbeats
  to skip, or a top-level `{"error":"…"}`, which ends the request. Close the socket to cancel.
- **Connections:** one request per connection is the safe assumption (the broker enforces it). Connecting costs
  about 0.03 ms, so `BakuSocket` opens one per call.

## What a session serves

| Command | Shape | DTO |
|---|---|---|
| any registered command (`ba describe` lists 55 on 0.7.5) | request and reply as above | `Request\RenderFrameRequest` → `RenderResult`, others as arrays |
| `session.watch` `{interval_ms 16–60000, once}` | a full snapshot (`baku.scene-delta/1`), then a delta per change, in revision order | `Request\WatchRequest` → `SceneDelta` |
| `scene.snapshot` | `session.watch` with `once: true` | `SceneDelta` |
| `scene.set_frame` `{frame}` | `{"frame":24}`; evaluates the scene and wakes every watcher | `Request\SetFrameRequest` |
| `scene.preview` `{samples 1–16}` | `{"png_bytes":N}`, then the PNG (640×360, active camera) | `Request\PreviewRequest` |
| `scene.playback_pack` `{frame_start, frame_end, include_skin}` | `baku.playback-pack/1`: a header with `binary_bytes` and `offsets`, then the binary | `Request\PlaybackPackRequest` → `PlaybackPack` |
| `ext.list`, `ext.panel`, `ext.invoke` | extension metadata, `baku.panel/1` UI trees, schema-checked operations | arrays |

`scene.preview` refuses scenes with a sequencer strip, compositor or Freestyle (anomalyco/baku#724).

### Snapshot and delta

The snapshot has `frame`, `frame_start`, `frame_end`, `fps`, `blend_path`, the active `camera`, all `cameras`, an
`outliner` (every object, its type, parent and collections) and `objects`: visible evaluated meshes, each with its
name, visibility, 16-float column-major world matrix (Blender coordinates, Z up, metres), `mesh_hash`, material RGBA
and polygon count. A delta carries only what changed: a moved object is its name and matrix, `removed` lists names.
Apply `removed` first, then merge by name. `SceneState` does this and reports what was added, changed and removed.

`meshes` lists `{mesh_hash, bytes}`, and that many raw bytes follow the frame, in order. Each mesh is keyed by the
BLAKE3 hash of its payload and sent once per connection. `Mesh::decode()` reads one:

```text
u32 V, u32 T (little endian)
f32[3V] positions, f32[3V] normals, u32[3T] triangle indices, u8[T] original-edge masks (bit i: edge i of the triangle)
```

### Playback pack

One request for a frame range (up to 4,096 frames) that returns everything a player needs to play it without another
call: per-frame world matrices `f32[F][O][16]`, visibility `u8[F][O]`, camera lenses `f32[F][C][2]`, bone palettes
`f32[F][B][16]`, and with skin, joints, weights and rest geometry. It is linear-blend skinning of the snapshot's
geometry, so shape keys, modifiers and simulations still need evaluated snapshots. `scene_revision` says when a
cached pack is stale.

## Versions, and the binary protocols

`PROTOCOL_VERSION` is 6 on both 0.7.5 and dev, and upstream bumps it only when the JSON wire changes. Shapes are
additive: new fields appear, and the DTOs ignore what they don't know. There is no written stability promise.

The session socket also accepts binary frames, detected by a `BKU1` preface:

- **BKU1** (`baku.bin-rpc/1`, little endian, `op:u8 flags:u8 reserved:u16 id:u32 body_bytes:u32 body`). On 0.7.5 it
  carries ten operations: session list, watch, snapshot, preview, set frame, playback pack, the three `ext.*` calls
  and lint. No `render.frame`, `script.run`, `scene.validate` or `session.info`. Dev adds session info, render
  frame, render sequence, program run, the remote-edit ops and farm watch. Between machines (QUIC) BKU1 is the only
  wire.
- **BKU2** (dev only, #476): a persistent, multiplexed protocol with lanes, credit flow control, shared memory over
  `SCM_RIGHTS`, topics (scene, animation timeline, progressive Cycles frames as QOI, farm watch, logs, extension
  state) and actor roles (animator, agent, system).

Scene changes: 0.7.5 runs JavaScript through `script.run`; dev drops `script.run` and runs Blood through
`program.run` (`code`, `path` or a trusted `plugin`, plus `args`, `inputs` and optional post-render previews). The
session compiles `code` and `path` itself, so `program.run` works over the JSON socket with no `ba` in between.
REMOTE-EDIT.md's edit operations are something else: they change a published project's cut (pick a take, flag a
retake, add a take, build), through the farm broker, not the 3D scene.

This library speaks JSON, because on 0.7.5 only JSON reaches every command. The DTOs in `survos/baku-contracts`
describe the objects, not the wire, so a binary transport can sit behind them later without changing callers.

## Measured (0.7.5, Apple silicon, 2026-12-30)

| Call | Socket | `ba` from PHP |
|---|---:|---:|
| `session.ping` | 0.03 ms | 7.3 ms |
| `session.info` | 0.35 ms | 6.0 ms (shell) |
| `script.run` `return 1 + 1;` | 1.5 ms | 10.2 ms |

On a 170-object puppet scene: snapshot 4.7 ms (103 KB plus 67 KB of meshes); a seek's delta arrives 2.0–2.7 ms
after `scene.set_frame`; a 120-frame playback pack takes 98 ms (1.28 MB).

## In a browser

A browser can't open a Unix socket and must never see the token. Relay instead: a PHP worker holds `session.watch`
and publishes each delta to a Mercure topic, and meshes and packs are served over HTTP keyed by their hash, so a
three.js viewer fetches each mesh once and applies deltas as they arrive.
