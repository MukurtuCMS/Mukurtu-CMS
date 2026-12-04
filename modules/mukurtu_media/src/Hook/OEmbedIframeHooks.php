<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\OrderAfter;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Template\Attribute;
use Drupal\media\IFrameMarkup;
use Drupal\media\OEmbed\Resource;

/**
 * Hook implementations for the oEmbed iframe page.
 */
final class OEmbedIframeHooks {

  /**
   * Implements hook_preprocess_HOOK() for media-oembed-iframe.html.twig.
   *
   * A module may implement a preprocess hook only once, so this runs both
   * changes to the iframe page.
   */
  #[Hook('preprocess_media_oembed_iframe', order: new OrderAfter(['blazy']))]
  public function preprocessMediaOembedIframe(array &$variables): void {
    $this->moveParametersBeforeStartTime($variables);
    $this->addDocumentLanguageAndTitle($variables);
  }

  /**
   * Keeps a Vimeo start time at the end of the player src.
   *
   * MukurtuResourceFetcher puts a Vimeo segment's start time on the player
   * src as a #t= fragment. When Blazy opens a video in a lightbox, its own
   * preprocess appends autoplay=1 to the end of the src, which lands inside
   * that fragment, so the player never sees it. This moves anything after
   * the #t= value back into the query string, ahead of the fragment.
   *
   * @see \Drupal\mukurtu_media\OEmbed\MukurtuResourceFetcher::applyVimeoSegment()
   * @see \Drupal\blazy\Hook\ThemeHooks::preprocessMediaOembedIframe()
   */
  public function moveParametersBeforeStartTime(array &$variables): void {
    if (empty($variables['media'])) {
      return;
    }
    $media = (string) $variables['media'];
    $fixed = preg_replace_callback(
      '/src="([^"#]+)#(t=\d+s)(&amp;|&)([^"]+)"/',
      function (array $matches): string {
        [, $base, $time, $separator, $params] = $matches;
        $query_separator = str_contains($base, '?') ? $separator : '?';
        return 'src="' . $base . $query_separator . $params . '#' . $time . '"';
      },
      $media
    );
    if ($fixed !== NULL && $fixed !== $media) {
      $variables['media'] = IFrameMarkup::create($fixed);
    }
  }

  /**
   * Gives the iframe page a language and a title.
   *
   * The iframe page is a document of its own, and core's template gives it
   * no language and no title (WCAG 3.1.1, 2.4.2, #2833). This passes the
   * content language and the resource's title, or its provider's name when
   * it has none, to mukurtu_v4's copy of the template.
   *
   * @see https://www.drupal.org/project/drupal/issues/3593533
   */
  public function addDocumentLanguageAndTitle(array &$variables): void {
    $language = \Drupal::languageManager()->getCurrentLanguage(LanguageInterface::TYPE_CONTENT);
    $variables['html_attributes'] = new Attribute([
      'lang' => $language->getId(),
      'dir' => $language->getDirection(),
    ]);
    $variables['#cache']['contexts'][] = 'languages:' . LanguageInterface::TYPE_CONTENT;

    $resource = $variables['resource'] ?? NULL;
    $variables['document_title'] = $resource instanceof Resource
      ? ($resource->getTitle() ?: $resource->getProvider()->getName())
      : '';
  }

}
