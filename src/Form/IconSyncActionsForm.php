<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\orthodox_calendar\Service\IconBatchManager;
use Drupal\orthodox_calendar\Service\IconSourceType;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides batch-based admin actions for icon sync.
 */
final class IconSyncActionsForm extends FormBase {

  /**
   * Constructs the actions form.
   */
  public function __construct(
    private readonly IconBatchManager $batchManager,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $calendarConfigFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('orthodox_calendar.icon_batch_manager'),
      $container->get('datetime.time'),
      $container->get('config.factory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'orthodox_calendar_icon_sync_actions_form';
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $form
   * @phpstan-return array<string, mixed>
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $currentDate = (new \DateTimeImmutable('@' . $this->time->getCurrentTime()))
      ->setTimezone($this->getSiteTimezone());

    return $this->addActionButtons($this->addActionSections($this->addHelp($form), $currentDate));
  }

  /**
   * Returns the configured site timezone with UTC fallback.
   */
  private function getSiteTimezone(): \DateTimeZone {
    $timezoneName = $this->calendarConfigFactory->get('system.date')->get('timezone.default');
    try {
      return new \DateTimeZone(is_string($timezoneName) && $timezoneName !== ''
        ? $timezoneName
        : 'UTC');
    }
    catch (\Exception) {
      return new \DateTimeZone('UTC');
    }
  }

  /**
   * Adds the form help message.
   *
   * @param array<string, mixed> $form
   *   Form array.
   *
   * @return array<string, mixed>
   *   Form array.
   */
  private function addHelp(array $form): array {
    $form['help'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['messages', 'messages--warning'],
      ],
      'content' => [
        '#markup' => '<p>' . $this->t('Requeue actions only add work to the queue. Use Process queued icons now to download files immediately, or wait for cron.') . '</p><p>' . $this->t('If status and activity stay empty, start with Recheck a specific day or month to discover icons before processing the queue.') . '</p><p>' . $this->t('Purge removed icons fetches fresh API data, queues current icons, and deletes local icon rows that are no longer present for the selected day or month.') . '</p>',
      ],
    ];

    return $form;
  }

  /**
   * Adds the date, month, and icon action sections.
   *
   * @param array<string, mixed> $form
   *   Form array.
   * @param \DateTimeImmutable $currentDate
   *   Current date.
   *
   * @return array<string, mixed>
   *   Form array.
   */
  private function addActionSections(array $form, \DateTimeImmutable $currentDate): array {
    $form['day'] = [
      '#type' => 'details',
      '#title' => $this->t('Recheck a specific day'),
      '#open' => TRUE,
    ];
    $form['day']['day_date'] = [
      '#type' => 'date',
      '#title' => $this->t('Gregorian date'),
      '#required' => FALSE,
    ];
    $form['day']['submit_day'] = [
      '#type' => 'submit',
      '#value' => $this->t('Recheck day'),
      '#action_id' => 'day',
      '#submit' => ['::submitAction'],
    ];
    $form['day']['purge_day'] = [
      '#type' => 'submit',
      '#value' => $this->t('Purge removed icons for day'),
      '#action_id' => 'purge_day',
      '#submit' => ['::submitAction'],
    ];

    $form['month'] = [
      '#type' => 'details',
      '#title' => $this->t('Recheck a specific month'),
      '#open' => TRUE,
    ];
    $form['month']['month_year'] = [
      '#type' => 'number',
      '#title' => $this->t('Year'),
      '#default_value' => (int) $currentDate->format('Y'),
      '#min' => 1900,
      '#max' => 2200,
    ];
    $form['month']['month_month'] = [
      '#type' => 'number',
      '#title' => $this->t('Month'),
      '#default_value' => (int) $currentDate->format('n'),
      '#min' => 1,
      '#max' => 12,
    ];
    $form['month']['submit_month'] = [
      '#type' => 'submit',
      '#value' => $this->t('Recheck month'),
      '#action_id' => 'month',
      '#submit' => ['::submitAction'],
    ];
    $form['month']['purge_month'] = [
      '#type' => 'submit',
      '#value' => $this->t('Purge removed icons for month'),
      '#action_id' => 'purge_month',
      '#submit' => ['::submitAction'],
    ];

    $form['icon'] = [
      '#type' => 'details',
      '#title' => $this->t('Requeue a specific icon'),
      '#open' => TRUE,
    ];
    $form['icon']['icon_source_type'] = [
      '#type' => 'select',
      '#title' => $this->t('Source type'),
      '#options' => array_combine(IconSourceType::ALL, IconSourceType::ALL),
      '#default_value' => IconSourceType::SAINT,
    ];
    $form['icon']['icon_source_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Source ID'),
    ];
    $form['icon']['submit_icon'] = [
      '#type' => 'submit',
      '#value' => $this->t('Requeue icon'),
      '#action_id' => 'icon',
      '#submit' => ['::submitAction'],
    ];

