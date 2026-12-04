<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media\ModelConversion;

use Drupal\Component\Utility\Bytes;

/**
 * Converts PLY and STL 3D models to GLB, in plain PHP.
 *
 * The result matches what mukurtu_v4's model-3d-convert.mjs makes in the
 * browser, which is used until this has run:
 * - A PLY file without faces is a point cloud.
 * - Vertex colors are kept, converted from sRGB to linear as three.js does.
 * - A model without colors is mid grey.
 * - A PLY mesh without normals gets smooth ones, up to
 *   SMOOTH_NORMALS_MAX_VERTICES and as PHP's memory limit allows. A larger
 *   one, and every STL file, is left without, which viewers draw flat (glTF
 *   requires it). A large scan is too dense for that to show.
 *
 * Files are read a chunk at a time, and each part of the GLB is written to
 * its own temporary stream, so memory use stays about the same whatever the
 * size of the file.
 */
final class GlbConverter {

  /**
   * Formats this converts from.
   */
  public const FORMATS = ['ply', 'stl'];

  /**
   * The largest mesh, in vertices, given smooth normals.
   *
   * Working them out holds every vertex's position and normal in memory.
   */
  public const SMOOTH_NORMALS_MAX_VERTICES = 500000;

  /**
   * Memory smooth normals need, in bytes a vertex, measured with some room.
   */
  private const SMOOTH_NORMALS_BYTES_PER_VERTEX = 120;

  /**
   * Bytes read or written at a time.
   */
  private const CHUNK = 1 << 20;

  /**
   * PLY property types: unpack() code and size in bytes, little-endian.
   */
  private const PLY_TYPES = [
    'char' => ['c', 1],
    'int8' => ['c', 1],
    'uchar' => ['C', 1],
    'uint8' => ['C', 1],
    'short' => ['s', 2],
    'int16' => ['s', 2],
    'ushort' => ['v', 2],
    'uint16' => ['v', 2],
    'int' => ['l', 4],
    'int32' => ['l', 4],
    'uint' => ['V', 4],
    'uint32' => ['V', 4],
    'float' => ['g', 4],
    'float32' => ['g', 4],
    'double' => ['e', 8],
    'float64' => ['e', 8],
  ];

  /**
   * Temporary streams for each part of the GLB, keyed by attribute.
   *
   * @var resource[]
   */
  private array $streams = [];

  /**
   * The format converted from, one of FORMATS.
   */
  private string $format = '';

  /**
   * The number of vertices.
   */
  private int $vertexCount = 0;

  /**
   * The number of vertex indices, three a triangle.
   */
  private int $indexCount = 0;

  /**
   * The smallest x, y and z of any vertex.
   */
  private array $min = [INF, INF, INF];

  /**
   * The largest x, y and z of any vertex.
   */
  private array $max = [-INF, -INF, -INF];

  /**
   * Whether the vertices have colors.
   */
  private bool $hasColor = FALSE;

  /**
   * Whether the vertices have normals.
   */
  private bool $hasNormal = FALSE;

  /**
   * Converts a 3D model to GLB.
   *
   * @param string $source
   *   The model's path or stream wrapper URI.
   * @param string $destination
   *   Where to write the GLB.
   * @param string $format
   *   One of FORMATS.
   *
   * @return array
   *   The number of vertices, triangles, and whether it's a point cloud.
   *
   * @throws \Drupal\mukurtu_media\ModelConversion\ModelConversionException
   */
  public static function convert(string $source, string $destination, string $format): array {
    $converter = new self();
    $converter->format = $format;
    try {
      match ($format) {
        'ply' => $converter->readPly($source),
        'stl' => $converter->readStl($source),
        default => throw new ModelConversionException("Unsupported 3D model format: $format", ModelConversionException::UNSUPPORTED),
      };
      if ($format === 'ply' && $converter->indexCount && !$converter->hasNormal && $converter->smoothNormalsFit()) {
        $converter->smoothNormals();
      }
      $converter->writeGlb($destination);
    }
    finally {
      foreach ($converter->streams as $stream) {
        fclose($stream);
      }
    }
    return [
      'vertices' => $converter->vertexCount,
      'triangles' => match (TRUE) {
        $converter->isPointCloud() => 0,
        $converter->indexCount > 0 => intdiv($converter->indexCount, 3),
        default => intdiv($converter->vertexCount, 3),
      },
      'points' => $converter->isPointCloud(),
    ];
  }

