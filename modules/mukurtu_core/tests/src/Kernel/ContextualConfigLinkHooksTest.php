<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\Component\Utility\Html;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_core\Hook\ContextualConfigLinkHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which contextual links are marked to return to their own form.
 *
 * Calls the hook class directly, rather than rendering contextual links,
 * because enabling mukurtu_core in a Kernel test pulls in most of the profile.
 */
#[CoversClass(ContextualConfigLinkHooks::class)]
#[Group('mukurtu_core')]
class ContextualConfigLinkHooksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * Contextual link items keyed by plugin ID, as core's manager returns them.
   */
  private const ITEMS = [
    'entity.menu.edit_form' => 'entity.menu.edit_form',
    'block_configure' => 'entity.block.edit_form',
    'block_remove' => 'entity.block.delete_form',
    'entity.view.edit_form' => 'entity.view.edit_form',
    'block_content.block_edit' => 'entity.block_content.edit_form',
    'entity.node.edit_form' => 'entity.node.edit_form',
    'entity.taxonomy_term.edit_form' => 'entity.taxonomy_term.edit_form',
  ];

  /**
   * Builds an account with or without 'access contextual links'.
   */
  private function account(bool $contextual): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturnCallback(
      fn(string $permission): bool => $contextual && $permission === 'access contextual links',
    );
    return $account;
  }

  /**
   * Only the configuration edit forms are marked.
   */
  public function testMarksOnlyConfigFormLinks(): void {
    $items = [];
    $element = ['#links' => []];
    foreach (self::ITEMS as $key => $route) {
      $items[$key] = ['route_name' => $route];
      $element['#links'][Html::getClass($key)] = ['title' => $key];
    }

    (new ContextualConfigLinkHooks($this->account(FALSE)))->contextualLinksViewAlter($element, $items);

    $marked = array_keys(array_filter(
      $element['#links'],
      fn(array $link): bool => isset($link['attributes'][ContextualConfigLinkHooks::ATTRIBUTE]),
    ));
    sort($marked);
    $this->assertSame(['block-configure', 'entitymenuedit-form', 'entityviewedit-form'], $marked);
  }

  /**
   * An item with no rendered link is skipped without error.
   */
  public function testSkipsMissingLink(): void {
    $element = ['#links' => []];
    (new ContextualConfigLinkHooks($this->account(FALSE)))->contextualLinksViewAlter($element, ['block_configure' => ['route_name' => 'entity.block.edit_form']]);
    $this->assertSame([], $element['#links']);
  }

  /**
   * The script is attached only for users who see contextual links.
   */
  public function testAttachesLibraryByPermission(): void {
    $attachments = [];
    (new ContextualConfigLinkHooks($this->account(FALSE)))->pageAttachments($attachments);
    $this->assertNotContains('mukurtu_core/contextual_return_to_form', $attachments['#attached']['library'] ?? []);
    $this->assertContains('user.permissions', $attachments['#cache']['contexts']);

    $attachments = [];
    (new ContextualConfigLinkHooks($this->account(TRUE)))->pageAttachments($attachments);
    $this->assertContains('mukurtu_core/contextual_return_to_form', $attachments['#attached']['library']);
    $this->assertContains('user.permissions', $attachments['#cache']['contexts']);
  }

}
