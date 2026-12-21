<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use Drupal\mukurtu_api\Serializer\ItemSerializer;
use Drupal\mukurtu_api\Serializer\Normalizer\MediaNormalizer;
use Drupal\mukurtu_api\Serializer\NormalizerContext;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the text alternatives on media entries (#2899).
 *
 * Uses Mukurtu's own media types, whose fields hold the alt text,
 * transcripts, extracted text and caption tracks. The media have no
 * protocols and belong to the person, so core's media access applies.
 */
#[Group('mukurtu_api')]
final class MediaTextAlternativesTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'file',
    'filter',
    'geofield',
    'image',
    'jsonapi',
    'jsonapi_resources',
    'key',
    'leaflet',
    'media',
    'media_entity_soundcloud',
    'media_library',
    'node',
    'og',
    'options',
    'path',
    'path_alias',
    'serialization',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
    'workflows',
    'mukurtu_api',
    'mukurtu_api_test',
    'mukurtu_content_warnings',
    'mukurtu_core',
    'mukurtu_local_contexts',
    'mukurtu_media',
    'mukurtu_protocol',
  ];

  /**
   * The person the entries are for, who owns the media.
   */
  private AccountInterface $person;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('node');
    $this->installSchema('file', 'file_usage');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('mukurtu_protocol', ['mukurtu_protocol_map', 'mukurtu_protocol_access']);
    $this->installConfig(['field', 'system', 'image', 'file', 'media', 'filter', 'node']);

    $mukurtu_core = $this->container->get('extension.list.module')->getPath('mukurtu_core');
    foreach (['image', 'audio', 'document', 'video'] as $bundle) {
      MediaType::create(Yaml::decode(file_get_contents("$mukurtu_core/config/install/media.type.$bundle.yml")))->save();
    }
    $this->installEntitySchema('media');

    NodeType::create(['type' => 'thing', 'name' => 'Thing'])->save();
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'field_test_media',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'media'],
      'cardinality' => -1,
    ])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'thing', 'field_name' => 'field_test_media'])->save();

    Vocabulary::create(['vid' => 'language', 'name' => 'Language'])->save();
    FieldStorageConfig::create([
      'entity_type' => 'taxonomy_term',
      'field_name' => 'field_language_code',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'entity_type' => 'taxonomy_term',
      'bundle' => 'language',
      'field_name' => 'field_language_code',
    ])->save();

    // Burn uid 1, which bypasses every access check.
    User::create(['name' => 'uid1-placeholder', 'status' => 1])->save();
    $this->person = $this->createPerson();
    $this->container->get('current_user')->setAccount($this->person);
  }

  /**
   * An image gives the alt text of its own image.
   */
  public function testImageAlt(): void {
    $entry = $this->entry([
      'bundle' => 'image',
      'field_media_image' => ['target_id' => $this->file('png')->id(), 'alt' => 'A woven basket'],
    ]);
    $this->assertSame('A woven basket', $entry['alt']);
    $this->assertSame('en', $entry['langcode']);
    $this->assertNull($entry['transcript']);
    $this->assertNull($entry['extracted_text']);
    $this->assertSame([], $entry['tracks']);
  }

  /**
   * Audio gives its transcript, and its thumbnail the editor's alt text.
   */
  public function testAudioTranscriptAndThumbnail(): void {
    $entry = $this->entry([
      'bundle' => 'audio',
      'field_media_audio_file' => $this->file('mp3'),
      'field_transcription' => 'Welcome to the basket song.',
      'field_thumbnail' => ['target_id' => $this->file('png')->id(), 'alt' => 'Singers in a circle'],
    ]);
    $this->assertSame('Welcome to the basket song.', $entry['transcript']);
    $this->assertNull($entry['alt']);
    $this->assertSame('Singers in a circle', $entry['thumbnail']['alt']);
    $this->assertStringEndsWith('.png', $entry['thumbnail']['url']);
  }

  /**
   * A document gives the text extracted from its file.
   */
  public function testDocumentExtractedText(): void {
    $entry = $this->entry([
      'bundle' => 'document',
      'field_media_document' => $this->file('txt'),
      'field_extracted_text' => 'Minutes of the basket meeting.',
    ]);
    $this->assertSame('Minutes of the basket meeting.', $entry['extracted_text']);
  }

  /**
   * A video gives its tracks, each with the language its term names.
   */
  public function testVideoTracks(): void {
    $spanish = Term::create(['vid' => 'language', 'name' => 'Spanish', 'field_language_code' => 'es']);
    $spanish->save();
    $entry = $this->entry([
      'bundle' => 'video',
      'field_media_video_file' => $this->file('mp4'),
      'field_media_video_tracks' => [
        ['target_id' => $this->file('vtt')->id(), 'language_target_id' => $spanish->id(), 'kind' => 'subtitles'],
        ['target_id' => $this->file('vtt')->id(), 'kind' => 'captions'],
      ],
    ]);
    $this->assertCount(2, $entry['tracks']);
    $this->assertSame('subtitles', $entry['tracks'][0]['kind']);
    $this->assertSame('es', $entry['tracks'][0]['language']);
    $this->assertSame('Spanish', $entry['tracks'][0]['label']);
    $this->assertStringEndsWith('.vtt', $entry['tracks'][0]['url']);
    $this->assertSame(
      ['url' => $entry['tracks'][1]['url'], 'kind' => 'captions', 'language' => NULL, 'label' => NULL],
      $entry['tracks'][1],
    );
  }

  /**
   * Text in a field the person can't view is left out.
   */
  public function testHiddenFieldsLeaveNoText(): void {
    $this->container->get('state')->set('mukurtu_api_test.hidden_fields', [
      'field_transcription',
      'thumbnail',
    ]);
    $entry = $this->entry([
      'bundle' => 'audio',
      'field_media_audio_file' => $this->file('mp3'),
      'field_transcription' => 'SECRET transcript',
    ]);
    $this->assertNull($entry['transcript']);
    $this->assertNull($entry['thumbnail']);
    $this->assertStringNotContainsString('SECRET', json_encode($entry));
  }

  /**
   * Creates media owned by the person and gets its entry.
   */
  private function entry(array $values): array {
    $media = Media::create($values + ['name' => 'Basket media', 'uid' => $this->person->id(), 'status' => 1]);
    $media->save();
    $this->assertInstanceOf(MediaInterface::class, $media);
    $node = Node::create(['type' => 'thing', 'title' => 'Basket', 'field_test_media' => [$media]]);

    $serializer = $this->container->get(ItemSerializer::class);
    $context = new NormalizerContext($this->person, new CacheableMetadata(), $serializer);
    $entries = $this->container->get(MediaNormalizer::class)->normalize($node->get('field_test_media'), [], $context);
    $this->assertCount(1, $entries);
    return $entries[0];
  }

  /**
   * Creates a file with the given extension.
   */
  private function file(string $extension): FileInterface {
    $uri = "public://test-" . $this->randomMachineName() . ".$extension";
    if ($extension === 'png') {
      copy($this->root . '/core/tests/fixtures/files/image-1.png', $uri);
    }
    else {
      file_put_contents($uri, 'test');
    }
    $file = File::create(['uri' => $uri, 'status' => 1]);
    $file->save();
    return $file;
  }

  /**
   * Creates the person, who may view media.
   */
  private function createPerson(): AccountInterface {
    $role = $this->container->get('entity_type.manager')->getStorage('user_role')->create([
      'id' => 'viewer',
      'label' => 'Viewer',
    ]);
    $role->grantPermission('view media')->grantPermission('access content')->save();
    $person = User::create(['name' => 'person', 'status' => 1, 'roles' => ['viewer']]);
    $person->save();
    return $person;
  }

}