    return $form;
  }

  /**
   * Adds single-click action buttons.
   *
   * @param array<string, mixed> $form
   *   Form array.
   *
   * @return array<string, mixed>
   *   Form array.
   */
  private function addActionButtons(array $form): array {
    $form['today'] = [
      '#type' => 'submit',
      '#value' => $this->t('Recheck today'),
      '#action_id' => 'today',
      '#submit' => ['::submitAction'],
    ];

    $form['all'] = [
      '#type' => 'submit',
      '#value' => $this->t('Requeue all registered icons'),
      '#action_id' => 'all',
      '#submit' => ['::submitAction'],
    ];

    $form['process_queue'] = [
      '#type' => 'submit',
      '#value' => $this->t('Process queued icons now'),
      '#action_id' => 'process_queue',
      '#submit' => ['::submitAction'],
      '#button_type' => 'primary',
    ];

    $form['hard_reset'] = [
      '#type' => 'submit',
      '#value' => $this->t('Delete all local icons and reset sync state'),
      '#action_id' => 'hard_reset',
      '#submit' => ['::submitAction'],
      '#button_type' => 'danger',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    unset($form);
    $trigger = (string) ($form_state->getTriggeringElement()['#action_id'] ?? '');

    if (in_array($trigger, ['day', 'purge_day'], TRUE) && trim((string) $form_state->getValue('day_date')) === '') {
      $message = $trigger === 'purge_day'
        ? $this->t('Enter a date to purge.')
        : $this->t('Enter a date to recheck.');
      $form_state->setErrorByName('day_date', $message);
    }

    if (in_array($trigger, ['month', 'purge_month'], TRUE)) {
      $this->validateMonthValues($form_state);
    }

    if ($trigger === 'icon' && trim((string) $form_state->getValue('icon_source_id')) === '') {
      $form_state->setErrorByName('icon_source_id', $this->t('Enter a source ID.'));
    }
  }

  /**
   * Validates month form values.
   */
  private function validateMonthValues(FormStateInterface $form_state): void {
    $year = (int) $form_state->getValue('month_year');
    $month = (int) $form_state->getValue('month_month');
    if ($year < 1900 || $year > 2200) {
      $form_state->setErrorByName('month_year', $this->t('Enter a valid year between 1900 and 2200.'));
    }
    if ($month < 1 || $month > 12) {
      $form_state->setErrorByName('month_month', $this->t('Enter a valid month between 1 and 12.'));
    }
  }

  /**
   * No-op main submit handler.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    unset($form, $form_state);
  }

  /**
   * Submits the selected batch action.
   */
  public function submitAction(array &$form, FormStateInterface $form_state): void {
    unset($form);

    match ((string) ($form_state->getTriggeringElement()['#action_id'] ?? '')) {
      'today' => $this->batchManager->startTodayBatch(),
      'day' => $this->batchManager->startDayBatch((string) $form_state->getValue('day_date')),
      'purge_day' => $this->batchManager->startPurgeRemovedDayBatch((string) $form_state->getValue('day_date')),
      'month' => $this->batchManager->startMonthBatch((int) $form_state->getValue('month_year'), (int) $form_state->getValue('month_month')),
      'purge_month' => $this->batchManager->startPurgeRemovedMonthBatch((int) $form_state->getValue('month_year'), (int) $form_state->getValue('month_month')),
      'icon' => $this->batchManager->startIconBatch(
        (string) $form_state->getValue('icon_source_type'),
        trim((string) $form_state->getValue('icon_source_id')),
      ),
      'all' => $this->batchManager->startAllBatch(),
      'process_queue' => $this->batchManager->startProcessQueueBatch(),
      'hard_reset' => $this->batchManager->startHardResetBatch(),
      default => NULL,
    };
  }

}
