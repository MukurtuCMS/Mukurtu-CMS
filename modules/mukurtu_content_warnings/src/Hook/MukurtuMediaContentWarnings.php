<?php

declare(strict_types=1);

namespace Drupal\mukurtu_content_warnings\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\AdminContext;
use Drupal\mukurtu_content_warnings\MediaContentWarnings;
use Drupal\mukurtu_core\Entity\PeopleInterface;

/**
 * Adds media content warnings to media entities.
 */
class MukurtuMediaContentWarnings {

  /**
   * Constructs a new MukurtuMediaContentWarnings object.
   *
   * @param \Drupal\Core\Routing\AdminContext $adminContext
   *   The admin context.
   * @param \Drupal\mukurtu_content_warnings\MediaContentWarnings $contentWarnings
   *   Works out which warnings apply.
   */
  public function __construct(
    protected AdminContext $adminContext,
    protected MediaContentWarnings $contentWarnings,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_view_alter().
   */
  #[Hook('media_view_alter')]
  public function mediaViewAlter(array &$build, EntityInterface $entity, EntityViewDisplayInterface $display): void {
    if (!$entity instanceof PeopleInterface) {
      return;
    }
    // If this is an admin route, or the view mode is either token or
    // media_library, don't display the content warnings.
    if ($this->adminContext->isAdminRoute() || in_array($display->getMode(), [
      'token',
      'media_library',
    ])) {
      return;
    }
    $cacheability = CacheableMetadata::createFromRenderArray($build);
    $applies = $this->contentWarnings->appliesToViewMode((string) $build['#view_mode'], $cacheability);
    $cacheability->applyTo($build);
    if (!$applies) {
      return;
    }
    $build['media_content_warnings'] = $this->buildMediaContentWarnings($entity);
  }

  /**
   * Implements template_preprocess_mukurtu_content_warnings().
   */
  #[Hook('preprocess_mukurtu_content_warnings')]
  public function preprocessMukurtuContentWarnings(&$variables): void {
    $variables['#attached']['library'][] = 'mukurtu_content_warnings/content-warnings';
  }

  /**
   * Build a render array of media content warnings for the given entity.
   *
   * @param \Drupal\mukurtu_core\Entity\PeopleInterface $entity
   *   A content entity that has people associated with it.
   *
   * @return array
   *   Render array of media content warnings.
   */
  protected function buildMediaContentWarnings(PeopleInterface $entity): array {
    $build = [];
    $cacheability = new CacheableMetadata();
    $warnings = $this->contentWarnings->getWarnings($entity, $cacheability);
    $cacheability->applyTo($build);
    if (empty($warnings)) {
      return $build;
    }
    return array_merge($build, [
      '#theme' => 'mukurtu_content_warnings',
      '#media' => $entity,
      '#warnings' => array_map(fn(string $warning) => [
        '#theme' => 'mukurtu_content_warning',
        '#warning' => $warning,
      ], $warnings),
    ]);
  }

}
