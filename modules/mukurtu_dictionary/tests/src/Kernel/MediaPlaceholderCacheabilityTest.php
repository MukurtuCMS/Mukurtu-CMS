<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_dictionary\Kernel;

use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\mukurtu_dictionary\Entity\DictionaryWord;
use Drupal\mukurtu_protocol\Entity\Protocol;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the cacheability of the media placeholders on content (#2911).
 *
 * Whether mukurtu_media_entity_view_alter() shows a placeholder depends on
 * media access, so the node's build must vary with the access results. It
 * used to vary by user, which kept every signed-in page with media out of
 * the Dynamic Page Cache.
 *
 * Dictionary words are used because they have media fields; the hook
 * handles any node.
 *
 * @see mukurtu_media_entity_view_alter()
 */
#[Group('mukurtu_dictionary')]
class MediaPlaceholderCacheabilityTest extends DictionaryTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'flag',
    'key',
    'media_entity_soundcloud',
    'mukurtu_media',
  ];

  /**
   * The strict protocol of the restricted image.
   */
  protected Protocol $strict;

  /**
   * An image in the strict protocol.
   */
  protected Media $restrictedImage;

  /**
   * Someone outside the strict protocol.
   */
  protected UserInterface $viewer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Same media setup as DictionaryWordFeaturedCardTest.
    $this->installConfig(['media']);
    FieldStorageConfig::create([
      'entity_type' => 'media',
      'field_name' => 'field_media_test_source',
      'type' => 'file',
    ])->save();
    $this->installEntitySchema('media');
    MediaType::create([
      'id' => 'image',
      'label' => 'Image',
      'source' => 'file',
      'source_configuration' => ['source_field' => 'field_media_test_source'],
    ])->save();
    if (!FieldConfig::loadByName('media', 'image', 'field_media_test_source')) {
      FieldConfig::create([
        'field_storage' => FieldStorageConfig::loadByName('media', 'field_media_test_source'),
        'bundle' => 'image',
        'label' => 'Test Source',
      ])->save();
    }
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    foreach (['media_tag', 'people'] as $vid) {
      Vocabulary::create(['vid' => $vid, 'name' => $vid])->save();
    }

    $this->strict = Protocol::create([
      'name' => 'Strict Protocol',
      'field_communities' => [$this->community->id()],
      'field_access_mode' => 'strict',
    ]);
    $this->strict->save();
    $this->strict->addMember($this->currentUser, ['protocol_steward']);

    $this->restrictedImage = Media::create([
      'bundle' => 'image',
      'name' => 'Restricted',
      'uid' => $this->currentUser->id(),
    ]);
    $this->restrictedImage->setSharingSetting('any');
    $this->restrictedImage->setProtocols([$this->strict]);
    $this->restrictedImage->save();

    $this->viewer = User::create(['name' => 'viewer']);
    $this->viewer->save();
  }

  /**
   * Sets the restricted media placeholder image.
   */
  private function setRestrictedPlaceholder(): File {
    $this->installEntitySchema('file');
    file_put_contents('public://restricted.png', 'png');
    $file = File::create(['uri' => 'public://restricted.png', 'status' => 1]);
    $file->save();
    $this->config('mukurtu_media.settings')->set('restricted_media_placeholder', [(int) $file->id()])->save();
    return $file;
  }

  /**
   * Creates a word whose thumbnail is the restricted image.
   */
  private function createWord(): DictionaryWord {
    $word = $this->buildDictionaryWord('aloha');
    $word->set('field_thumbnail', [$this->restrictedImage->id()]);
    $word->save();
    return Node::load($word->id());
  }

  /**
   * Runs the hook on a bare build of the word, as the given account.
   */
  private function alter(DictionaryWord $word, UserInterface $account): array {
    $this->container->get('current_user')->setAccount($account);
    $display = $this->container->get('entity_display.repository')->getViewDisplay('node', 'dictionary_word', 'full');
    $display->setComponent('field_thumbnail', ['type' => 'entity_reference_entity_view']);
    $this->assertInstanceOf(EntityViewDisplayInterface::class, $display);
    $build = ['#view_mode' => 'full'];
    mukurtu_media_entity_view_alter($build, $word, $display);
    return $build;
  }

  /**
   * A placeholder varies by memberships and depends on the media.
   */
  public function testPlaceholderVariesByMembershipsNotUser(): void {
    $file = $this->setRestrictedPlaceholder();
    $build = $this->alter($this->createWord(), $this->viewer);

    $this->assertSame('public://restricted.png', $build['field_thumbnail'][0]['#uri']);
    $this->assertNotContains('user', $build['field_thumbnail']['#cache']['contexts'] ?? []);
    $this->assertContains('mukurtu_memberships', $build['#cache']['contexts']);
    $this->assertNotContains('user', $build['#cache']['contexts']);
    foreach ([
      "media:{$this->restrictedImage->id()}",
      "protocol:{$this->strict->id()}",
      "file:{$file->id()}",
      'config:mukurtu_media.settings',
    ] as $tag) {
      $this->assertContains($tag, $build['#cache']['tags']);
    }
  }

  /**
   * No placeholder still varies by memberships.
   *
   * A member sees the media, so no placeholder is added. That decision
   * depends on access too: without the context, a member's cached build
   * would be shown to a non-member without the placeholder.
   */
  public function testNoPlaceholderStillVariesByMemberships(): void {
    $this->setRestrictedPlaceholder();
    $build = $this->alter($this->createWord(), $this->currentUser);

    $this->assertArrayNotHasKey('field_thumbnail', $build);
    $this->assertContains('mukurtu_memberships', $build['#cache']['contexts']);
    $this->assertContains("media:{$this->restrictedImage->id()}", $build['#cache']['tags']);
  }

  /**
   * Without placeholders the build depends on the settings.
   *
   * Configuring a placeholder later then shows it on cached content.
   */
  public function testUnconfiguredDependsOnSettings(): void {
    $build = $this->alter($this->createWord(), $this->viewer);

    $this->assertArrayNotHasKey('field_thumbnail', $build);
    $this->assertContains('config:mukurtu_media.settings', $build['#cache']['tags']);
    $this->assertEmpty($build['#cache']['contexts']);
  }

}