  /**
   * Whether the model is a point cloud: a PLY file without faces.
   */
  private function isPointCloud(): bool {
    return $this->format === 'ply' && !$this->indexCount;
  }

  /**
   * Returns the temporary stream for one part of the GLB.
   *
   * @return resource
   *   The stream, opened for writing and reading.
   */
  private function stream(string $name) {
    return $this->streams[$name] ??= fopen('php://temp/maxmemory:0', 'w+b');
  }

  /**
   * Opens a model file for reading.
   *
   * @return resource
   *   The open file.
   */
  private static function open(string $path) {
    $handle = @fopen($path, 'rb');
    if (!$handle) {
      throw new ModelConversionException("The 3D model file can't be opened: $path");
    }
    return $handle;
  }

  /**
   * Reads up to $length bytes, fewer only at the end of the file.
   *
   * One fread() can return less: Drupal's stream wrappers, such as
   * private://, give at most 8 KB at a time.
   */
  private static function read($handle, int $length): string {
    $bytes = '';
    while (strlen($bytes) < $length && !feof($handle)) {
      $chunk = fread($handle, $length - strlen($bytes));
      if ($chunk === FALSE || $chunk === '') {
        break;
      }
      $bytes .= $chunk;
    }
    return $bytes;
  }

  /**
   * Widens the bounding box to take in these positions, and checks them.
   */
  private function bounds(string $positions): void {
    $values = unpack('g*', $positions);
    $count = count($values);
    [$x0, $y0, $z0] = $this->min;
    [$x1, $y1, $z1] = $this->max;
    for ($i = 1; $i <= $count; $i += 3) {
      $x = $values[$i];
      $y = $values[$i + 1];
      $z = $values[$i + 2];
      if (!is_finite($x) || !is_finite($y) || !is_finite($z)) {
        throw new ModelConversionException('A vertex position is not a number.');
      }
      $x0 = min($x0, $x);
      $x1 = max($x1, $x);
      $y0 = min($y0, $y);
      $y1 = max($y1, $y);
      $z0 = min($z0, $z);
      $z1 = max($z1, $z);
    }
    $this->min = [$x0, $y0, $z0];
    $this->max = [$x1, $y1, $z1];
  }

  /**
   * Returns sRGB bytes in linear light, as normalized unsigned shorts.
   *
   * Shorts, as the darkest colors lose too much in bytes.
   *
   * @return string[]
   *   Two bytes, little-endian, for each byte value.
   */
  private static function colorTable(): array {
    static $table = [];
    if (!$table) {
      for ($i = 0; $i < 256; $i++) {
        $c = $i / 255;
        $linear = $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        $table[$i] = pack('v', (int) round($linear * 65535));
      }
    }
    return $table;
  }

  /**
   * Reads a PLY file.
   */
  private function readPly(string $path): void {
    $handle = self::open($path);
    try {
      if (rtrim((string) fgets($handle)) !== 'ply') {
        throw new ModelConversionException('Not a PLY file.');
      }
      [$format, $elements] = self::plyHeader($handle);
      foreach ($elements as $element) {
        $names = array_column($element['props'], 'name');
        if ($element['name'] === 'vertex') {
          $this->plyVertices($handle, $element, $format, $names);
        }
        elseif ($element['name'] === 'face') {
          $this->plyFaces($handle, $element, $format);
        }
        else {
          // Other elements, such as edges, aren't drawn.
          $this->plyRecords($handle, $element, $format, fn() => NULL);
        }
      }
    }
    finally {
      fclose($handle);
    }
    if ($this->vertexCount === 0) {
      throw new ModelConversionException('The PLY file has no vertices.');
    }
  }

