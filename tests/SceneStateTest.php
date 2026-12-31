<?php

declare(strict_types=1);

namespace Survos\Baku\Tests;

use PHPUnit\Framework\TestCase;
use Survos\Baku\SceneState;

final class SceneStateTest extends TestCase
{
    public function testSnapshotThenDeltasMergeByNameAndReportWhatChanged(): void
    {
        $s = new SceneState();
        $first = $s->apply(['revision' => 1, 'frame' => 1, 'frame_start' => 1, 'frame_end' => 48, 'fps' => 24.0,
            'camera' => ['name' => 'cam'], 'objects' => [['name' => 'A', 'mesh_hash' => 'h1', 'matrix_world' => array_fill(0, 16, 0.0)], ['name' => 'B']],
            'removed' => [], 'meshes' => [['mesh_hash' => 'h1', 'bytes' => 3]]], ['h1' => 'abc']);
        self::assertSame(['A', 'B'], $first['added']);

        $m = array_fill(0, 16, 0.0);
        $m[12] = 2.0;
        $next = $s->apply(['revision' => 2, 'frame' => 30, 'objects' => [['name' => 'A', 'matrix_world' => $m]], 'removed' => ['B']]);
        self::assertSame(['added' => [], 'changed' => ['A'], 'removed' => ['B'], 'frame' => true, 'camera' => false], $next);
        self::assertSame('h1', $s->objects['A']['mesh_hash']);       // kept from the snapshot
        self::assertSame([2.0, 0.0, 0.0], $s->position('A'));
        self::assertSame(['cam'], array_column([$s->camera], 'name'));
        self::assertSame('abc', $s->meshes['h1']);

        $s->apply(['revision' => 3, 'camera' => null]);
        self::assertNull($s->camera);
        self::assertSame(48, $s->frameEnd);
    }
}
