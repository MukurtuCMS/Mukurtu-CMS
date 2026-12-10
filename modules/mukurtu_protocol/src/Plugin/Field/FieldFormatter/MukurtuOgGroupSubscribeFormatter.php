<?php

declare(strict_types=1);

namespace Drupal\mukurtu_protocol\Plugin\Field\FieldFormatter;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\og\OgAccessInterface;
use Drupal\og\OgRoleInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Custom Mukurtu plugin implementation for the OG subscribe formatter.
 * This plugin copies OgGroupSubscribeFormatter, but removes the subscribe links.
 *
 * @todo remove this formatter once we have group subscription working.
 */
#[FieldFormatter(
  id: 'mukurtu_og_group_subscribe',
  label: new TranslatableMarkup('Mukurtu OG Group subscribe'),
  description: new TranslatableMarkup('Display OG Group subscribe and un-subscribe links.'),
  field_types: ['og_group'],
)]
class MukurtuOgGroupSubscribeFormatter extends FormatterBase implements ContainerFactoryPluginInterface
{
  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected $currentUser;

  /**
   * The OG access service.
   *
   * @var \Drupal\og\OgAccessInterface
   */
  protected $ogAccess;

  /**
   * The entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Constructs a new MukurtuGroupSubscribeFormatter object.
   *
   * @param string $plugin_id
   *   The plugin_id for the formatter.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The definition of the field to which the formatter is associated.
   * @param array $settings
   *   The formatter settings.
   * @param string $label
   *   The formatter label display setting.
   * @param string $view_mode
   *   The view mode.
   * @param array $third_party_settings
   *   Any third party settings settings.
   * @param \Drupal\Core\Session\AccountInterface $current_user
   *   The current user.
   * @param \Drupal\og\OgAccessInterface $og_access
   *   The OG access service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager service.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  public function __construct($plugin_id, $plugin_definition, FieldDefinitionInterface $field_definition, array $settings, $label, $view_mode, array $third_party_settings, AccountInterface $current_user, OgAccessInterface $og_access, EntityTypeManagerInterface $entity_type_manager)
  {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $label, $view_mode, $third_party_settings);

    $this->currentUser = $current_user;
    $this->ogAccess = $og_access;
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition)
  {
    return new static(
      $plugin_id,
      $plugin_definition,
      $configuration['field_definition'],
      $configuration['settings'],
      $configuration['label'],
      $configuration['view_mode'],
      $configuration['third_party_settings'],
      $container->get('current_user'),
      $container->get('og.access'),
      $container->get('entity_type.manager')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode)
  {
    $elements = [];

    // Cache by the OG membership state and the current user's group roles.
    // The message lists the viewer's own roles, so two members with the same
    // membership state can't share a cache entry. Anonymous users are handled
    // below.
    $elements['#cache']['contexts'] = [
      'og_membership_state',
      'og_role',
      'user.roles:authenticated',
    ];
    $cache_meta = CacheableMetadata::createFromRenderArray($elements);

    $group = $items->getEntity();
    $cache_meta->merge(CacheableMetadata::createFromObject($group));
    $cache_meta->applyTo($elements);

    $user = $this->entityTypeManager->getStorage('user')->load(($this->currentUser->id()));

    $storage = $this->entityTypeManager->getStorage('og_membership');
    $props = [
      'uid' => $user ? $user->id() : 0,
      'entity_type' => $group->getEntityTypeId(),
      'entity_bundle' => $group->bundle(),
      'entity_id' => $group->id(),
    ];
    $memberships = $storage->loadByProperties($props);
    /** @var \Drupal\og\OgMembershipInterface $membership */
    $membership = reset($memberships);

    if ($membership) {
      $cache_meta->merge(CacheableMetadata::createFromObject($membership));
      $cache_meta->applyTo($elements);
      if ($membership->isBlocked()) {
        // If user is blocked, they should not be able to apply for
        // membership.
        return $elements;
      }

      $rolesMessage = $this->createRolesMessage($membership->getRoles());
      if ($rolesMessage === '') {
        return $elements;
      }
      // Member is pending or active.
      $elements[0] = [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#attributes' => [
          'title' => $rolesMessage,
          'class' => ['group'],
        ],
        '#value' => $rolesMessage,
      ];
    }

    return $elements;
  }

  /**
   * Generates a message that lists the current user's group roles.
   *
   * Every member has the default "Member" role, so it is only listed when the
   * user has no other role in the group.
   *
   * @param \Drupal\og\OgRoleInterface[] $roles
   *   The user's roles in the group.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|string
   *   The message, or an empty string if there are no roles.
   */
  protected function createRolesMessage(array $roles) {
    $labels = [];
    $defaultLabel = NULL;
    foreach ($roles as $role) {
      if ($role->getName() === OgRoleInterface::AUTHENTICATED) {
        $defaultLabel = $role->label();
        continue;
      }
      $labels[] = $role->label();
    }
    if (!$labels && $defaultLabel !== NULL) {
      $labels[] = $defaultLabel;
    }

    $total = count($labels);
    if ($total === 0) {
      return '';
    }
    if ($total === 1) {
      return $this->t('You are a @role.', ['@role' => $labels[0]]);
    }
    if ($total === 2) {
      return $this->t('You are a @role1 and a @role2.', [
        '@role1' => $labels[0],
        '@role2' => $labels[1],
      ]);
    }

    // Three or more roles: "You are a A, a B, and a C."
    $last = array_pop($labels);
    $items = array_map(fn($label) => (string) $this->t('a @role', ['@role' => $label]), $labels);
    // Each item has already escaped its role label, so mark the joined list
    // as safe to keep it from being escaped a second time.
    return $this->t('You are @roles, and a @last.', [
      '@roles' => Markup::create(implode(', ', $items)),
      '@last' => $last,
    ]);
  }

}
