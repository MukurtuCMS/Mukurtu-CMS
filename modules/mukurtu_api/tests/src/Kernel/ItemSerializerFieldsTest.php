<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which fields an item document holds, and their values (#2899).
 */
#[Group('mukurtu_api')]
final class ItemSerializerFieldsTest extends ProtocolFixturesKernelTestBase {

  /**
   * An open item with a value in every test field.
   */
  protected Node $item;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Sites let signed-in people see who is credited on an item.
    Role::load(RoleInterface::AUTHENTICATED_ID)->grantPermission('access user profiles')->save();
    $person = User::create(['name' => 'jane', 'status' => 1]);
    $person->save();
    $this->item = Node::create([
      'type' => 'thing',
      'title' => 'Full item',
      'status' => 1,
      'field_test_body' => [
        'value' => '<p>Hello <script>alert("x")</script><strong>world</strong></p>',
        'format' => 'basic',
      ],
      'field_test_keywords' => [$this->fixtures['open_term']],
      'field_test_rights' => ['ask'],
      'field_test_link' => [['uri' => 'https://example.com/story', 'title' => 'Story']],
      'field_test_note' => 'Not on the display',
      'field_test_people' => [$person],
    ]);
    $this->item->setSharingSetting('any');
    $this->item->setProtocols([$this->fixtures['open_protocol']]);
    $this->item->save();
    $this->fixtures['item'] = $this->item;
  }

  /**
   * The document follows the display: its fields, its order, their labels.
   */
  public function testFollowsDisplay(): void {
    [$document] = $this->document('item', $this->outsider);
    $this->assertSame('Full item', $document['title']);
    $this->assertSame('node', $document['entity_type']);
    $this->assertSame('thing', $document['bundle']);
    $this->assertSame('en', $document['langcode']);
    $this->assertSame(
      ['field_test_body', 'field_test_keywords', 'field_test_people', 'field_test_rights', 'field_test_link'],
      array_column($document['fields'], 'name'),
      'Fields follow the display order, and empty or hidden fields are left out.',
    );
    $this->assertSame('Keywords', $this->field($document, 'field_test_keywords')['label']);
    $this->assertSame('entity_reference', $this->field($document, 'field_test_keywords')['type']);
    // The title is the document's own, and the author isn't shown.
    $this->assertNull($this->field($document, 'title'));
    $this->assertNull($this->field($document, 'uid'));

    // An admin who changes the display changes the document.
    $display = EntityViewDisplay::load('node.thing.default');
    $display->setComponent('field_test_link', ['weight' => -10])
      ->removeComponent('field_test_rights')
      ->save();
    [$document] = $this->document('item', $this->outsider);
    $this->assertSame(
      ['field_test_link', 'field_test_body', 'field_test_keywords', 'field_test_people'],
      array_column($document['fields'], 'name'),
    );
  }

  /**
   * The full display is used once it's turned on, as on the site.
   */
  public function testUsesFullDisplayWhenOn(): void {
    $full = EntityViewDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => 'thing',
      'mode' => 'full',
      'status' => FALSE,
    ]);
    $full->setComponent('field_test_note', ['weight' => 0])->save();
    [$document] = $this->document('item', $this->outsider);
    $this->assertNull($this->field($document, 'field_test_note'), 'A turned-off full display is ignored.');

    $full->setStatus(TRUE)->save();
    [$document] = $this->document('item', $this->outsider);
    $this->assertSame(['field_test_note'], array_column($document['fields'], 'name'));
    $this->assertSame(['Not on the display'], $this->field($document, 'field_test_note')['value']);
  }

  /**
   * Formatted text is the filtered HTML only.
   */
  public function testFormattedTextIsFiltered(): void {
    [$document] = $this->document('item', $this->outsider);
    $body = $this->field($document, 'field_test_body');
    $this->assertSame(['<p>Hello alert("x")<strong>world</strong></p>'], $body['value']);
    $encoded = json_encode($document);
    $this->assertStringNotContainsString('script', $encoded);
    $this->assertStringNotContainsString('"basic"', $encoded, 'The text format is not sent.');
  }

  /**
   * Lists, links and references each have their own shape.
   */
  public function testValueShapes(): void {
    [$document] = $this->document('item', $this->outsider);
    $this->assertSame(
      [['value' => 'ask', 'label' => 'Ask first']],
      $this->field($document, 'field_test_rights')['value'],
    );
    $this->assertSame(
      [['url' => 'https://example.com/story', 'title' => 'Story']],
      $this->field($document, 'field_test_link')['value'],
    );
    $this->assertSame([[
      'id' => $this->fixtures['open_term']->uuid(),
      'entity_type' => 'taxonomy_term',
      'bundle' => 'keywords',
      'name' => 'Public term',
      'langcode' => 'en',
    ]], $this->field($document, 'field_test_keywords')['value']);
  }

  /**
   * Accounts appear by display name only, never by an ID (Finding 3).
   */
  public function testPeopleShowNameOnly(): void {
    [$document] = $this->document('item', $this->outsider);
    $person = User::load($this->item->get('field_test_people')->target_id);
    $this->assertSame([['name' => 'jane']], $this->field($document, 'field_test_people')['value']);
    $encoded = json_encode($document);
    $this->assertStringNotContainsString($person->uuid(), $encoded);

    // Someone who can't view profiles doesn't get the name either.
    $role = Role::load(RoleInterface::AUTHENTICATED_ID);
    $role->revokePermission('access user profiles')->save();
    [$document] = $this->document('item', $this->outsider);
    $this->assertNull($this->field($document, 'field_test_people'));
  }

  /**
   * Roles follow the site's setting, and a hidden role looks like none.
   */
  public function testRoles(): void {
    Vocabulary::create(['vid' => 'role', 'name' => 'Role'])->save();
    foreach (['field_creator', 'field_test_credit'] as $name) {
      FieldStorageConfig::create([
        'entity_type' => 'node',
        'field_name' => $name,
        'type' => 'mukurtu_entity_reference_role',
        'settings' => ['target_type' => 'taxonomy_term'],
        'cardinality' => -1,
      ])->save();
      FieldConfig::create(['entity_type' => 'node', 'bundle' => 'thing', 'field_name' => $name])->save();
      EntityViewDisplay::load('node.thing.default')->setComponent($name, ['weight' => 20])->save();
    }
    $weaver = Term::create(['vid' => 'role', 'name' => 'Weaver']);
    $weaver->save();
    $hidden = Term::create(['vid' => 'role', 'name' => 'SECRET role', 'status' => 0]);
    $hidden->save();
    $person = $this->fixtures['open_term'];
    $this->item = Node::load($this->item->id());
    $this->item->set('field_test_credit', [
      ['target_id' => $person->id(), 'role_target_id' => $weaver->id()],
      ['target_id' => $person->id(), 'role_target_id' => $hidden->id()],
      ['target_id' => $person->id()],
    ]);
    $this->item->set('field_creator', [['target_id' => $person->id(), 'role_target_id' => $weaver->id()]]);
    $this->item->save();

    // Someone who may see every term gets each role, including one that's
    // hidden from others.
    $role = Role::create(['id' => 'term_admin', 'label' => 'Term admin']);
    $role->grantPermission('administer taxonomy')->save();
    $admin = User::create(['name' => 'term-admin', 'status' => 1, 'roles' => ['term_admin']]);
    $admin->save();
    [$document, $cacheability] = $this->document('item', $admin);
    $this->assertSame(
      ['Weaver', 'SECRET role', NULL],
      array_map(fn ($value) => $value['role']['name'] ?? NULL, $this->field($document, 'field_test_credit')['value']),
    );
    $this->assertSame([
      'id' => $weaver->uuid(),
      'entity_type' => 'taxonomy_term',
      'bundle' => 'role',
      'name' => 'Weaver',
      'langcode' => 'en',
    ], $this->field($document, 'field_test_credit')['value'][0]['role']);
    // Creator roles are off until the site turns them on.
    $this->assertArrayNotHasKey('role', $this->field($document, 'field_creator')['value'][0]);
    $this->assertContains('config:mukurtu_core.person_roles', $cacheability->getCacheTags());
    $this->config('mukurtu_core.person_roles')->set('enabled_fields', ['field_creator'])->save();
    [$document] = $this->document('item', $admin);
    $this->assertSame('Weaver', $this->field($document, 'field_creator')['value'][0]['role']['name']);

    // For someone who can't see the unpublished role, it reads the same as
    // no role at all.
    [$document] = $this->document('item', $this->outsider);
    $roles = array_map(fn ($value) => $value['role'], $this->field($document, 'field_test_credit')['value']);
    $this->assertNull($roles[1]);
    $this->assertNull($roles[2]);
    $this->assertStringNotContainsString('SECRET', json_encode($document));
  }

  /**
   * Paragraphs hold their own fields, from their default display.
   */
  public function testParagraphFields(): void {
    [$document] = $this->document('open_node', $this->outsider);
    $blocks = $this->field($document, 'field_test_blocks')['value'];
    $this->assertCount(1, $blocks);
    $this->assertSame('text_block', $blocks[0]['bundle']);
    $this->assertSame('en', $blocks[0]['langcode']);
    $this->assertSame([[
      'name' => 'field_text',
      'label' => 'Text',
      'type' => 'string',
      'value' => ['Public paragraph'],
    ]], $blocks[0]['fields']);
  }

  /**
   * Media carry their file address and the site's content warnings.
   */
  public function testMediaFileAndWarnings(): void {
    $tag = Term::create(['vid' => 'keywords', 'name' => 'Ceremony']);
    $tag->save();
    $media = $this->fixtures['open_media'];
    $media->set('field_media_tags', [$tag]);
    $media->save();
    $this->config('mukurtu_content_warnings.settings')
      ->set('taxonomy_warnings', [['term' => $tag->id(), 'warning' => 'Shows a ceremony.']])
      ->save();

    [$document, $cacheability] = $this->document('open_node', $this->outsider);
    $entry = $this->field($document, 'field_test_media')['value'][0];
    $this->assertSame($media->uuid(), $entry['id']);
    $this->assertSame('Public media', $entry['name']);
    $this->assertSame('en', $entry['langcode']);
    $this->assertStringEndsWith('/system/files/open-file.txt', $entry['url']);
    $this->assertSame(['Shows a ceremony.'], $entry['content_warnings']);
    $this->assertContains('config:mukurtu_content_warnings.settings', $cacheability->getCacheTags());

    // The website shows no warnings in a view mode an admin turned them off
    // for, and the display's media view mode decides.
    EntityViewDisplay::load('node.thing.default')
      ->setComponent('field_test_media', [
        'type' => 'entity_reference_entity_view',
        'settings' => ['view_mode' => 'media_assets'],
      ])
      ->save();
    $this->config('mukurtu_content_warnings.settings')->set('warning_view_modes', ['teaser'])->save();
    [$document] = $this->document('open_node', $this->outsider);
    $this->assertSame([], $this->field($document, 'field_test_media')['value'][0]['content_warnings']);

    $this->config('mukurtu_content_warnings.settings')->set('warning_view_modes', ['media_assets'])->save();
    [$document] = $this->document('open_node', $this->outsider);
    $this->assertSame(['Shows a ceremony.'], $this->field($document, 'field_test_media')['value'][0]['content_warnings']);
  }

}
