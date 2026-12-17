<?php

namespace Drupal\mukurtu_local_contexts\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\mukurtu_local_contexts\LocalContextsHubBase;
use Drupal\mukurtu_local_contexts\LocalContextsProject;
use Drupal\mukurtu_local_contexts\LocalContextsSupportedProjectManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\mukurtu_protocol\Entity\CommunityInterface;
use Drupal\mukurtu_protocol\Entity\ProtocolInterface;
use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Controller for the local context project directory pages.
 */
class ProjectDirectoryController extends ControllerBase {

  /**
   * Creates a new ProjectDirectoryController instance.
   *
   * @param \Drupal\mukurtu_local_contexts\LocalContextsSupportedProjectManager $localContextsProjectManager
   *   The Local Contexts supported project manager service.
   */
  public function __construct(protected LocalContextsSupportedProjectManager $localContextsProjectManager) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('mukurtu_local_contexts.supported_project_manager'),
    );
  }

  /**
   * Build the variables for the site wide LC Hub directory page.
   *
   * @return array
   */
  function siteDirectory() {
    $endpointUrl = $this->config(LocalContextsHubBase::SETTINGS_CONFIG_KEY)->get('hub_endpoint') ?? LocalContextsHubBase::DEFAULT_HUB_URL;
    $endpointParts = parse_url($endpointUrl);
    $projectBaseUrl = $endpointParts['scheme'] . '://' . $endpointParts['host'];
    $config = $this->config('mukurtu_local_contexts.settings');

    $projects = $this->localContextsProjectManager->getSiteSupportedProjects(TRUE);
    if ($projects) {
      $site_description = $config->get('site_projects_directory_description');
      $description = [
        '#type' => 'processed_text',
        '#text' => $site_description['value'] ?? '',
        '#format' => $site_description['format'] ?? 'basic_html',
      ];
    }
    else {
      $description = '<p>' . $this->t("There are currently no sitewide Local Contexts projects.") . '</p>';
    }
    foreach ($projects as &$projectInfo) {
      $project = new LocalContextsProject($projectInfo['id']);
      $projectInfo['tk_labels'] = $project->getLabels('tk');
      $projectInfo['bc_labels'] = $project->getLabels('bc');
      $projectInfo['notices'] = $project->getNotices();
      $projectInfo['url'] = $projectBaseUrl . "/projects/{$projectInfo['id']}";
    }

    $build = [
      '#theme' => 'local_contexts_site_project_directory',
      '#projects' => $projects,
      '#description' => $description,
    ];
    $this->directoryCacheability($projects)->applyTo($build);
    return $build;
  }

  /**
   * Builds the cacheability shared by the project directory pages.
   *
   * @param array $projects
   *   The listed projects, each with an 'id'.
   * @param \Drupal\Core\Entity\ContentEntityInterface|null $group
   *   The community or protocol, for a group directory.
   *
   * @return \Drupal\Core\Cache\CacheableMetadata
   *   Tags for the project list, each listed project, the settings and the
   *   group, so the pages can be cached until one of them changes.
   */
  protected function directoryCacheability(array $projects, ?ContentEntityInterface $group = NULL): CacheableMetadata {
    $cacheability = (new CacheableMetadata())
      ->addCacheTags([LocalContextsProject::LIST_CACHE_TAG])
      ->addCacheableDependency($this->config(LocalContextsHubBase::SETTINGS_CONFIG_KEY));
    foreach ($projects as $project_info) {
      $cacheability->addCacheTags(LocalContextsProject::getCacheTagsFor((string) $project_info['id']));
    }
    if ($group) {
      $cacheability->addCacheableDependency($group);
    }
    return $cacheability;
  }

  /**
   * Checks access for the site wide LC Hub directory page.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Run access checks for this account.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   */
  public function siteDirectoryAccess(AccountInterface $account) {
    return AccessResult::allowed();
  }

  /**
   * Build the variables for the community LC Hub directory page.
   *
   * @return array
   */
  function communityDirectory(CommunityInterface $group) {
    $endpointUrl = $this->config(LocalContextsHubBase::SETTINGS_CONFIG_KEY)->get('hub_endpoint') ?? LocalContextsHubBase::DEFAULT_HUB_URL;
    $endpointParts = parse_url($endpointUrl);
    $projectBaseUrl = $endpointParts['scheme'] . '://' . $endpointParts['host'];

    $projects = $this->localContextsProjectManager->getGroupSupportedProjects($group, TRUE);
    if ($projects) {
      $group_description = $group->get('field_local_contexts_description');
      $description = [
        '#type' => 'processed_text',
        '#text' => $group_description->value ?? '',
        '#format' => $group_description->format ?? 'basic_html',
      ];
    }
    else {
      $description = '<p>' . $this->t("There are currently no Local Contexts projects for this community.") . '</p>';
    }
    foreach ($projects as &$projectInfo) {
      $project = new LocalContextsProject($projectInfo['id']);
      $projectInfo['tk_labels'] = $project->getLabels('tk');
      $projectInfo['bc_labels'] = $project->getLabels('bc');
      $projectInfo['notices'] = $project->getNotices();
      $projectInfo['url'] = $projectBaseUrl . "/projects/{$projectInfo['id']}";
    }

    $build = [
      '#theme' => 'local_contexts_site_project_directory',
      '#projects' => $projects,
      '#description' => $description,
    ];
    $this->directoryCacheability($projects, $group)->applyTo($build);
    return $build;
  }

  /**
   * Build the variables for the protocol LC Hub directory page.
   *
   * @return array
   */
  function protocolDirectory(ProtocolInterface $group) {
    $endpointUrl = $this->config(LocalContextsHubBase::SETTINGS_CONFIG_KEY)->get('hub_endpoint') ?? LocalContextsHubBase::DEFAULT_HUB_URL;
    $endpointParts = parse_url($endpointUrl);
    $projectBaseUrl = $endpointParts['scheme'] . '://' . $endpointParts['host'];

    $projects = $this->localContextsProjectManager->getGroupSupportedProjects($group, TRUE);
    if ($projects) {
      $group_description = $group->get('field_local_contexts_description');
      $description = [
        '#type' => 'processed_text',
        '#text' => $group_description->value ?? '',
        '#format' => $group_description->format ?? 'basic_html',
      ];
    }
    else {
      $description = '<p>' . $this->t("There are currently no Local Contexts projects for this cultural protocol.") . '</p>';
    }
    foreach ($projects as &$projectInfo) {
      $project = new LocalContextsProject($projectInfo['id']);
      $projectInfo['tk_labels'] = $project->getLabels('tk');
      $projectInfo['bc_labels'] = $project->getLabels('bc');
      $projectInfo['notices'] = $project->getNotices();
      $projectInfo['url'] = $projectBaseUrl . "/projects/{$projectInfo['id']}";
    }

    $build = [
      '#theme' => 'local_contexts_site_project_directory',
      '#projects' => $projects,
      '#description' => $description,
    ];
    $this->directoryCacheability($projects, $group)->applyTo($build);
    return $build;
  }

  /**
   * Checks access for the community or protocol Local Contexts Hub directory page.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Run access checks for this account.
   *
   * @param Drupal\Core\Entity\ContentEntityInterface $group
   *   Run access checks for this group.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   */
  public function groupDirectoryAccess(AccountInterface $account, ?ContentEntityInterface $group = NULL) {
    if (!$group) {
      return AccessResult::forbidden();
    }

    // Mirror the group's own view access. This page previously allowed
    // anyone as long as the group existed, which disclosed a strict
    // protocol's name to anonymous visitors through the page title
    // ("%group's Local Contexts Projects") along with its Local Contexts
    // projects and labels, even though those visitors cannot view the
    // protocol itself. For a system built around cultural protocols, a
    // strict protocol's existence should not be public.
    //
    // Deliberately 'view' and not 'update': this is a read-only directory,
    // so the rule is "if you can see the group, you can see its projects",
    // not "only managers can". The separate Manage Local Contexts Projects
    // form keeps its own, stricter check.
    return $group->access('view', $account, TRUE);
  }

  public function title(?ContentEntityInterface $group = NULL)  {
    return $this->t("%group's Local Contexts Projects", ['%group' => $group ? $group->getName() : 'Unknown Group']);
  }

}
