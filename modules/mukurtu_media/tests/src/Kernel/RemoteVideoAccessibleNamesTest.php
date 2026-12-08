<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_media\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\IFrameMarkup;
use Drupal\media\OEmbed\Provider;
use Drupal\media\OEmbed\Resource;
use Drupal\mukurtu_media\Hook\MediaContextualTitleHooks;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the language and names given to remote videos.
 *
 * - The oEmbed iframe page had no language and no title (#2833).
 * - A media item's contextual links button had no name for what it
 *   configures, because core takes that name from an <h2> that media
 *   templates don't have (#2834).
 */
#[Group('mukurtu_media')]
class RemoteVideoAccessibleNamesTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'contextual',
    'field',
    'file',
    'filter',
    'geofield',
    'image',
    'key',
    'language',
    'leaflet',
    'media',
    'media_entity_soundcloud',
    'media_library',
    'node',
    'og',
    'options',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
    'mukurtu_core',
    'mukurtu_protocol',
    'mukurtu_media',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'language']);

    // mukurtu_v4 lives inside the profile, and the config install scan only
    // looks in the active profile's directories.
    $this->setInstallProfile('mukurtu');
    $this->container->get('theme_installer')->install(['mukurtu_v4']);
    $this->config('system.theme')->set('default', 'mukurtu_v4')->save();
    $this->container->get('theme.manager')->setActiveTheme(
      $this->container->get('theme.initialization')->initTheme('mukurtu_v4')
    );
  }

  /**
   * Renders the oEmbed iframe page for a resource.
   */
  protected function renderIframePage(?string $title): string {
    $provider = new Provider('YouTube', 'https://www.youtube.com', [
      ['url' => 'https://www.youtube.com/oembed'],
    ]);
    $resource = Resource::video('<iframe src="https://www.youtube.com/embed/x"></iframe>', 640, 360, $provider, $title);
    $element = [
      '#theme' => 'media_oembed_iframe',
      '#resource' => $resource,
      '#media' => IFrameMarkup::create($resource->getHtml()),
      '#placeholder_token' => 'token',
    ];
    $renderer = $this->container->get('renderer');
    return (string) $renderer->executeInRenderContext(new RenderContext(), fn () => $renderer->render($element));
  }

  /**
   * The iframe page has the content language and the resource's title.
   */
  public function testIframePageHasLanguageAndTitle(): void {
    $html = $this->renderIframePage('A video about weaving');

    $this->assertMatchesRegularExpression('/<html lang="en" dir="ltr">/', $html);
    $this->assertStringContainsString('<title>A video about weaving</title>', $html);
  }

  /**
   * Without a title from the provider, the page is named after the provider.
   */
  public function testIframePageFallsBackToProviderName(): void {
    $html = $this->renderIframePage(NULL);

    $this->assertStringContainsString('<title>YouTube</title>', $html);
  }

  /**
   * A right-to-left content language sets the page's direction.
   */
  public function testIframePageFollowsRightToLeftLanguage(): void {
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->config('system.site')->set('default_langcode', 'ar')->save();
    $this->container->get('language.default')->set(ConfigurableLanguage::load('ar'));
    $this->container->get('language_manager')->reset();

    $html = $this->renderIframePage('A video about weaving');

    $this->assertMatchesRegularExpression('/<html lang="ar" dir="rtl">/', $html);
  }

  /**
   * Returns preprocess variables for a media item, as core builds them.
   */
  protected function mediaVariables(bool $contextual_links): array {
    $media = new class() {

      /**
       * Returns the media item's name.
       */
      public function label(): string {
        return 'A video about weaving';
      }

    };
    return [
      'elements' => $contextual_links ? ['#contextual_links' => ['media' => []]] : [],
      'media' => $media,
      'attributes' => [],
    ];
  }

  /**
   * People who see contextual links get the media item's name on its region.
   */
  public function testContextualRegionIsNamedForEditors(): void {
    $this->setUpCurrentUser([], ['access contextual links']);
    $variables = $this->mediaVariables(TRUE);

    (new MediaContextualTitleHooks())->addContextualTitle($variables);

    $this->assertSame('A video about weaving', $variables['attributes']['data-mukurtu-contextual-title']);
    $this->assertContains('mukurtu_media/media-contextual-title', $variables['#attached']['library']);
    $this->assertContains('user.permissions', $variables['#cache']['contexts']);
  }

  /**
   * Visitors without contextual links get neither the name nor the script.
   */
  public function testContextualRegionIsNotNamedForVisitors(): void {
    $this->setUpCurrentUser([], ['access content']);
    $variables = $this->mediaVariables(TRUE);

    (new MediaContextualTitleHooks())->addContextualTitle($variables);

    $this->assertArrayNotHasKey('data-mukurtu-contextual-title', $variables['attributes']);
    $this->assertArrayNotHasKey('#attached', $variables);
    $this->assertContains('user.permissions', $variables['#cache']['contexts']);
  }

  /**
   * Media rendered without contextual links is left alone.
   */
  public function testMediaWithoutContextualLinksIsLeftAlone(): void {
    $this->setUpCurrentUser([], ['access contextual links']);
    $variables = $this->mediaVariables(FALSE);

    (new MediaContextualTitleHooks())->addContextualTitle($variables);

    $this->assertSame([], $variables['attributes']);
    $this->assertArrayNotHasKey('#attached', $variables);
  }

}
