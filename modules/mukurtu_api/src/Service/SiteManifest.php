<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\Exception\UnknownExtensionException;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ProfileExtensionList;
use Drupal\Core\Extension\ThemeSettingsProvider;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Url;
use Drupal\mukurtu_api\Device\SignInSetup;
use Drupal\mukurtu_api\Routing\ApiRoutes;
use Drupal\mukurtu_design\DesignPalette;
use Symfony\Component\HttpFoundation\Request;

/**
 * Builds the public description of the site that apps read before sign-in.
 *
 * Everything here is already public on the site's own pages, so it never
 * includes anything that needs a sign-in.
 */
final class SiteManifest {

  /**
   * Version of this manifest's shape. Bump it when a key changes meaning.
   */
  const API_VERSION = 0;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected LanguageManagerInterface $languageManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected ThemeSettingsProvider $themeSettings,
    protected ProfileExtensionList $profileList,
    protected string $jsonApiBasePath,
  ) {}

  /**
   * Builds the manifest data.
   *
   * @return array{0: array, 1: \Drupal\Core\Cache\CacheableMetadata}
   *   The manifest data and its cacheability.
   */
  public function build(Request $request): array {
    $cacheability = new CacheableMetadata();
    $cacheability->addCacheContexts(['languages:language_interface', 'url.site']);

    $site = $this->configFactory->get('system.site');
    $design = $this->configFactory->get(DesignPalette::SETTINGS);
    $themeConfig = $this->configFactory->get('system.theme');
    $theme = (string) $themeConfig->get('default');
    $cacheability->addCacheableDependency($site)
      ->addCacheableDependency($design)
      ->addCacheableDependency($themeConfig)
      ->addCacheableDependency($this->configFactory->get('system.theme.global'))
      ->addCacheableDependency($this->configFactory->get("$theme.settings"));

    $default = $this->languageManager->getDefaultLanguage()->getId();
    $languages = [];
    foreach ($this->languageManager->getLanguages() as $language) {
      $languages[] = [
        'id' => $language->getId(),
        'name' => $language->getName(),
        'direction' => $language->getDirection(),
        'default' => $language->getId() === $default,
      ];
    }
    $cacheability->addCacheTags(['config:configurable_language_list']);

    $data = [
      'api' => ['version' => self::API_VERSION],
      'mukurtu_version' => $this->mukurtuVersion(),
      'name' => (string) $site->get('name'),
      'slogan' => (string) $site->get('slogan'),
      'logo' => $this->absoluteUrl($request, $this->themeSettings->getSetting('logo.url', $theme)),
      'palette' => $design->get('palette'),
      'colors' => $design->get('colors') ?? [],
      'languages' => $languages,
      'capabilities' => [
        'jsonapi' => $this->moduleHandler->moduleExists('jsonapi'),
        // The app's read endpoints, under the JSON:API base path.
        'endpoints' => [
          'items' => $this->absoluteUrl($request, $this->apiPath('/items')),
          'collections' => $this->absoluteUrl($request, $this->apiPath('/collections')),
          'search' => $this->absoluteUrl($request, $this->apiPath('/search')),
          'devices' => $this->absoluteUrl($request, $this->apiPath('/devices')),
        ],
        // OAuth 2 authorization code with PKCE, as the shared app.
        'sign_in' => [
          'authorize' => $this->routeUrl('oauth2_token.authorize', $cacheability),
          'token' => $this->routeUrl('oauth2_token.token', $cacheability),
          'client_id' => SignInSetup::CLIENT_ID,
          'scope' => SignInSetup::SCOPE,
        ],
      ],
    ];

    return [$data, $cacheability];
  }

  /**
   * Turns a root-relative URL into an absolute one, so apps can fetch it.
   */
  public function absoluteUrl(Request $request, mixed $url): ?string {
    if (!is_string($url) || $url === '') {
      return NULL;
    }
    if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
      return $request->getSchemeAndHttpHost() . $url;
    }
    return $url;
  }

  /**
   * Gets a route's absolute URL.
   */
  private function routeUrl(string $route, CacheableMetadata $cacheability): string {
    $url = Url::fromRoute($route, [], ['absolute' => TRUE])->toString(TRUE);
    $cacheability->addCacheableDependency($url);
    return $url->getGeneratedUrl();
  }

  /**
   * Gets a path under version 1 of the API.
   */
  private function apiPath(string $path): string {
    $base = '/' . trim($this->jsonApiBasePath, '/');
    return str_replace('/%jsonapi%', $base, ApiRoutes::PREFIX) . $path;
  }

  /**
   * Gets the Mukurtu version, such as "4.0.10" or "4.x-dev".
   *
   * @return string
   *   The first line of the profile's VERSION.md, or an empty string.
   */
  private function mukurtuVersion(): string {
    try {
      $path = $this->profileList->getPath('mukurtu') . '/VERSION.md';
    }
    catch (UnknownExtensionException) {
      return '';
    }
    $version = '';
    if (file_exists($path) && ($file = fopen($path, 'r'))) {
      $version = trim((string) fgets($file));
      fclose($file);
    }
    return $version;
  }

}