  /**
   * Reads a PLY header, after its first line.
   *
   * @return array
   *   The format, and the elements with their properties.
   */
  private static function plyHeader($handle): array {
    $format = NULL;
    $elements = [];
    while (($line = fgets($handle)) !== FALSE) {
      $words = preg_split('/\s+/', trim($line));
      switch ($words[0]) {
        case 'format':
          $format = $words[1] ?? NULL;
          break;

        case 'element':
          $elements[] = ['name' => $words[1] ?? '', 'count' => max(0, (int) ($words[2] ?? 0)), 'props' => []];
          break;

        case 'property':
          if (!$elements) {
            throw new ModelConversionException('A PLY property comes before any element.');
          }
          $property = ($words[1] ?? '') === 'list'
            ? ['list' => TRUE, 'countType' => $words[2] ?? '', 'type' => $words[3] ?? '', 'name' => $words[4] ?? '']
            : ['list' => FALSE, 'type' => $words[1] ?? '', 'name' => $words[2] ?? ''];
          if (!isset(self::PLY_TYPES[$property['type']]) || ($property['list'] && !isset(self::PLY_TYPES[$property['countType']]))) {
            throw new ModelConversionException('Unknown PLY property type: ' . trim($line));
          }
          $elements[array_key_last($elements)]['props'][] = $property;
          break;

        case 'end_header':
          if (!in_array($format, ['ascii', 'binary_little_endian', 'binary_big_endian'], TRUE)) {
            throw new ModelConversionException('Unknown PLY format: ' . $format);
          }
          return [$format, $elements];
      }
    }
    throw new ModelConversionException('The PLY header has no end.');
  }

  /**
   * Reads a PLY file's vertices.
   */
  private function plyVertices($handle, array $element, string $format, array $names): void {
    // Gaussian splats are PLY files too, which need a renderer of their own.
    if (in_array('f_dc_0', $names, TRUE)) {
      throw new ModelConversionException('Gaussian splat PLY files are not supported.', ModelConversionException::UNSUPPORTED);
    }
    if (array_diff(['x', 'y', 'z'], $names)) {
      throw new ModelConversionException('PLY vertices have no position.');
    }
    $this->vertexCount = $element['count'];
    $this->hasColor = !array_diff(['red', 'green', 'blue'], $names);
    $this->hasNormal = !array_diff(['nx', 'ny', 'nz'], $names);
    if ($format !== 'binary_little_endian' || !$this->plyVerticesFast($handle, $element)) {
      $this->plyRecords($handle, $element, $format, $this->addVertex(...));
    }
  }

  /**
   * Reads little-endian vertices by slicing bytes, the common case.
   *
   * @return bool
   *   FALSE, having read nothing, when the layout needs the general reader.
   */
  private function plyVerticesFast($handle, array $element): bool {
    $offsets = [];
    $stride = 0;
    foreach ($element['props'] as $property) {
      if ($property['list']) {
        return FALSE;
      }
      $offsets[$property['name']] = [$stride, $property['type']];
      $stride += self::PLY_TYPES[$property['type']][1];
    }
    $is_vec3 = fn(string $first, string $second, string $third) => in_array($offsets[$first][1], ['float', 'float32'], TRUE)
      && $offsets[$second] === [$offsets[$first][0] + 4, $offsets[$first][1]]
      && $offsets[$third] === [$offsets[$first][0] + 8, $offsets[$first][1]];
    $is_byte = fn(string $name) => in_array($offsets[$name][1], ['uchar', 'uint8'], TRUE);
    if (!$is_vec3('x', 'y', 'z')
      || ($this->hasNormal && !$is_vec3('nx', 'ny', 'nz'))
      || ($this->hasColor && !($is_byte('red') && $is_byte('green') && $is_byte('blue')))) {
      return FALSE;
    }

    $x = $offsets['x'][0];
    $nx = $this->hasNormal ? $offsets['nx'][0] : 0;
    $red = $this->hasColor ? $offsets['red'][0] : 0;
    $green = $this->hasColor ? $offsets['green'][0] : 0;
    $blue = $this->hasColor ? $offsets['blue'][0] : 0;
    $table = self::colorTable();
    $opaque = "\xff\xff";
    $per_chunk = max(1, intdiv(self::CHUNK, $stride));
    for ($left = $element['count']; $left > 0; $left -= $count) {
      $count = min($per_chunk, $left);
      $buffer = self::read($handle, $count * $stride);
      if (strlen($buffer) !== $count * $stride) {
        throw new ModelConversionException('The PLY file ends early.');
      }
      $positions = $normals = $colors = '';
      for ($i = 0, $offset = 0; $i < $count; $i++, $offset += $stride) {
        $positions .= substr($buffer, $offset + $x, 12);
        if ($this->hasNormal) {
          $normals .= substr($buffer, $offset + $nx, 12);
        }
        if ($this->hasColor) {
          $colors .= $table[ord($buffer[$offset + $red])] . $table[ord($buffer[$offset + $green])] . $table[ord($buffer[$offset + $blue])] . $opaque;
        }
      }
      $this->bounds($positions);
      fwrite($this->stream('position'), $positions);
      if ($this->hasNormal) {
        fwrite($this->stream('normal'), $normals);
      }
      if ($this->hasColor) {
        fwrite($this->stream('color'), $colors);
      }
    }
    return TRUE;
  }

