<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_import\Kernel;

use Drupal\mukurtu_protocol\Entity\Protocol;
use Drupal\mukurtu_protocol\Entity\ProtocolInterface;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\og\Entity\OgRole;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that an import can't add protocols the importer can't apply.
 *
 * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/2947
 */
#[Group('mukurtu_import')]
class ImportProtocolApplyAccessTest extends MukurtuImportTestBase {

  /**
   * An open protocol in the importer's community, with no role for them.
   */
  protected ProtocolInterface $openProtocol;

  /**
   * A strict protocol in the importer's community, with no role for them.
   */
  protected ProtocolInterface $strictProtocol;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->openProtocol = $this->createProtocol('Open Protocol', 'open');
    $this->strictProtocol = $this->createProtocol('Strict Protocol', 'strict');

    // OG checks node edits with "edit any <bundle> content", which the base
    // class's steward role doesn't have.
    OgRole::load('protocol-protocol-protocol_steward')
      ->grantPermission('edit any protocol_aware_content content')
      ->save();

    // The base class's user is uid 1, which skips every access check. Import
    // as a steward of the base protocol who can view the community but has
    // no role in the two protocols above.
    $importer = $this->createUser();
    $importer->save();
    $this->community->addMember($importer);
    $this->protocol->addMember($importer, ['protocol_steward']);
    $this->currentUser = $importer;
    $this->setCurrentUser($importer);
  }

  /**
   * Creates a protocol in the base community.
   */
  protected function createProtocol(string $name, string $access_mode): ProtocolInterface {
    $protocol = Protocol::create([
      'name' => $name,
      'field_communities' => [$this->community->id()],
      'field_access_mode' => $access_mode,
    ]);
    $protocol->save();
    return $protocol;
  }

  /**
   * Imports one row, returning the error messages.
   *
   * @param string[] $targets
   *   The destination field for each column.
   * @param array $row
   *   The row's values.
   */
  protected function importRow(array $targets, array $row): string {
    // A "/" in a source column name reads as a nested path, so the CSV
    // columns get plain names.
    $columns = [];
    $mapping = [];
    foreach ($targets as $target) {
      $column = str_replace('/', ' ', $target);
      $columns[] = $column;
      $mapping[] = ['target' => $target, 'source' => $column];
    }
    $this->importCsvFile($this->createCsvFile([$columns, $row]), $mapping);
    $messages = [];
    foreach ($this->lastMigration->getIdMap()->getMessages() as $message) {
      $messages[] = $message->message;
    }
    return implode("\n", $messages);
  }

  /**
   * Counts items with the given title.
   */
  protected function countItems(string $title): int {
    return (int) \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('title', $title)->count()->execute();
  }

  /**
   * A new item fails if it names a protocol the importer can't apply.
   */
  public function testNewItemWithUnapplicableProtocolFails(): void {
    $protocols = implode(';', [$this->protocol->id(), $this->openProtocol->id(), $this->strictProtocol->id()]);
    $messages = $this->importRow(
      ['title', 'field_cultural_protocols/protocols', 'field_cultural_protocols/sharing_setting'],
      ['New Item', $protocols, 'any'],
    );

    $this->assertSame(0, $this->countItems('New Item'));
    $this->assertStringContainsString(sprintf(
      "You can't apply these cultural protocols: Open Protocol (ID %s), ID %s. Remove them from this row, or ask a protocol steward to give you a role in them.",
      $this->openProtocol->id(),
      $this->strictProtocol->id(),
    ), $messages);
    // The strict protocol's name isn't revealed to someone who can't view it.
    $this->assertStringNotContainsString('Strict Protocol', $messages);
    // The protocol error replaces the generic community reference error.
    $this->assertStringNotContainsString('cannot be referenced', $messages);
  }

  /**
   * A new item still imports with protocols the importer can apply.
   */
  public function testNewItemWithApplicableProtocolImports(): void {
    $messages = $this->importRow(
      ['title', 'field_cultural_protocols/protocols', 'field_cultural_protocols/sharing_setting'],
      ['Allowed Item', (string) $this->protocol->id(), 'any'],
    );

    $this->assertSame('', $messages);
    $this->assertSame(1, $this->countItems('Allowed Item'));
  }

  /**
   * Protocols already on an item don't block an update.
   */
  public function testExistingProtocolsDoNotBlockUpdate(): void {
    $this->setCurrentUser($this->container->get('entity_type.manager')->getStorage('user')->load(1));
    $node = Node::create([
      'title' => 'Shared Item',
      'type' => 'protocol_aware_content',
      'status' => TRUE,
    ]);
    $node->setSharingSetting('any');
    $node->setProtocols([$this->protocol, $this->openProtocol]);
    $node->save();
    $this->setCurrentUser($this->currentUser);

    $protocols = implode(';', [$this->protocol->id(), $this->openProtocol->id()]);
    $messages = $this->importRow(
      ['nid', 'title', 'field_cultural_protocols/protocols', 'field_cultural_protocols/sharing_setting'],
      [$node->id(), 'Shared Item Renamed', $protocols, 'any'],
    );

    $this->assertSame('', $messages);
    $updated = Node::load($node->id());
    $this->assertInstanceOf(NodeInterface::class, $updated);
    $this->assertSame('Shared Item Renamed', $updated->getTitle());
    $this->assertEqualsCanonicalizing(
      [(string) $this->protocol->id(), (string) $this->openProtocol->id()],
      array_map('strval', $updated->getProtocols()),
    );
  }

  /**
   * An update fails if it adds a protocol the importer can't apply.
   */
  public function testUpdateAddingUnapplicableProtocolFails(): void {
    $node = Node::create([
      'title' => 'Steward Item',
      'type' => 'protocol_aware_content',
      'status' => TRUE,
      'uid' => $this->currentUser->id(),
    ]);
    $node->setSharingSetting('any');
    $node->setProtocols([$this->protocol]);
    $node->save();

    $protocols = implode(';', [$this->protocol->id(), $this->strictProtocol->id()]);
    $messages = $this->importRow(
      ['nid', 'title', 'field_cultural_protocols/protocols', 'field_cultural_protocols/sharing_setting'],
      [$node->id(), 'Steward Item Renamed', $protocols, 'any'],
    );

    $this->assertStringContainsString(sprintf("You can't apply these cultural protocols: ID %s.", $this->strictProtocol->id()), $messages);
    $this->assertSame('Steward Item', Node::load($node->id())->getTitle());
  }

}
