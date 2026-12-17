<?php

/**
 * @file
 * Contains \Drupal\mukurtu_footer\Plugin\Block\MukurtuFooterBlock.
 */

namespace Drupal\mukurtu_footer\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Logger\LoggerChannelTrait;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Utility\Token;
use Drupal\image\ImageStyleInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the Mukurtu Footer block.
 *
 * Renders the first block_content entity of type 'mukurtu_footer'. Content
 * is edited via the standard block content UI at /admin/content/block-content.
 */
#[Block(
  id: 'mukurtu_footer',
  admin_label: new TranslatableMarkup('Mukurtu Footer'),
  category: new TranslatableMarkup('Custom'),
)]
class MukurtuFooterBlock extends BlockBase implements ContainerFactoryPluginInterface {

  use LoggerChannelTrait;

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected Token $token,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('file_url_generator'),
      $container->get('token'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function build() {
    $storage = $this->entityTypeManager->getStorage('block_content');
    $entities = $storage->loadByProperties(['type' => 'mukurtu_footer']);
    $footer = reset($entities);

    if (!$footer) {
      $this->getLogger('mukurtu_footer')->notice('No mukurtu_footer block_content entity found. Create one at /admin/content/block-content.');
      return [];
    }

    if (count($entities) > 1) {
      $this->getLogger('mukurtu_footer')->warning(
        'Multiple mukurtu_footer block_content entities found (@count). Using the first one (id: @id). Delete extras at /admin/content/block-content.',
        ['@count' => count($entities), '@id' => $footer->id()]
      );
    }

    // Resolve logo paragraph entities to renderable data.
    $logos = [];
    foreach ($footer->get('field_footer_logos') as $item) {
      $paragraph = $item->entity;
      if (!$paragraph) {
        continue;
      }
      $image_item = $paragraph->get('field_footer_logo_image')->first();
      if (!$image_item) {
        continue;
      }
      $file = $image_item->entity;
      if ($file) {
        $link_item = $paragraph->get('field_footer_logo_link')->first();
        $logos[] = [
          'url'      => $this->logoUrl($file->getFileUri()),
          'alt'      => $image_item->alt ?? '',
          'link_url' => $link_item ? $link_item->getUrl()->toString() : '',
        ];
      }
    }

    // Build social links array from paragraph entities.
    $social_links = [];
    foreach ($footer->get('field_footer_social_links') as $item) {
      $paragraph = $item->entity;
      if (!$paragraph) {
        continue;
      }
      $url_item = $paragraph->get('field_footer_social_url')->first();
      if (!$url_item || !$url_item->uri) {
        continue;
      }
      $social_links[] = [
        'platform' => $paragraph->get('field_footer_social_platform')->value ?? '',
        'url'      => $url_item->getUrl()->toString(),
        'label'    => $url_item->title ?? '',
      ];
    }

    // Build other links array.
    $other_links = [];
    foreach ($footer->get('field_footer_other_links') as $item) {
      if ($item->uri) {
        $other_links[] = [
          'url'   => $item->getUrl()->toString(),
          'label' => $item->title ?? '',
        ];
      }
    }

    // Build footer text render array.
    $text_field = [];
    $body = $footer->get('body')->first();
    if ($body && !empty($body->value)) {
      $text_field = [
        '#type'   => 'processed_text',
        '#text'   => $body->value,
        '#format' => $body->format ?? 'basic_html',
      ];
    }

    // Replace tokens in copyright at render time.
    $copyright = $footer->get('field_footer_copyright')->value ?? '';
    if ($copyright) {
      $copyright = $this->token->replace($copyright, [], ['clear' => TRUE]);
    }

    // Collect cache tags from paragraph entities so that editing a logo or
    // social link invalidates the render cache without touching the parent.
    $paragraph_tags = [];
    foreach (['field_footer_logos', 'field_footer_social_links'] as $field_name) {
      foreach ($footer->get($field_name) as $item) {
        if ($item->entity) {
          $paragraph_tags = array_merge($paragraph_tags, $item->entity->getCacheTags());
        }
      }
    }

    return [
      '#theme'                 => 'mukurtu_footer',
      '#text_field'            => $text_field,
      '#logos'                 => $logos,
      '#social_links'          => $social_links,
      '#other_links'           => $other_links,
      '#contact_email_text'    => $footer->get('field_footer_contact_email_label')->value ?? '',
      '#contact_email_address' => $footer->get('field_footer_contact_email')->value ?? '',
      '#copyright_message'     => $copyright,
      '#cache'                 => [
        // block_content_list ensures the cache is invalidated if a new footer
        // entity is created while an old render (including an empty one) is
        // still cached. The entity and paragraph tags handle edit invalidation.
        'tags' => array_merge(
          ['block_content_list'],
          $footer->getCacheTags(),
          $paragraph_tags,
        ),
      ],
    ];
  }

  /**
   * Returns a logo's URL, resized when the image can be.
   *
   * Logos show at up to 150px tall, so a 900px-wide copy stays sharp on
   * high-density screens. SVG logos, and sites without the style, keep the
   * original file.
   */
  protected function logoUrl(string $uri): string {
    $style = $this->entityTypeManager->getStorage('image_style')->load('large_900px');
    if ($style instanceof ImageStyleInterface && $style->supportsUri($uri)) {
      return $this->fileUrlGenerator->transformRelative($style->buildUrl($uri));
    }
    return $this->fileUrlGenerator->generateString($uri);
  }

}
