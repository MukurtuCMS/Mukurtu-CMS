<?php

namespace Drupal\mukurtu_workflows\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\mukurtu_workflows\ActiveWorkflowSwitcher;
use Drupal\workflows\Entity\Workflow;
use Drupal\workflows\WorkflowInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings form for managing site-wide publishing workflows.
 */
class WorkflowSettingsForm extends FormBase {

  public function __construct(
    protected ConfigFactoryInterface $workflowConfigFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
    );
  }

  /**
   * Returns the ID of the workflow currently selected for protocol-gated content.
   */
  protected function getActiveWorkflowId(): ?string {
    return $this->workflowConfigFactory->get('mukurtu_workflows.settings')->get('active_workflow');
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'mukurtu_workflow_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $pending = $form_state->get('pending_workflow');
    if ($pending && ($workflow = Workflow::load($pending))) {
      return $this->buildConfirmation($form, $workflow, $form_state->get('stranded_counts') ?? []);
    }

    $active_id = $this->getActiveWorkflowId();
    $workflows = Workflow::loadMultiple();

    $form['protocol_gated_description'] = [
      '#markup' => '<p>' . $this->t("The workflow selected as active below controls Mukurtu's protocol-controlled content (collections, dictionary words, digital heritage, people, and places). Articles and pages always use the Default Content Workflow.") . '</p>',
    ];

    $form['workflow_table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Active'),
        $this->t('Workflow'),
        $this->t('States'),
        $this->t('Actions'),
      ],
      '#empty' => $this->t('No workflows found.'),
    ];

    foreach ($workflows as $id => $workflow) {
      $states = $workflow->getTypePlugin()->getStates();
      $state_labels = array_map(fn($s) => $s->label(), $states);

      $form['workflow_table'][$id]['active'] = [
        '#type' => 'radio',
        '#title' => $this->t('Set @label as active', ['@label' => $workflow->label()]),
        '#title_display' => 'invisible',
        '#return_value' => $id,
        '#default_value' => $active_id,
        '#parents' => ['active_workflow'],
      ];

      $form['workflow_table'][$id]['label'] = [
        '#plain_text' => $workflow->label(),
      ];

      $form['workflow_table'][$id]['states'] = [
        '#plain_text' => implode(', ', $state_labels),
      ];

      $links = [
        'duplicate' => [
          'title' => $this->t('Duplicate'),
          'url' => Url::fromRoute('mukurtu_workflows.duplicate', ['workflow' => $id]),
        ],
      ];
      // Shipped workflows never offer Edit or Delete here, and only
      // Administrators can reach their edit pages at all; see
      // mukurtu_workflows_workflow_access(). Copy them with Duplicate instead.
      $is_shipped = mukurtu_workflows_is_shipped_workflow($id);
      if (!$is_shipped && $workflow->access('update')) {
        $links['edit'] = [
          'title' => $this->t('Edit'),
          'url' => $workflow->toUrl('edit-form'),
        ];
      }
      if (!$is_shipped && $workflow->access('delete')) {
        $links['delete'] = [
          'title' => $this->t('Delete'),
          'url' => $workflow->toUrl('delete-form'),
        ];
      }

      $form['workflow_table'][$id]['actions'] = [
        '#type' => 'operations',
        '#links' => $links,
      ];
    }

    $add_url = Url::fromRoute('entity.workflow.add_form');
    $form['add_workflow'] = [
      '#type' => 'link',
      '#title' => $this->t('Create new workflow'),
      '#url' => $add_url,
      '#access' => $add_url->access(),
      '#attributes' => ['class' => ['button', 'button--action', 'button--primary']],
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save configuration'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * Builds the step that confirms a switch which moves items to Draft.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\workflows\WorkflowInterface $workflow
   *   The workflow being made active.
   * @param int[] $counts
   *   Counts of the items that would move, keyed by their current state.
   */
  protected function buildConfirmation(array $form, WorkflowInterface $workflow, array $counts): array {
    $labels = $this->allStateLabels();
    $items = [];
    foreach ($counts as $state => $count) {
      $items[] = $this->t('@state: @count', [
        '@state' => $labels[$state] ?? $state,
        '@count' => $count,
      ]);
    }

    $form['confirm'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['messages', 'messages--warning']],
      'message' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->formatPlural(
          array_sum($counts),
          "Switching to @label moves 1 item to Draft, because @label doesn't have its current state. Items that already have a published version stay published.",
          "Switching to @label moves @count items to Draft, because @label doesn't have their current state. Items that already have a published version stay published.",
          ['@label' => $workflow->label()],
        ),
      ],
      'states' => [
        '#theme' => 'item_list',
        '#items' => $items,
      ],
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['confirm'] = [
      '#type' => 'submit',
      '#value' => $this->t('Switch workflow'),
      '#button_type' => 'primary',
      '#submit' => ['::submitConfirmation'],
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('mukurtu_workflows.settings'),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  /**
   * Returns state labels from every workflow, keyed by state machine name.
   */
  protected function allStateLabels(): array {
    $labels = [];
    foreach (Workflow::loadMultiple() as $workflow) {
      foreach ($workflow->getTypePlugin()->getStates() as $id => $state) {
        $labels[$id] ??= $state->label();
      }
    }
    return $labels;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->get('pending_workflow')) {
      return;
    }
    $active_id = $form_state->getValue('active_workflow');
    if (!$active_id) {
      $form_state->setError($form['workflow_table'], $this->t('Please select an active workflow.'));
      return;
    }
    $workflow = Workflow::load($active_id);
    if ($workflow && !ActiveWorkflowSwitcher::canBeActive($workflow)) {
      $form_state->setError($form['workflow_table'], $this->t('@label needs an Archived state (machine name: archived) before it can be the active workflow.', ['@label' => $workflow->label()]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $active_id = $form_state->getValue('active_workflow');
    $workflow = Workflow::load($active_id);
    if (!$workflow) {
      return;
    }

    $counts = ActiveWorkflowSwitcher::strandedCounts($workflow);
    if ($counts) {
      $form_state->set('pending_workflow', $active_id);
      $form_state->set('stranded_counts', $counts);
      $form_state->setRebuild();
      return;
    }

    ActiveWorkflowSwitcher::activate($active_id);
    $this->messenger()->addStatus($this->t('Publishing workflow settings saved.'));
  }

  /**
   * Submit handler for the confirmation step: moves items, then switches.
   */
  public function submitConfirmation(array &$form, FormStateInterface $form_state): void {
    $active_id = (string) $form_state->get('pending_workflow');
    batch_set([
      'title' => $this->t('Moving items to Draft'),
      'operations' => [
        [[ActiveWorkflowSwitcher::class, 'batchMoveToDraft'], [$active_id]],
        [[ActiveWorkflowSwitcher::class, 'batchActivate'], [$active_id]],
      ],
      'finished' => [ActiveWorkflowSwitcher::class, 'batchFinished'],
    ]);
    $form_state->setRedirect('mukurtu_workflows.settings');
  }

}
