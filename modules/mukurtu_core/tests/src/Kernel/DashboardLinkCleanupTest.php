<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the shipped dashboard's sections and links (#1787, #2057).
 *
 * Asserts the end state directly, against the shipped dashboard config and the
 * *.links.menu.yml files that populate it:
 * - Security is ordered before Site information, and the columns are balanced.
 * - Site settings is split into "Publication tools" and "Local Contexts".
 * - A "Notifications & Review" section exists, holding comment review, the
 *   review queue, pending submissions and notifications.
 * - The Configure Community/Protocol Permissions links are gone, while the
 *   route one of them pointed at still exists.
 * - The Visitors "Analytics" and "Visitor settings" links are present.
 * - The Multilingual section has no duplicate "Manage site languages".
 *
 * The update hooks that produced this state were removed in 4.0.1, along with
 * the tests that ran them. What remains is worth keeping because a dashboard
 * with a missing or misplaced section still renders fine, so nothing else would
 * catch it.
 */
#[Group('mukurtu_core')]
class DashboardLinkCleanupTest extends KernelTestBase {
  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    // Required so the "administer comments" permission is registered --
    // Role::calculateDependencies() silently strips any permission not
    // defined by an enabled module.
    'comment',
  ];

  /**
   * The hook writes a partial dashboards config fixture, not full schema data.
   *
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * The uuids the shipped dashboard config uses for the two reordered blocks.
   */
  protected const SECURITY_UUID = '3f8b6c1a-2e4d-4a9f-9c7b-5d1e8a2f6b3c';
  protected const SITE_INFO_UUID = '7ea8f4fe-f816-4b62-80ed-597ea6d8d39a';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_core');
    require_once $module_path . '/mukurtu_core.install';
  }

  /**
   * Reads a menu links YAML file for the given module.
   */
  protected function menuLinks(string $module): array {
    $path = \Drupal::service('extension.list.module')->getPath($module);
    return Yaml::parseFile(\Drupal::root() . "/$path/$module.links.menu.yml") ?? [];
  }

  /**
   * The render order of a dashboard menu, from every module's *.links.menu.yml.
   *
   * Mirrors how system_menu_block sorts: by weight, then by title. Dynamic
   * links added in hook_menu_links_discovered_alter() are not included.
   *
   * @return string[]
   *   Link titles in render order.
   */
  protected function dashboardMenuOrder(string $menu_name): array {
    $root = \Drupal::root();
    $items = [];
    foreach (glob($root . '/' . dirname(\Drupal::service('extension.list.module')->getPath('mukurtu_core'), 1) . '/*/*.links.menu.yml') as $file) {
      foreach (Yaml::parseFile($file) ?? [] as $link) {
        if (($link['menu_name'] ?? NULL) === $menu_name) {
          $items[] = [(int) ($link['weight'] ?? 0), (string) ($link['title'] ?? '')];
        }
      }
    }
    usort($items, static fn(array $a, array $b): int => [$a[0], mb_strtolower($a[1])] <=> [$b[0], mb_strtolower($b[1])]);
    return array_map(static fn(array $i): string => $i[1], $items);
  }

  /**
   * The shipped dashboard config orders Security before Site information in the
   * Right column, so a fresh install matches the rebalanced layout (#1787).
   */
  public function testShippedDashboardConfigOrdersSecurityBeforeSiteInfo(): void {
    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_core');
    $profile_path = \Drupal::root() . '/' . dirname($module_path, 2);
    $data = Yaml::parseFile($profile_path . '/config/install/dashboards.dashboard.mukurtu_dashboard.yml');
    $components = $data['sections'][0]['components'];
    $this->assertSame('three', $components[self::SECURITY_UUID]['region']);
    $this->assertSame('three', $components[self::SITE_INFO_UUID]['region']);
    $this->assertLessThan(
      $components[self::SITE_INFO_UUID]['weight'],
      $components[self::SECURITY_UUID]['weight'],
    );
  }

  /**
   * The Configure Community/Protocol Permissions links are removed (#1787).
   */
  public function testPermissionLinksRemoved(): void {
    $links = $this->menuLinks('mukurtu_protocol');
    $this->assertArrayNotHasKey('mukurtu_protocol.config_community_permissions', $links);
    $this->assertArrayNotHasKey('mukurtu_protocol.config_protocol_permissions', $links);
  }

  /**
   * The shared route the removed links used is still defined (#1787): only the
   * menu links go away, the OG permissions form stays reachable.
   */
  public function testPermissionsOverviewRouteStillExists(): void {
    $path = \Drupal::service('extension.list.module')->getPath('mukurtu_protocol');
    $routes = Yaml::parseFile(\Drupal::root() . '/' . $path . '/mukurtu_protocol.routing.yml');
    $this->assertArrayHasKey('mukurtu_protocol.permissions_overview', $routes);
  }

  /**
   * The Visitors dashboard links land in the Site settings section (#2057).
   */
  public function testVisitorsLinksAddedToSiteSettings(): void {
    $links = $this->menuLinks('mukurtu_core');

    foreach (['mukurtu_core.visitors_analytics' => 'visitors.index', 'mukurtu_core.visitors_settings' => 'visitors.settings'] as $id => $route_name) {
      $this->assertArrayHasKey($id, $links);
      $this->assertSame($route_name, $links[$id]['route_name']);
      $this->assertSame('dashboard-site-settings', $links[$id]['menu_name']);
      $this->assertSame('mukurtu_dashboard', $links[$id]['parent']);
    }
  }

  /**
   * The Multilingual section has exactly one "Manage site languages" link, and
   * it points at the languages overview page (#1787 part 3).
   */
  public function testMultilingualSectionHasNoDuplicateLanguagesLink(): void {
    $links = $this->menuLinks('mukurtu_multilingual');

    $languages_links = array_filter($links, static fn(array $link): bool => ($link['title'] ?? '') === 'Manage site languages');
    $this->assertCount(1, $languages_links);

    $link = reset($languages_links);
    $this->assertSame('internal:/admin/config/regional/language', $link['url']);
    $this->assertArrayNotHasKey('entity.configurable_language.edit_form', $links);
  }

  /**
   * The shipped dashboard config carries the Publication tools / Local Contexts
   * section blocks for fresh installs (#1787).
   */
  public function testShippedDashboardConfigHasNewSectionBlocks(): void {
    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_core');
    $profile_path = \Drupal::root() . '/' . dirname($module_path, 2);
    $data = Yaml::parseFile($profile_path . '/config/install/dashboards.dashboard.mukurtu_dashboard.yml');

    $placement = [];
    foreach ($data['sections'][0]['components'] as $component) {
      $placement[$component['configuration']['id']] = [$component['region'], $component['weight']];
    }
    // Rebalanced homes: Local Contexts in Left, Publication tools in Middle.
    $this->assertSame(['one', 6], $placement['system_menu_block:dashboard-local-contexts']);
    $this->assertSame(['two', 5], $placement['system_menu_block:dashboard-publication-tools']);

    foreach (['dashboard-publication-tools' => 'Publication tools', 'dashboard-local-contexts' => 'Local Contexts'] as $id => $label) {
      $menu = Yaml::parseFile($profile_path . "/config/install/system.menu.$id.yml");
      $this->assertSame($id, $menu['id']);
      $this->assertSame($label, $menu['label']);
    }
  }

  /**
   * Publication-tools links (workflow settings, submission forms, and
   * site-wide comment settings) point at the new menu (#1787, #2090).
   */
  public function testPublicationToolsLinksMoved(): void {
    $expected = [
      'mukurtu_workflows' => ['mukurtu_workflows.settings'],
      'mukurtu_submissions' => ['entity.mukurtu_submission_settings.collection'],
      'mukurtu_protocol' => ['mukurtu_protocol.comment_settings'],
    ];
    foreach ($expected as $module => $ids) {
      $links = $this->menuLinks($module);
      foreach ($ids as $id) {
        $this->assertArrayHasKey($id, $links);
        $this->assertSame('dashboard-publication-tools', $links[$id]['menu_name']);
      }
    }
  }

  /**
   * The review/notification links land in the new "Notifications & Review"
   * section, and the new "Comment reviews" / "Protocol comment reviews"
   * links exist and point at the right routes (#2090).
   */
  public function testNotificationsAndReviewLinksMoved(): void {
    $expected = [
      'mukurtu_protocol' => [
        'mukurtu_protocol.comment_admin' => 'comment.admin',
        'mukurtu_protocol.my_unapproved_comments' => 'mukurtu_protocol.my_unapproved_comments',
      ],
      'mukurtu_workflows' => [
        'mukurtu_workflows.review_queue' => 'view.mukurtu_workflow_overview.review_queue',
      ],
      'mukurtu_submissions' => [
        'mukurtu_submissions.pending_queue' => 'view.mukurtu_pending_submissions.page',
      ],
      'mukurtu_notifications' => [
        'mukurtu_notifications.my_notifications' => 'view.mukurtu_message_log.mukurtu_notifications_page',
        'mukurtu_notifications.all_notifications' => 'view.mukurtu_message_log.mukurtu_notifications_admin_page',
      ],
    ];
    foreach ($expected as $module => $ids) {
      $links = $this->menuLinks($module);
      foreach ($ids as $id => $route_name) {
        $this->assertArrayHasKey($id, $links);
        $this->assertSame('dashboard-notifications-review', $links[$id]['menu_name']);
        $this->assertSame('mukurtu_dashboard', $links[$id]['parent']);
        $this->assertSame($route_name, $links[$id]['route_name']);
      }
    }
  }

  /**
   * All three Local Contexts links move to the new Local Contexts menu (#1787).
   */
  public function testLocalContextsLinksMoved(): void {
    $links = $this->menuLinks('mukurtu_local_contexts');
    $this->assertNotEmpty($links);
    foreach ($links as $link) {
      $this->assertSame('dashboard-local-contexts', $link['menu_name']);
    }
  }

  /**
   * The shipped dashboard config spreads blocks across the three columns per the
   * rebalanced layout: Left = content & community, Middle = editorial & data,
   * Right = site administration (#1787).
   */
  public function testShippedDashboardColumnsAreBalanced(): void {
    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_core');
    $profile_path = \Drupal::root() . '/' . dirname($module_path, 2);
    $data = Yaml::parseFile($profile_path . '/config/install/dashboards.dashboard.mukurtu_dashboard.yml');

    $regions = ['one' => [], 'two' => [], 'three' => []];
    foreach ($data['sections'][0]['components'] as $component) {
      $regions[$component['region']][$component['configuration']['id']] = $component['weight'];
    }

    $this->assertEqualsCanonicalizing([
      'system_menu_block:dashboard-3Cs',
      'system_menu_block:dashboard-users',
      'system_menu_block:dashboard-content',
      'system_menu_block:dashboard-media',
      'system_menu_block:dashboard-taxonomies',
      'system_menu_block:dashboard-local-contexts',
    ], array_keys($regions['one']));

    $this->assertEqualsCanonicalizing([
      'mukurtu_setup_checklist',
      'views_block:content_recent-block_1',
      'system_menu_block:dashboard-roundtrip',
      'system_menu_block:dashboard-content-settings',
      'system_menu_block:dashboard-publication-tools',
      'system_menu_block:dashboard-multilingual',
      'system_menu_block:dashboard-migration',
    ], array_keys($regions['two']));

    $this->assertEqualsCanonicalizing([
      'system_menu_block:dashboard-my-account',
      'system_menu_block:dashboard-notifications-review',
      'system_menu_block:dashboard-look-feel',
      'system_menu_block:dashboard-site-settings',
      'system_menu_block:dashboard-security',
      'system_menu_block:dashboard-site-info',
    ], array_keys($regions['three']));

    // Weights within each column are unique so ordering is deterministic.
    foreach ($regions as $blocks) {
      $this->assertSame(array_values($blocks), array_unique(array_values($blocks)));
    }

    // Roundtrip sits directly below Recent Content, above the one-time
    // setup sections (Content settings, Publication tools, Multilingual)
    // and above Migration.
    $this->assertLessThan(
      $regions['two']['system_menu_block:dashboard-roundtrip'],
      $regions['two']['views_block:content_recent-block_1'],
    );
    foreach ([
      'system_menu_block:dashboard-content-settings',
      'system_menu_block:dashboard-publication-tools',
      'system_menu_block:dashboard-multilingual',
      'system_menu_block:dashboard-migration',
    ] as $id) {
      $this->assertLessThan($regions['two'][$id], $regions['two']['system_menu_block:dashboard-roundtrip']);
    }
  }

  /**
   * Links within each dashboard section render in the curated order (#1787).
   * Dynamic links (Landing Page, Mukurtu Version) are appended by
   * hook_menu_links_discovered_alter() and are not asserted here.
   */
  public function testLinkOrderWithinBlocks(): void {
    $expected = [
      'dashboard-3Cs' => [
        'Manage communities and cultural protocols',
        'Community organization',
        'Add a community',
        'Add a cultural protocol',
        'Manage categories',
      ],
      'dashboard-users' => [
        'Manage users',
        'Add user',
        'Create user with community membership',
        'Manage user settings and registration',
      ],
      'dashboard-content' => [
        'Manage Content',
        'Bulk edit content',
        'Add collection',
        'Add dictionary word',
        'Add digital heritage item',
        'Add person record',
        'Add place record',
        'Add word list',
      ],
      'dashboard-media' => [
        'Manage Media',
        'Bulk edit media',
        'Add Media',
        'Manage media tags',
        'Media download settings',
        'Media content warnings',
        'Default media thumbnails',
        'Media settings',
      ],
      'dashboard-local-contexts' => [
        'Manage site-wide Local Contexts projects',
        'View site-wide Local Contexts projects',
        'Remap Legacy Projects',
      ],
      'dashboard-publication-tools' => [
        'Publishing workflow',
        'Submission Forms',
        'Site-wide comment settings',
      ],
      'dashboard-notifications-review' => [
        'Comment reviews',
        'Protocol comment reviews',
        'Protocol comments',
        'Review queue',
        'Pending Submissions',
        'My notifications',
        'All notifications',
      ],
      'dashboard-multilingual' => [
        'Enable multilingual',
        'Manage site languages',
        'Configure content translation',
        'Translate configuration',
        'Translate interface',
        'Translation status',
      ],
      'dashboard-roundtrip' => [
        'Export Lists',
        'Export Taxonomy',
        'Export Settings',
        'Import',
        'Import Logs',
        'Import format information',
        'Manage Import Templates',
      ],
      'dashboard-look-feel' => [
        'Access Denied Page',
        'Change logo',
        'Design settings',
        'Configure consent popup',
        'Main navigation menu',
        'Edit footer',
        'Add a basic page',
      ],
      'dashboard-site-settings' => [
        'Site Setup',
        'Site name and email',
        'Not Found Page',
        'Citation templates',
        'Cookie & Consent Settings',
        'Google Tag Settings',
        'Mukurtu search settings',
        'Notification messages',
        'Analytics',
        'Analytics settings',
        'Character palette',
      ],
    ];
    foreach ($expected as $menu_name => $titles) {
      $this->assertSame($titles, $this->dashboardMenuOrder($menu_name), "Order for $menu_name");
    }
  }

  /**
   * "Site configuration" is dropped from the dashboard, and "Access Denied
   * Page" moves to the Look and feel section (#1787).
   */
  public function testLinksDroppedAndMoved(): void {
    $links = $this->menuLinks('mukurtu_core');
    $this->assertArrayNotHasKey('mukurtu_core.site_configuration', $links);
    $this->assertSame('dashboard-look-feel', $links['mukurtu_core.access_denied_settings']['menu_name']);
  }

  /**
   * Tests that the "Add a basic page" link is restored (#2391).
   *
   * It points at the basic page add form in Look and feel, and the dynamic
   * Landing Page link still sorts after it.
   */
  public function testBasicPageLinkRestored(): void {
    $links = $this->menuLinks('mukurtu_core');
    $this->assertArrayHasKey('mukurtu_core.create_basic_page_dashboard', $links);
    $link = $links['mukurtu_core.create_basic_page_dashboard'];
    $this->assertSame('dashboard-look-feel', $link['menu_name']);
    $this->assertSame('node.add', $link['route_name']);
    $this->assertSame(['node_type' => 'page'], $link['route_parameters']);

    require_once dirname(__DIR__, 3) . '/mukurtu_core.module';
    mukurtu_core_menu_links_discovered_alter($links);
    $this->assertGreaterThan($link['weight'], $links['mukurtu_core.landing_page_dashboard']['weight']);
  }

  /**
   * The visitors.settings dashboard link is relabelled "Analytics settings"
   * (#1787).
   */
  public function testVisitorSettingsRelabelled(): void {
    $links = $this->menuLinks('mukurtu_core');
    $this->assertSame('Analytics settings', $links['mukurtu_core.visitors_settings']['title']);
  }

  /**
   * Dashboard links use the mukurtu_dashboard pseudo-parent, or no parent.
   *
   * Core moves a link into its parent's menu when the parent is a real link,
   * whatever menu_name says. A dashboard link parented on the "Mukurtu
   * Dashboard" admin link therefore lands in the admin sidebar as its child,
   * which turns that sidebar item into an expand-only button with no link to
   * the dashboard.
   */
  public function testDashboardLinksUseDashboardPseudoParent(): void {
    $root = \Drupal::root();
    $modules_dir = dirname(\Drupal::service('extension.list.module')->getPath('mukurtu_core'));
    $checked = 0;
    foreach (glob("$root/$modules_dir/*/*.links.menu.yml") as $file) {
      foreach (Yaml::parseFile($file) ?? [] as $id => $link) {
        if (!str_starts_with((string) ($link['menu_name'] ?? ''), 'dashboard-')) {
          continue;
        }
        $checked++;
        $this->assertContains($link['parent'] ?? NULL, ['mukurtu_dashboard', NULL], sprintf('%s in %s', $id, basename($file)));
      }
    }
    $this->assertGreaterThan(0, $checked);
  }

}
