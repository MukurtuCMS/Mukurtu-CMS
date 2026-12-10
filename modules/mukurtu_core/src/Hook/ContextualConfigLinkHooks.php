<?php

declare(strict_types=1);

namespace Drupal\mukurtu_core\Hook;

use Drupal\Component\Utility\Html;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;

/**
 * Drops the destination from configuration-form contextual links.
 *
 * Core's contextual.js adds ?destination=<current page> to every contextual
 * (pencil) link, so saving the menu form from the front end lands the user
 * back on that page instead of the form. This marks the configuration-form
 * links, and contextual-config-links.js removes their destination, so each
 * form redirects as it does from the admin pages: the menu and View forms
 * reload, and the block form goes to Block layout. Removing the destination,
 * rather than pointing it at the form, also keeps it off the form's own
 * Delete link and the View form's Cancel button. Content edit and delete
 * links keep core's behavior.
 */
class ContextualConfigLinkHooks {

  /**
   * The data attribute that marks a link to drop the destination from.
   */
  public const ATTRIBUTE = 'data-mukurtu-drop-destination';

  /**
   * Routes of configuration forms whose contextual links drop the destination.
   */
  public const ROUTES = [
    'entity.menu.edit_form',
    'entity.block.edit_form',
    'entity.view.edit_form',
  ];

  /**
   * Constructs the hook implementations.
   */
  public function __construct(
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Implements hook_contextual_links_view_alter().
   *
   * The links are keyed the same way ContextualLinks::preRenderLinks() keys
   * them, by the HTML class form of each item's plugin ID.
   *
   * @see \Drupal\contextual\Element\ContextualLinks::preRenderLinks()
   */
  #[Hook('contextual_links_view_alter')]
  public function contextualLinksViewAlter(array &$element, array $items): void {
    foreach ($items as $key => $item) {
      if (!in_array($item['route_name'] ?? '', self::ROUTES, TRUE)) {
        continue;
      }
      $class = Html::getClass($key);
      if (isset($element['#links'][$class])) {
        $element['#links'][$class]['attributes'][self::ATTRIBUTE] = '';
      }
    }
  }

  /**
   * Implements hook_page_attachments().
   *
   * Contextual links are rendered by the /contextual/render AJAX endpoint,
   * which doesn't return #attached libraries, so the script goes on the page.
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $attachments['#cache']['contexts'][] = 'user.permissions';
    if ($this->currentUser->hasPermission('access contextual links')) {
      $attachments['#attached']['library'][] = 'mukurtu_core/contextual_config_links';
    }
  }

}
