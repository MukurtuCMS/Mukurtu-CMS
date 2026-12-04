<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_media\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\mukurtu_media\ModelConversion\GlbConverter;
use Drupal\mukurtu_media\ModelConversion\ModelConversionException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests converting PLY and STL 3D models to GLB on the server (#2885).
 *
 * Each test writes a small model, converts it, and reads the GLB back.
 */
#[Group('mukurtu_media')]
#[CoversClass(GlbConverter::class)]
class GlbConverterTest extends UnitTestCase {

  /**
   * A unit square in two triangles, as vertices and faces.
   */
  private const SQUARE = [
    [[0, 0, 0], [1, 0, 0], [1, 1, 0], [0, 1, 0]],
    [[0, 1, 2], [0, 2, 3]],
  ];

  /**
   * The directory test files are written to.
   */
  private string $directory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->directory = sys_get_temp_dir() . '/mukurtu-glb-' . bin2hex(random_bytes(4));
    mkdir($this->directory);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    array_map('unlink', glob($this->directory . '/*'));
    rmdir($this->directory);
    parent::tearDown();
  }

  /**
   * An ASCII PLY mesh keeps its colors, in linear light, and its faces.
   */
  public function testAsciiPlyWithColors(): void {
    $ply = "ply\nformat ascii 1.0\ncomment made by hand\nelement vertex 3\nproperty float x\nproperty float y\nproperty float z\nproperty uchar red\nproperty uchar green\nproperty uchar blue\nelement face 1\nproperty list uchar int vertex_indices\nend_header\n"
      . "0 0 0 255 0 0\n2 0 0 0 128 0\n0 3 -1 0 0 255\n3 0 1 2\n";
    $result = $this->convert($ply, 'ply');
    $this->assertSame(['vertices' => 3, 'triangles' => 1, 'points' => FALSE], $result['info']);

    $primitive = $result['json']['meshes'][0]['primitives'][0];
    $this->assertSame(4, $primitive['mode'], 'Triangles.');
    $this->assertSame([0, 1, 2], $this->accessor($result, $primitive['indices']));

    $position = $result['json']['accessors'][$primitive['attributes']['POSITION']];
    $this->assertEquals([0, 0, -1], $position['min']);
    $this->assertEquals([2, 3, 0], $position['max']);

    // sRGB 128 is about 0.216 in linear light, as three.js's PLYLoader
    // makes it.
    $colors = $this->accessor($result, $primitive['attributes']['COLOR_0']);
    $this->assertSame([65535, 0, 0, 65535], array_slice($colors, 0, 4));
    $this->assertEqualsWithDelta(0.2158, $colors[5] / 65535, 0.001);
    $this->assertSame([1.0, 1.0, 1.0, 1.0], $result['json']['materials'][0]['pbrMetallicRoughness']['baseColorFactor'], 'White, so the vertex colors show as they are.');

    // Smooth normals for a mesh that had none. One triangle, so each corner
    // has its normal: the cross product of its edges, (0, 2, 6).
    $normals = $this->accessor($result, $primitive['attributes']['NORMAL']);
    foreach (array_chunk($normals, 3) as $normal) {
      $this->assertEqualsWithDelta([0, 2 / sqrt(40), 6 / sqrt(40)], $normal, 1e-6);
    }
  }

  /**
   * Little- and big-endian PLY files give the same model.
   *
   * With normals of their own, kept, and quads split as three.js splits them.
   */
  public function testBinaryPlyByteOrders(): void {
    $vertices = [[0, 0, 0], [1, 0, 0], [1, 1, 0], [0, 1, 0]];
    $models = [];
    foreach (['<' => 'binary_little_endian', '>' => 'binary_big_endian'] as $order => $format) {
      $ply = "ply\nformat $format 1.0\nelement vertex 4\nproperty float x\nproperty float y\nproperty float z\nproperty float nx\nproperty float ny\nproperty float nz\nelement face 1\nproperty list uchar int vertex_indices\nend_header\n";
      foreach ($vertices as $vertex) {
        $ply .= self::floats($order, [...$vertex, 0, 0, -1]);
      }
      $ply .= pack('C', 4) . self::ints($order, [0, 1, 2, 3]);
      $models[$format] = $this->convert($ply, 'ply');
    }

    foreach ($models as $format => $result) {
      $primitive = $result['json']['meshes'][0]['primitives'][0];
      $this->assertSame([0, 1, 3, 1, 2, 3], $this->accessor($result, $primitive['indices']), $format);
      $this->assertEquals(array_merge(...$vertices), $this->accessor($result, $primitive['attributes']['POSITION']), $format);
      $this->assertEquals(array_merge(...array_fill(0, 4, [0, 0, -1])), $this->accessor($result, $primitive['attributes']['NORMAL']), "$format: its own normals.");
      $this->assertArrayNotHasKey('COLOR_0', $primitive['attributes']);
    }
    $this->assertSame($models['binary_little_endian']['bin'], $models['binary_big_endian']['bin']);
  }

  /**
   * A PLY file without faces is a point cloud.
   */
  public function testPointCloud(): void {
    $ply = "ply\nformat binary_little_endian 1.0\nelement vertex 2\nproperty float x\nproperty float y\nproperty float z\nproperty uchar red\nproperty uchar green\nproperty uchar blue\nend_header\n"
      . self::floats('<', [0, 0, 0]) . pack('C3', 10, 20, 30)
      . self::floats('<', [1, 1, 1]) . pack('C3', 40, 50, 60);
    $result = $this->convert($ply, 'ply');
    $this->assertSame(['vertices' => 2, 'triangles' => 0, 'points' => TRUE], $result['info']);
    $primitive = $result['json']['meshes'][0]['primitives'][0];
    $this->assertSame(0, $primitive['mode'], 'Points.');
    $this->assertArrayNotHasKey('indices', $primitive);
    $this->assertArrayNotHasKey('NORMAL', $primitive['attributes']);
    $this->assertCount(8, $this->accessor($result, $primitive['attributes']['COLOR_0']));
  }

  /**
   * Binary and ASCII STL files give the same mid grey model, drawn flat.
   */
  public function testStl(): void {
    $triangles = [[[0, 0, 0], [1, 0, 0], [0, 1, 0]], [[0, 0, 0], [0, 0, 1], [1, 0, 0]]];

    // A binary file may start with "solid", as ASCII ones do.
    $binary = str_pad('solid made by hand', 80, ' ') . pack('V', count($triangles));
    $ascii = "solid square\n";
    foreach ($triangles as $triangle) {
      $binary .= self::floats('<', [0, 0, 0]) . self::floats('<', array_merge(...$triangle)) . "\0\0";
      $ascii .= " facet normal 0 0 0\n  outer loop\n";
      foreach ($triangle as $vertex) {
        $ascii .= '   vertex ' . implode(' ', $vertex) . "\n";
      }
      $ascii .= "  endloop\n endfacet\n";
    }
    $ascii .= "endsolid square\n";

    $grey = ((0x8c / 255 + 0.055) / 1.055) ** 2.4;
    foreach (['binary' => $binary, 'ascii' => $ascii] as $kind => $stl) {
      $result = $this->convert($stl, 'stl');
      $this->assertSame(['vertices' => 6, 'triangles' => 2, 'points' => FALSE], $result['info'], $kind);
      $primitive = $result['json']['meshes'][0]['primitives'][0];
      $this->assertSame(4, $primitive['mode'], $kind);
      $this->assertArrayNotHasKey('indices', $primitive, $kind);
      $this->assertArrayNotHasKey('NORMAL', $primitive['attributes'], "$kind: viewers draw it flat.");
      $this->assertEquals(array_merge(...array_merge(...$triangles)), $this->accessor($result, $primitive['attributes']['POSITION']), $kind);
      $this->assertEqualsWithDelta([$grey, $grey, $grey, 1], $result['json']['materials'][0]['pbrMetallicRoughness']['baseColorFactor'], 1e-9, $kind);
    }
  }

  /**
   * The GLB container is well formed.
   */
  public function testGlbContainer(): void {
    $result = $this->convert(self::binaryPly(...self::SQUARE), 'ply');
    $glb = file_get_contents($result['path']);
    $header = unpack('a4magic/Vversion/Vlength', $glb);
    $this->assertSame(['magic' => 'glTF', 'version' => 2, 'length' => strlen($glb)], $header);

    $json_length = unpack('V', $glb, 12)[1];
    $this->assertSame(0, $json_length % 4, 'The JSON chunk is 4-byte aligned.');
    $this->assertSame("BIN\0", substr($glb, 20 + $json_length + 4, 4));
    $this->assertSame(strlen($result['bin']), $result['json']['buffers'][0]['byteLength']);
    foreach ($result['json']['bufferViews'] as $view) {
      $this->assertSame(0, $view['byteOffset'] % 4);
    }
    $this->assertSame('2.0', $result['json']['asset']['version']);
  }

  /**
   * Damaged and unsupported files fail with a reason, and leave no GLB.
   *
   * @param string $contents
   *   The file.
   * @param string $format
   *   Its format.
   * @param string $reason
   *   The reason expected.
   * @param string $message
   *   Part of the message expected.
   */
  #[DataProvider('providerBadFiles')]
  public function testBadFiles(string $contents, string $format, string $reason, string $message): void {
    $source = $this->directory . "/model.$format";
    file_put_contents($source, $contents);
    $destination = $this->directory . '/model.glb';
    try {
      GlbConverter::convert($source, $destination, $format);
      $this->fail('No exception.');
    }
    catch (ModelConversionException $e) {
      $this->assertSame($reason, $e->reason);
      $this->assertStringContainsString($message, $e->getMessage());
    }
    $this->assertFileDoesNotExist($destination);
  }

  /**
   * Data provider for testBadFiles().
   */
  public static function providerBadFiles(): array {
    $square = self::binaryPly(...self::SQUARE);
    $header = "ply\nformat binary_little_endian 1.0\nelement vertex 1\nproperty float x\nproperty float y\nproperty float z\n";
    return [
      'not a PLY file' => ['hello', 'ply', ModelConversionException::DAMAGED, 'Not a PLY file'],
      'truncated faces' => [substr($square, 0, -5), 'ply', ModelConversionException::DAMAGED, 'ends early'],
      'truncated vertices' => [substr($square, 0, strpos($square, "end_header\n") + 20), 'ply', ModelConversionException::DAMAGED, 'ends early'],
      'face past the last vertex' => [substr($square, 0, -4) . pack('V', 4), 'ply', ModelConversionException::DAMAGED, 'does not exist'],
      'negative face index' => [substr($square, 0, -4) . pack('l', -1), 'ply', ModelConversionException::DAMAGED, 'does not exist'],
      'position not a number' => [$header . "end_header\n" . pack('g3', NAN, 0, 0), 'ply', ModelConversionException::DAMAGED, 'not a number'],
      'no header end' => [$header, 'ply', ModelConversionException::DAMAGED, 'no end'],
      'unknown property type' => ["ply\nformat ascii 1.0\nelement vertex 1\nproperty quad x\nend_header\n", 'ply', ModelConversionException::DAMAGED, 'Unknown PLY property type'],
      'no vertices' => ["ply\nformat ascii 1.0\nelement vertex 0\nproperty float x\nproperty float y\nproperty float z\nend_header\n", 'ply', ModelConversionException::DAMAGED, 'no vertices'],
      'Gaussian splat' => [$header . "property float f_dc_0\nend_header\n" . pack('g4', 0, 0, 0, 0), 'ply', ModelConversionException::UNSUPPORTED, 'Gaussian splat'],
      'empty STL' => ['', 'stl', ModelConversionException::DAMAGED, 'no triangles'],
      'incomplete ASCII STL triangle' => ["solid x\nvertex 0 0 0\nvertex 1 0 0\nendsolid x\n", 'stl', ModelConversionException::DAMAGED, 'incomplete triangle'],
      'unknown format' => ['', 'obj', ModelConversionException::UNSUPPORTED, 'Unsupported'],
    ];
  }

  /**
   * Writes a model, converts it, and reads the GLB back.
   *
   * @return array
   *   The converter's result as 'info', the GLB's 'json' and 'bin' chunks,
   *   and its 'path'.
   */
  private function convert(string $contents, string $format): array {
    $source = $this->directory . "/model.$format";
    $destination = $this->directory . '/model.glb';
    file_put_contents($source, $contents);
    $info = GlbConverter::convert($source, $destination, $format);
    $glb = file_get_contents($destination);
    $json_length = unpack('V', $glb, 12)[1];
    return [
      'info' => $info,
      'json' => json_decode(substr($glb, 20, $json_length), TRUE, 512, JSON_THROW_ON_ERROR),
      'bin' => substr($glb, 20 + $json_length + 8),
      'path' => $destination,
    ];
  }

  /**
   * Returns an accessor's values, in order.
   */
  private function accessor(array $result, int $index): array {
    $accessor = $result['json']['accessors'][$index];
    $view = $result['json']['bufferViews'][$accessor['bufferView']];
    $code = [5123 => 'v', 5125 => 'V', 5126 => 'g'][$accessor['componentType']];
    return array_values(unpack("$code*", substr($result['bin'], $view['byteOffset'], $view['byteLength'])));
  }

  /**
   * Returns a little-endian PLY mesh, with positions only.
   */
  private static function binaryPly(array $vertices, array $faces): string {
    $ply = 'ply' . "\nformat binary_little_endian 1.0\nelement vertex " . count($vertices) . "\nproperty float x\nproperty float y\nproperty float z\nelement face " . count($faces) . "\nproperty list uchar int vertex_indices\nend_header\n";
    foreach ($vertices as $vertex) {
      $ply .= self::floats('<', $vertex);
    }
    foreach ($faces as $face) {
      $ply .= pack('C', count($face)) . self::ints('<', $face);
    }
    return $ply;
  }

  /**
   * Packs 32-bit floats in a byte order, '<' or '>'.
   */
  private static function floats(string $order, array $values): string {
    return pack(($order === '<' ? 'g' : 'G') . '*', ...$values);
  }

  /**
   * Packs 32-bit integers in a byte order, '<' or '>'.
   */
  private static function ints(string $order, array $values): string {
    return pack(($order === '<' ? 'V' : 'N') . '*', ...$values);
  }

}
