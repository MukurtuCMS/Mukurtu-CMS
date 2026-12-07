<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media\Plugin\QueueWorker;

use Drupal\Component\Utility\Environment;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mukurtu_media\ModelConversion\ThreeDModelConversion;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Converts a 3D model to GLB, if that didn't finish after it was saved.
 *
 * Filled by ThreeDModelConversion::schedule(). Usually the model is already
 * converted by the time cron runs, and this does nothing.
 */
#[QueueWorker(
  id: ThreeDModelConversion::QUEUE,
  title: new TranslatableMarkup('3D model conversion'),
  cron: ['time' => 60],
)]
class ThreeDModelConversionWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected ThreeDModelConversion $conversion,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('mukurtu_media.3d_model_conversion'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    // A large model can take longer than cron's own limit allows.
    Environment::setTimeLimit(600);
    $this->conversion->convert((int) $data['id']);
  }

}