  /**
   * Adds one vertex read by the general reader.
   */
  private function addVertex(array $record): void {
    $positions = pack('g3', $record['x'], $record['y'], $record['z']);
    $this->bounds($positions);
    fwrite($this->stream('position'), $positions);
    if ($this->hasNormal) {
      fwrite($this->stream('normal'), pack('g3', $record['nx'], $record['ny'], $record['nz']));
    }
    if ($this->hasColor) {
      $table = self::colorTable();
      fwrite($this->stream('color'), $table[(int) $record['red'] & 255] . $table[(int) $record['green'] & 255] . $table[(int) $record['blue'] & 255] . "\xff\xff");
    }
  }

  /**
   * Reads a PLY file's faces as triangles.
   */
  private function plyFaces($handle, array $element, string $format): void {
    $names = ['vertex_indices', 'vertex_index'];
    $lists = array_filter($element['props'], fn($property) => $property['list'] && in_array($property['name'], $names, TRUE));
    $property = reset($lists);
    if (!$property) {
      throw new ModelConversionException('PLY faces have no vertex indices.');
    }
    if ($format === 'binary_little_endian' && count($element['props']) === 1
      && in_array($property['countType'], ['uchar', 'uint8'], TRUE)
      && in_array($property['type'], ['int', 'int32', 'uint', 'uint32'], TRUE)) {
      $this->plyFacesFast($handle, $element['count']);
      return;
    }
    $indices = [];
    $this->plyRecords($handle, $element, $format, function (array $record) use ($property, &$indices) {
      array_push($indices, ...self::triangulate($record[$property['name']]));
      if (count($indices) >= 30000) {
        $this->writeIndices(pack('V*', ...$indices));
        $indices = [];
      }
    });
    if ($indices) {
      $this->writeIndices(pack('V*', ...$indices));
    }
  }

  /**
   * Splits a face into triangles, as three.js's PLYLoader does.
   *
   * @return int[]
   *   Three vertex indices a triangle.
   */
  private static function triangulate(array $face): array {
    $face = array_map('intval', array_values($face));
    $count = count($face);
    if ($count === 4) {
      return [$face[0], $face[1], $face[3], $face[1], $face[2], $face[3]];
    }
    $triangles = [];
    for ($i = 1; $i < $count - 1; $i++) {
      array_push($triangles, $face[0], $face[$i], $face[$i + 1]);
    }
    return $triangles;
  }

