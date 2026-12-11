<?php

namespace Drupal\mukurtu_workflows\Plugin\views\access;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mukurtu_workflows\WorkflowStates;
use Drupal\og\MembershipManagerInterface;
use Drupal\views\Attribute\ViewsAccess;
use Drupal\views\Plugin\views\access\AccessPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Routing\Route;

/**
 * Grants access to the review queue for protocol stewards, language stewards,
 * and site administrators.
 *
 * Access additionally requires the Mukurtu Editorial Workflow to be the
 * active workflow -- otherwise no content can ever reach a review state
 * and the page is always empty.
 *
 * @ingroup views_access_plugins
 */
#[ViewsAccess(
  id: 'review_queue_access',
  title: new TranslatableMarkup('Review queue access'),
  help: new TranslatableMarkup('Access is granted to protocol stewards, language stewards, and site administrators.'),
)]
class ReviewQueueAccess extends AccessPluginBase implements CacheableDependencyInterface {

  /**
   * The OG membership manager.
   *
   * @var \Drupal\og\MembershipManagerInterface
   */
  protected MembershipManagerInterface $membershipManager;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, MembershipManagerInterface $membership_manager, ConfigFactoryInterface $config_factory) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->membershipManager = $membership_manager;
    $this->configFactory = $config_factory;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('og.membership_manager'),
      $container->get('config.factory')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function summaryTitle() {
    return $this->t('Protocol/language stewards and admins');
  }

  /**
   * {@inheritdoc}
   */
  public function access(AccountInterface $account) {
    if (!WorkflowStates::activeReviewStates()) {
      return FALSE;
    }

    if ($account->hasPermission('bypass node access') || $account->hasPermission('administer nodes')) {
      return TRUE;
    }

    foreach ($this->membershipManager->getMemberships($account->id()) as $membership) {
      if ($membership->getGroupEntityType() !== 'protocol') {
        continue;
      }
      if ($membership->hasRole('protocol-protocol-protocol_steward') || $membership->hasRole('protocol-protocol-language_steward')) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function alterRouteDefinition(Route $route) {
    $route->setRequirement('_review_queue_access', 'TRUE');
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge() {
    return Cache::PERMANENT;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts() {
    return ['user', 'og_role'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags() {
    $tags = $this->configFactory->get('mukurtu_workflows.settings')->getCacheTags();
    $workflow = WorkflowStates::activeWorkflow();
    return $workflow ? Cache::mergeTags($tags, $workflow->getCacheTags()) : $tags;
  }

}