  /**
   * Reads little-endian faces whose only property is their vertex list.
   */
  private function plyFacesFast($handle, int $count): void {
    $buffer = '';
    $position = 0;
    $indices = '';
    for ($read = 0; $read < $count; $read++) {
      // Room for the longest face a byte count allows.
      if (strlen($buffer) - $position < 1 + 255 * 4) {
        $buffer = substr($buffer, $position) . self::read($handle, self::CHUNK);
        $position = 0;
      }
      if ($position >= strlen($buffer)) {
        throw new ModelConversionException('The PLY file ends early.');
      }
      $corners = ord($buffer[$position]);
      if (strlen($buffer) - $position < 1 + 4 * $corners) {
        throw new ModelConversionException('The PLY file ends early.');
      }
      if ($corners === 3) {
        $indices .= substr($buffer, $position + 1, 12);
      }
      elseif ($corners > 3) {
        $indices .= pack('V*', ...self::triangulate(unpack("V$corners", $buffer, $position + 1)));
      }
      $position += 1 + 4 * $corners;
      if (strlen($indices) >= self::CHUNK) {
        $this->writeIndices($indices);
        $indices = '';
      }
    }
    if ($indices !== '') {
      $this->writeIndices($indices);
    }
  }

  /**
   * Writes vertex indices, as unsigned 32-bit integers, after checking them.
   */
  private function writeIndices(string $bytes): void {
    $values = unpack('V*', $bytes);
    // A damaged file must not point outside the vertices. Negative indices
    // read as unsigned are too large, so this catches those too.
    if (max($values) >= $this->vertexCount) {
      throw new ModelConversionException('A face uses a vertex that does not exist.');
    }
    fwrite($this->stream('index'), $bytes);
    $this->indexCount += count($values);
  }

  /**
   * Reads PLY records one at a time: ASCII, big-endian, or unusual layouts.
   */
  private function plyRecords($handle, array $element, string $format, callable $each): void {
    $big_endian = $format === 'binary_big_endian';
    $read = function (string $type) use ($handle, $big_endian) {
      [$code, $size] = self::PLY_TYPES[$type];
      $bytes = self::read($handle, $size);
      if (strlen($bytes) !== $size) {
        throw new ModelConversionException('The PLY file ends early.');
      }
      return unpack($code, $big_endian ? strrev($bytes) : $bytes)[1];
    };
    for ($i = 0; $i < $element['count']; $i++) {
      $record = [];
      if ($format === 'ascii') {
        $line = fgets($handle);
        if ($line === FALSE) {
          throw new ModelConversionException('The PLY file ends early.');
        }
        $words = preg_split('/\s+/', trim($line));
        $k = 0;
        foreach ($element['props'] as $property) {
          if ($property['list']) {
            $count = (int) ($words[$k++] ?? 0);
            $record[$property['name']] = array_slice($words, $k, $count);
            $k += $count;
          }
          else {
            $record[$property['name']] = (float) ($words[$k++] ?? 0);
          }
        }
      }
      else {
        foreach ($element['props'] as $property) {
          if ($property['list']) {
            $count = $read($property['countType']);
            $values = [];
            for ($j = 0; $j < $count; $j++) {
              $values[] = $read($property['type']);
            }
            $record[$property['name']] = $values;
          }
          else {
            $record[$property['name']] = $read($property['type']);
          }
        }
      }
      $each($record);
    }
  }

  /**
   * Reads an STL file, binary or ASCII.
   */
  private function readStl(string $path): void {
    $handle = self::open($path);
    try {
      $size = fstat($handle)['size'];
      $header = self::read($handle, 84);
      $triangles = strlen($header) === 84 ? unpack('V', $header, 80)[1] : -1;
      // Binary STL, though it may also start with "solid", is exactly as long
      // as its triangle count says.
      if ($triangles >= 0 && 84 + 50 * $triangles === $size) {
        $per_chunk = intdiv(self::CHUNK, 50);
        for ($left = $triangles; $left > 0; $left -= $count) {
          $count = min($per_chunk, $left);
          $buffer = self::read($handle, 50 * $count);
          $positions = '';
          for ($i = 0, $offset = 12; $i < $count; $i++, $offset += 50) {
            $positions .= substr($buffer, $offset, 36);
          }
          $this->bounds($positions);
          fwrite($this->stream('position'), $positions);
        }
        $this->vertexCount = 3 * $triangles;
      }
      else {
        rewind($handle);
        $positions = '';
        while (($line = fgets($handle)) !== FALSE) {
          if (preg_match('/^\s*vertex\s+(\S+)\s+(\S+)\s+(\S+)/', $line, $matches)) {
            if (!is_numeric($matches[1]) || !is_numeric($matches[2]) || !is_numeric($matches[3])) {
              throw new ModelConversionException('A vertex position is not a number.');
            }
            $positions .= pack('g3', (float) $matches[1], (float) $matches[2], (float) $matches[3]);
            $this->vertexCount++;
            if (strlen($positions) >= self::CHUNK) {
              $this->bounds($positions);
              fwrite($this->stream('position'), $positions);
              $positions = '';
            }
          }
        }
        if ($positions !== '') {
          $this->bounds($positions);
          fwrite($this->stream('position'), $positions);
        }
        if ($this->vertexCount % 3) {
          throw new ModelConversionException('The STL file has an incomplete triangle.');
        }
      }
    }
    finally {
      fclose($handle);
    }
    if ($this->vertexCount === 0) {
      throw new ModelConversionException('The STL file has no triangles.');
    }
  }

  /**
   * Whether there's room, in vertices and in memory, for smooth normals.
   */
  private function smoothNormalsFit(): bool {
    if ($this->vertexCount > self::SMOOTH_NORMALS_MAX_VERTICES) {
      return FALSE;
    }
    $limit = (string) ini_get('memory_limit');
    if ($limit === '' || $limit === '-1') {
      return TRUE;
    }
    // With 16 MB to spare for whatever else the request does.
    $needed = memory_get_usage() + self::SMOOTH_NORMALS_BYTES_PER_VERTEX * $this->vertexCount + 16 * 1024 * 1024;
    return $needed <= Bytes::toNumber($limit);
  }

  /**
   * Works out smooth vertex normals, as three.js's computeVertexNormals().
   *
   * Each face adds its normal, scaled by its area, to its corners.
   */
  private function smoothNormals(): void {
    // Fixed arrays take a third less memory than PHP's own, which round
    // their size up to a power of two. They count from 0, and their empty
    // places add as 0.
    $total = 3 * $this->vertexCount;
    $p = new \SplFixedArray($total);
    $n = new \SplFixedArray($total);
    $positions = $this->stream('position');
    rewind($positions);
    $i = 0;
    while (($bytes = self::read($positions, self::CHUNK - self::CHUNK % 12)) !== '') {
      foreach (unpack('g*', $bytes) as $value) {
        $p[$i++] = $value;
      }
    }

    $indices = $this->stream('index');
    rewind($indices);
    // Whole triangles, of three 4-byte indices, at a time.
    $chunk = self::CHUNK - self::CHUNK % 12;
    while (($bytes = self::read($indices, $chunk)) !== '') {
      $values = unpack('V*', $bytes);
      $count = count($values);
      for ($i = 1; $i <= $count; $i += 3) {
        $a = 3 * $values[$i];
        $b = 3 * $values[$i + 1];
        $c = 3 * $values[$i + 2];
        $e1x = $p[$b] - $p[$a];
        $e1y = $p[$b + 1] - $p[$a + 1];
        $e1z = $p[$b + 2] - $p[$a + 2];
        $e2x = $p[$c] - $p[$a];
        $e2y = $p[$c + 1] - $p[$a + 1];
        $e2z = $p[$c + 2] - $p[$a + 2];
        $x = $e1y * $e2z - $e1z * $e2y;
        $y = $e1z * $e2x - $e1x * $e2z;
        $z = $e1x * $e2y - $e1y * $e2x;
        foreach ([$a, $b, $c] as $v) {
          $n[$v] += $x;
          $n[$v + 1] += $y;
          $n[$v + 2] += $z;
        }
      }
    }
    unset($p, $values);

    $out = $this->stream('normal');
    $per_write = 3 * 65536;
    for ($start = 0; $start < $total; $start += $per_write) {
      $normals = '';
      for ($i = $start, $end = min($total, $start + $per_write); $i < $end; $i += 3) {
        $length = sqrt($n[$i] ** 2 + $n[$i + 1] ** 2 + $n[$i + 2] ** 2);
        $normals .= $length > 0
          ? pack('g3', $n[$i] / $length, $n[$i + 1] / $length, $n[$i + 2] / $length)
          : pack('g3', 0, 0, 0);
      }
      fwrite($out, $normals);
    }
    $this->hasNormal = TRUE;
  }

  /**
   * Writes the GLB.
   */
  private function writeGlb(string $destination): void {
    $views = [];
    $accessors = [];
    $order = [];
    $offset = 0;
    $add = function (string $name, array $accessor, int $target) use (&$views, &$accessors, &$order, &$offset): int {
      $length = ftell($this->streams[$name]);
      $views[] = ['buffer' => 0, 'byteOffset' => $offset, 'byteLength' => $length, 'target' => $target];
      $accessors[] = $accessor + ['bufferView' => count($views) - 1];
      $order[] = $name;
      // Every part's length is a multiple of 4, so each starts aligned.
      $offset += $length;
      return count($accessors) - 1;
    };

    $array_buffer = 34962;
    $attributes = [];
    $attributes['POSITION'] = $add('position', [
      'componentType' => 5126,
      'type' => 'VEC3',
      'count' => $this->vertexCount,
      'min' => $this->min,
      'max' => $this->max,
    ], $array_buffer);
    if ($this->hasNormal) {
      $attributes['NORMAL'] = $add('normal', ['componentType' => 5126, 'type' => 'VEC3', 'count' => $this->vertexCount], $array_buffer);
    }
    if ($this->hasColor) {
      $attributes['COLOR_0'] = $add('color', [
        'componentType' => 5123,
        'normalized' => TRUE,
        'type' => 'VEC4',
        'count' => $this->vertexCount,
      ], $array_buffer);
    }
    $primitive = ['attributes' => $attributes, 'material' => 0, 'mode' => $this->isPointCloud() ? 0 : 4];
    if ($this->indexCount) {
      $primitive['indices'] = $add('index', ['componentType' => 5125, 'type' => 'SCALAR', 'count' => $this->indexCount], 34963);
    }

    // Mid grey, 0x8c8c8c, in linear light.
    $grey = ((0x8c / 255 + 0.055) / 1.055) ** 2.4;
    $json = json_encode([
      'asset' => ['version' => '2.0', 'generator' => 'Mukurtu CMS'],
      'scene' => 0,
      'scenes' => [['nodes' => [0]]],
      'nodes' => [['mesh' => 0]],
      'meshes' => [['primitives' => [$primitive]]],
      'materials' => [
        [
          'pbrMetallicRoughness' => [
            'baseColorFactor' => $this->hasColor ? [1.0, 1.0, 1.0, 1.0] : [$grey, $grey, $grey, 1.0],
            'metallicFactor' => 0.0,
            'roughnessFactor' => 0.8,
          ],
        ],
      ],
      'accessors' => $accessors,
      'bufferViews' => $views,
      'buffers' => [['byteLength' => $offset]],
    ], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $json .= str_repeat(' ', (4 - strlen($json) % 4) % 4);

    $out = @fopen($destination, 'wb');
    if (!$out) {
      throw new \RuntimeException("The GLB can't be written: $destination");
    }
    try {
      fwrite($out, pack('a4VV', 'glTF', 2, 12 + 8 + strlen($json) + 8 + $offset));
      fwrite($out, pack('Va4', strlen($json), 'JSON') . $json);
      fwrite($out, pack('Va4', $offset, "BIN\0"));
      foreach ($order as $name) {
        rewind($this->streams[$name]);
        stream_copy_to_stream($this->streams[$name], $out);
      }
    }
    finally {
      fclose($out);
    }
  }

}
