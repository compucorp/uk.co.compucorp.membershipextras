<?php

use CRM_MembershipExtras_Service_RecurringContributionCancellation_Answers as Answers;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification as Classification;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier as Classifier;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate as Mandate;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Processor as Processor;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Wording as Wording;

/**
 * What the cancel form tells staff before they confirm.
 *
 * Every text is made here with ts(), for every answer staff can give, so that
 * it is written once. The form's script only picks which ones to show.
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_FormContent {

  public const WARNING = 'warning';

  public const INFO = 'info';

  /**
   * @var \CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification
   */
  private $classification;

  /**
   * @var \CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate
   */
  private $mandate;

  /**
   * The contributions not paid in full yet, of everything that is cancelled.
   *
   * @var array[]
   *   Keyed by recurring contribution ID, then by status name.
   */
  private $unpaid;

  /**
   * The contributions already sent for collection.
   *
   * @var array[]
   *   Keyed by recurring contribution ID.
   */
  private $submitted;

  /**
   * The memberships that the cancellation is about.
   *
   * @var array[]
   */
  private $memberships;

  public function __construct(Classification $classification, Mandate $mandate) {
    $this->classification = $classification;
    $this->mandate = $mandate;
    $this->unpaid = $this->getUnpaidContributions();
    $this->submitted = $this->getSubmittedContributions();
    $this->memberships = $this->loadMemberships();
  }

  /**
   * Gets the rows of the linked memberships table.
   *
   * There are none for an old period, a donation, or a plan whose lines are
   * all removed. The form then has no membership questions either.
   *
   * @return array[]
   *   Each with the membership's id, contact_id, label, status, start_date and
   *   end_date (as Y-m-d), the same dates formatted, and is_ended for one that
   *   is already Cancelled or Deceased and won't be changed.
   */
  public function getMemberships(): array {
    return $this->memberships;
  }

  /**
   * Gets a notice for each membership that won't be changed.
   *
   * @return string[]
   */
  public function getEndedMembershipNotices(): array {
    $notices = [];
    foreach ($this->memberships as $membership) {
      if ($membership['is_ended']) {
        $notices[] = ts('The %1 membership is already %2. It will not be changed.', [
          1 => $membership['type'],
          2 => $membership['status'],
        ]);
      }
    }

    return $notices;
  }

  /**
   * Gets the message that the form opens with. There is always one.
   *
   * @return array
   *   With a type (WARNING or INFO) and a text.
   */
  public function getOpeningMessage(): array {
    if ($this->classification->isOldPeriod()) {
      return ['type' => self::INFO, 'lead' => NULL, 'text' => $this->describeOldPeriod()];
    }

    return ['type' => self::WARNING, 'lead' => NULL, 'text' => $this->describeCancellation()];
  }

  /**
   * Gets the notices shown under the opening message, in order.
   *
   * @return array[]
   *   Each with a type (WARNING or INFO), a lead in bold or NULL, and a text.
   */
  public function getNotices(): array {
    $notices = [];
    foreach ($this->classification->getEarlierOpenPlanIDs() as $planID) {
      $notices[] = ['type' => self::WARNING, 'lead' => ts('Earlier period still open:'), 'text' => $this->describeEarlierPlan($planID)];
      $submitted = $this->describeSubmitted($planID);
      if ($submitted) {
        $notices[] = ['type' => self::WARNING, 'lead' => ts('Already submitted on plan #%1:', [1 => $planID]), 'text' => $submitted];
      }
    }

    if ($this->mandate->getOutcome() === Mandate::OUTCOME_KEPT) {
      $notices[] = ['type' => self::INFO, 'lead' => ts('Mandate kept:'), 'text' => $this->describeSharedMandate()];
    }

    $submitted = $this->describeSubmitted($this->classification->getRecurID());
    if ($submitted) {
      $notices[] = ['type' => self::WARNING, 'lead' => ts('Already submitted:'), 'text' => $submitted];
    }

    $notChanged = $this->describeContributionsNotChanged();
    if ($notChanged) {
      $notices[] = ['type' => self::INFO, 'lead' => NULL, 'text' => $notChanged];
    }

    return $notices;
  }

  /**
   * Gets the question about the unpaid instalments of a payment plan.
   *
   * It is asked when the plan, or an earlier plan cancelled with it, has a
   * Pending instalment. Anything else cancels its Pending contributions.
   *
   * @return array|null
   *   With the label, the count line, the answers, the help text under each
   *   answer, the note shown while they are left open (or NULL), and the
   *   count and amount of the instalments.
   */
  public function getInstalmentsQuestion(): ?array {
    if (!$this->classification->isPaymentPlan()) {
      return NULL;
    }

    $parts = [];
    $count = $dueBeforeToday = 0;
    $amount = 0.0;
    $currency = NULL;
    $today = CRM_Utils_Time::date('Y-m-d');
    foreach ($this->classification->getRecurIDsToCancel() as $recurID) {
      $pending = $this->unpaid[$recurID]['Pending'] ?? [];
      if (empty($pending)) {
        continue;
      }

      $planAmount = array_sum(array_column($pending, 'total_amount'));
      $currency = $currency ?? $pending[0]['currency'];
      $params = [1 => count($pending), 2 => CRM_Utils_Money::format($planAmount, $currency), 3 => $recurID];
      $parts[] = $recurID === $this->classification->getRecurID()
        ? ts('%1 on this plan (%2)', $params)
        : ts('%1 on plan #%3 (%2)', $params);
      $count += count($pending);
      $amount += $planAmount;
      $dueBeforeToday += count(array_filter($pending, fn($contribution) => substr((string) $contribution['receive_date'], 0, 10) < $today));
    }
    if ($count === 0) {
      return NULL;
    }

    $countLine = ts('%1.', [1 => Wording::joinWithAnd($parts)]);
    if ($dueBeforeToday > 0) {
      $countLine .= ' ' . ts('%count was due before today.', ['count' => $dueBeforeToday, 'plural' => '%count were due before today.']);
    }
    $isOne = $count === 1;

    return [
      'label' => $isOne ? ts('What would you like to do with the unpaid instalment?') : ts('What would you like to do with the unpaid instalments?'),
      'count_line' => $countLine,
      'options' => [
        Answers::INSTALMENTS_CANCEL => $isOne ? ts('Cancel it') : ts('Cancel them'),
        Answers::INSTALMENTS_LEAVE => $isOne ? ts('Leave it open') : ts('Leave them open'),
      ],
      'help' => [
        Answers::INSTALMENTS_CANCEL => ts("I don't expect to receive payment."),
        Answers::INSTALMENTS_LEAVE => $isOne ? ts('I will chase payment or cancel it myself.') : ts('I will chase payment or cancel them myself.'),
      ],
      'leave_note' => $this->describeLeftOpen($isOne),
      'count' => $count,
      'amount' => CRM_Utils_Money::format($amount, $currency),
    ];
  }

  /**
   * Gets the reason question, which is only asked about memberships.
   *
   * @return array|null
   *   With the label, and the help text under each answer keyed by its value.
   */
  public function getReasonQuestion(): ?array {
    if (empty($this->memberships)) {
      return NULL;
    }

    if ($this->classification->isPaymentPlan()) {
      return [
        'label' => ts('Why do you want to cancel the plan?'),
        'help' => [
          Answers::REASON_LEAVING => ts('Cancels the plan and sets the status of all linked memberships to Cancelled.'),
          Answers::REASON_PAY_ANOTHER_WAY => ts('Cancels the plan and detaches the memberships without changing their status, so that you can collect payment another way.'),
        ],
      ];
    }

    return [
      'label' => ts('Why do you want to cancel the recurring contribution?'),
      'help' => [
        Answers::REASON_LEAVING => ts('Cancels the recurring contribution and sets the status of all linked memberships to Cancelled.'),
        Answers::REASON_PAY_ANOTHER_WAY => ts('Cancels the recurring contribution and detaches the memberships without changing their status, so that you can collect payment another way.'),
      ],
    ];
  }

  /**
   * Gets the end date question, asked when the member is leaving.
   *
   * @return array|null
   *   With the label, the answers, the help text under each answer, the hints
   *   for a chosen date, and today's date.
   */
  public function getEndDateQuestion(): ?array {
    if (empty($this->memberships)) {
      return NULL;
    }

    $today = CRM_Utils_Time::date('Y-m-d');
    $todayLabel = ts('Today (%1)', [1 => self::formatDate($today)]);
    if (count($this->memberships) === 1) {
      return [
        'label' => ts('When should the membership end?'),
        'options' => [
          Answers::END_DATE_KEEP => ts('Keep the current end date'),
          Answers::END_DATE_TODAY => $todayLabel,
          Answers::END_DATE_OTHER => ts('On another date'),
        ],
        'help' => [
          Answers::END_DATE_KEEP => ts('The membership keeps the end date shown above.'),
          Answers::END_DATE_TODAY => ts('Sets the end date of the membership to today.'),
          Answers::END_DATE_OTHER => ts('Sets the end date of the membership to this date.'),
        ],
        'hints' => [
          'empty' => ts('Choose a date.'),
          'unchanged' => ts('No membership ends after this date, so no end date will change.'),
          'future' => ts('This date is in the future. The membership is still set to Cancelled today.'),
        ],
        'today' => $today,
        'today_display' => self::formatDate($today),
      ];
    }

    return [
      'label' => ts('When should the memberships end?'),
      'options' => [
        Answers::END_DATE_KEEP => ts('Keep the current end dates'),
        Answers::END_DATE_TODAY => $todayLabel,
        Answers::END_DATE_OTHER => ts('On another date'),
      ],
      'help' => [
        Answers::END_DATE_KEEP => ts('Each membership keeps the end date shown above.'),
        Answers::END_DATE_TODAY => ts('Sets the end date of each membership to today.'),
        Answers::END_DATE_OTHER => ts('Sets the end date of each membership to this date.'),
      ],
      'hints' => [
        'empty' => ts('Choose a date.'),
        'unchanged' => ts('No membership ends after this date, so no end date will change.'),
        'future' => ts('This date is in the future. The memberships are still set to Cancelled today.'),
      ],
      'today' => $today,
      'today_display' => self::formatDate($today),
    ];
  }

  /**
   * Checks a new end date against the memberships that it would change.
   *
   * @param string $date
   *   As Y-m-d.
   *
   * @return string|null
   *   Why the date can't be used, or NULL when it can.
   */
  public function checkEndDate(string $date): ?string {
    foreach ($this->memberships as $membership) {
      if (!$membership['is_ended'] && $membership['start_date'] !== '' && $date < $membership['start_date']) {
        return $membership['too_early_hint'];
      }
    }

    return NULL;
  }

  /**
   * Says what leaving the instalments open means on an old period.
   *
   * The plan is no longer collected by Direct Debit once it is cancelled, but
   * its instalments stay Pending.
   */
  private function describeLeftOpen(bool $isOne): ?string {
    if (!$this->classification->isOldPeriod()) {
      return NULL;
    }

    if ($this->isGoCardless()) {
      return $isOne
        ? ts('This instalment stays Pending, but GoCardless will no longer collect it, unless it was already submitted.')
        : ts('These instalments stay Pending, but GoCardless will no longer collect them, apart from any already submitted.');
    }
    if ($this->mandate->getProvider() === 'manual_direct_debit') {
      return $isOne
        ? ts('This instalment stays Pending, but you can no longer add it to a Direct Debit batch. If it is already in a batch, it needs to be removed manually.')
        : ts('These instalments stay Pending, but you can no longer add them to a Direct Debit batch. Instalments already in a batch need to be removed manually.');
    }

    return NULL;
  }

  /**
   * Names the Partially paid and Failed contributions, which are never changed.
   */
  private function describeContributionsNotChanged(): ?string {
    $isPlan = $this->classification->isPaymentPlan();
    $counts = ['Partially paid' => 0, 'Failed' => 0];
    foreach ($this->classification->getRecurIDsToCancel() as $recurID) {
      foreach (array_keys($counts) as $status) {
        $counts[$status] += count($this->unpaid[$recurID][$status] ?? []);
      }
    }

    $parts = [];
    if ($counts['Partially paid'] > 0) {
      $parts[] = $isPlan
        ? ts('one Partially paid instalment', ['count' => $counts['Partially paid'], 'plural' => '%count Partially paid instalments'])
        : ts('one Partially paid contribution', ['count' => $counts['Partially paid'], 'plural' => '%count Partially paid contributions']);
    }
    if ($counts['Failed'] > 0) {
      $parts[] = $isPlan
        ? ts('one Failed instalment', ['count' => $counts['Failed'], 'plural' => '%count Failed instalments'])
        : ts('one Failed contribution', ['count' => $counts['Failed'], 'plural' => '%count Failed contributions']);
    }
    if (empty($parts)) {
      return NULL;
    }

    $params = [1 => Wording::joinWithAnd($parts)];
    $text = array_sum($counts) === 1
      ? ts('%1 will not be changed. It stays for you to deal with.', $params)
      : ts('%1 will not be changed. They stay for you to deal with.', $params);

    return ucfirst($text);
  }

  private function describeOldPeriod(): string {
    $params = [1 => $this->classification->getCurrentPlanID()];
    if ($this->mandate->getOutcome() === Mandate::OUTCOME_NONE) {
      return ts('This is a previous period of the plan. The memberships are now paid through plan #%1, which is not affected. Only this period is cancelled. This cannot be undone.', $params);
    }
    if ($this->isGoCardless()) {
      return ts('This is a previous period of the plan. The memberships are now paid through plan #%1, which is not affected. Only this period is cancelled, and GoCardless is not contacted. This cannot be undone.', $params);
    }

    return ts('This is a previous period of the plan. The memberships are now paid through plan #%1, which is not affected. Only this period is cancelled, and the mandate is not changed. This cannot be undone.', $params);
  }

  /**
   * Says what cancelling does, for the latest period or anything not a plan.
   */
  private function describeCancellation(): string {
    $isPlan = $this->classification->isPaymentPlan();
    $outcome = $this->mandate->getOutcome();

    if ($outcome === Mandate::OUTCOME_NONE) {
      return $isPlan
        ? ts('Cancelling this payment plan sets it to Cancelled. Nothing is sent to a payment provider. This cannot be undone: a cancelled payment plan cannot be reopened.')
        : ts('Cancelling this recurring contribution sets it to Cancelled. Nothing is sent to a payment provider. This cannot be undone: a cancelled recurring contribution cannot be reopened.');
    }

    if ($this->isGoCardless()) {
      if ($outcome === Mandate::OUTCOME_CANCELLED) {
        return $isPlan
          ? ts('Cancelling this payment plan sets it to Cancelled and cancels the Direct Debit mandate with GoCardless. This cannot be undone: a cancelled payment plan cannot be reopened, and the mandate cannot be reinstated from here.')
          : ts('Cancelling this recurring contribution sets it to Cancelled and cancels the Direct Debit mandate with GoCardless. This cannot be undone: a cancelled recurring contribution cannot be reopened, and the mandate cannot be reinstated from here.');
      }
      if ($this->mandate->hasSubscription()) {
        return $isPlan
          ? ts('Cancelling this payment plan sets it to Cancelled and stops its GoCardless subscription. The Direct Debit mandate stays active. This cannot be undone: a cancelled payment plan cannot be reopened.')
          : ts('Cancelling this recurring contribution sets it to Cancelled and stops its GoCardless subscription. The Direct Debit mandate stays active. This cannot be undone: a cancelled recurring contribution cannot be reopened.');
      }

      return $isPlan
        ? ts('Cancelling this payment plan sets it to Cancelled. The Direct Debit mandate stays active with GoCardless. This cannot be undone: a cancelled payment plan cannot be reopened.')
        : ts('Cancelling this recurring contribution sets it to Cancelled. The Direct Debit mandate stays active with GoCardless. This cannot be undone: a cancelled recurring contribution cannot be reopened.');
    }

    if ($outcome === Mandate::OUTCOME_CANCELLED) {
      return $isPlan
        ? ts('Cancelling this payment plan sets it to Cancelled. Its instalments will no longer appear in the Direct Debit batch screen. The mandate is set to 0C, so that it goes to the bank in the next cancellations batch. Any instalment already added to a batch will still be collected. This cannot be undone: a cancelled payment plan cannot be reopened.')
        : ts('Cancelling this recurring contribution sets it to Cancelled. Its contributions will no longer appear in the Direct Debit batch screen. The mandate is set to 0C, so that it goes to the bank in the next cancellations batch. Any contribution already added to a batch will still be collected. This cannot be undone: a cancelled recurring contribution cannot be reopened.');
    }

    return $isPlan
      ? ts('Cancelling this payment plan sets it to Cancelled. Its instalments will no longer appear in the Direct Debit batch screen. The mandate stays active. Any instalment already added to a batch will still be collected. This cannot be undone: a cancelled payment plan cannot be reopened.')
      : ts('Cancelling this recurring contribution sets it to Cancelled. Its contributions will no longer appear in the Direct Debit batch screen. The mandate stays active. Any contribution already added to a batch will still be collected. This cannot be undone: a cancelled recurring contribution cannot be reopened.');
  }

  private function describeEarlierPlan(int $planID): string {
    $count = count($this->unpaid[$planID]['Pending'] ?? []);
    if ($count === 0) {
      return ts('plan #%1 has no unpaid instalments. It will be cancelled too.', [1 => $planID]);
    }

    return ts('plan #%1 has one unpaid instalment. It will be cancelled too.', [
      1 => $planID,
      'count' => $count,
      'plural' => 'plan #%1 has %count unpaid instalments. It will be cancelled too.',
    ]);
  }

  /**
   * Names what was sent to GoCardless and may still be collected.
   *
   * Only GoCardless collects on its own. Manual Direct Debit says this in its
   * opening message instead.
   */
  private function describeSubmitted(int $recurID): ?string {
    $contributions = $this->submitted[$recurID] ?? [];
    if (!$this->isGoCardless() || empty($contributions)) {
      return NULL;
    }

    $first = $contributions[0];
    $params = [
      1 => CRM_Utils_Money::format($first['total_amount'], $first['currency']),
      2 => self::formatDate($first['receive_date']),
      3 => implode(', ', array_map(fn($contribution) => ts('%1 due %2', [
        1 => CRM_Utils_Money::format($contribution['total_amount'], $contribution['currency']),
        2 => self::formatDate($contribution['receive_date']),
      ]), $contributions)),
      'count' => count($contributions),
    ];
    if ($recurID !== $this->classification->getRecurID() || $this->classification->isPaymentPlan()) {
      return ts('one instalment (%1, due %2) has been sent to GoCardless and may still be collected.', $params + [
        'plural' => '%count instalments have been sent to GoCardless and may still be collected (%3).',
      ]);
    }

    return ts('one contribution (%1, due %2) has been sent to GoCardless and may still be collected.', $params + [
      'plural' => '%count contributions have been sent to GoCardless and may still be collected (%3).',
    ]);
  }

  /**
   * Names what else is paid with the mandate, and so keeps it active.
   */
  private function describeSharedMandate(): string {
    $sharedWith = $this->mandate->getSharedWith();
    $recurringContributions = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('id', 'contact_id.display_name', 'frequency_unit', 'frequency_interval')
      ->addWhere('id', 'IN', $sharedWith)
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->execute()
      ->indexBy('id');
    $names = Wording::joinWithAnd(array_values(array_unique(array_column((array) $recurringContributions, 'contact_id.display_name'))));

    if (count($sharedWith) > 1) {
      return ts('%1 also pays %2 on this mandate, so the mandate stays active and they keep collecting.', [
        1 => $names,
        2 => Wording::listRecurringContributions($sharedWith),
      ]);
    }

    $other = $recurringContributions[$sharedWith[0]];
    $params = [1 => $names, 2 => $other['id']];
    switch (Classifier::classify($other['id'])->getType()) {
      case Classification::OTHER:
        if ((int) $other['frequency_interval'] === 1 && $other['frequency_unit'] === 'month') {
          return ts('%1 also gives a monthly donation (#%2) on this mandate, so the mandate stays active and the donation keeps collecting.', $params);
        }
        if ((int) $other['frequency_interval'] === 1 && $other['frequency_unit'] === 'year') {
          return ts('%1 also gives a yearly donation (#%2) on this mandate, so the mandate stays active and the donation keeps collecting.', $params);
        }

        return ts('%1 also gives a donation (#%2) on this mandate, so the mandate stays active and the donation keeps collecting.', $params);

      case Classification::WITH_MEMBERSHIP:
        return ts('%1 also pays recurring contribution #%2 on this mandate, so the mandate stays active and that recurring contribution keeps collecting.', $params);

      default:
        return ts('%1 also pays payment plan #%2 on this mandate, so the mandate stays active and that plan keeps collecting.', $params);
    }
  }

  /**
   * Formats a date the way CiviCRM shows dates, without a time.
   */
  public static function formatDate(?string $date): string {
    return empty($date) ? '' : CRM_Utils_Date::customFormat(substr($date, 0, 10), CRM_Core_Config::singleton()->dateformatFull);
  }

  private function isGoCardless(): bool {
    return $this->mandate->getProvider() === 'gocardless';
  }

  private function loadMemberships(): array {
    if (!$this->classification->hasMemberships()) {
      return [];
    }

    $memberships = \Civi\Api4\Membership::get(FALSE)
      ->addSelect('id', 'contact_id', 'contact_id.display_name', 'owner_membership_id', 'membership_type_id:label', 'status_id:name', 'status_id:label', 'start_date', 'end_date')
      ->addWhere('id', 'IN', $this->classification->getMembershipIDs())
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->execute()
      ->indexBy('id');

    $rows = [];
    foreach ($this->classification->getMembershipIDs() as $membershipID) {
      $membership = $memberships[$membershipID] ?? NULL;
      if ($membership === NULL) {
        continue;
      }

      $type = $membership['membership_type_id:label'];
      $rows[] = [
        'id' => $membershipID,
        'contact_id' => (int) $membership['contact_id'],
        'type' => $type,
        'label' => empty($membership['owner_membership_id']) ? $type : ts('%1 (%2, inherited)', [1 => $type, 2 => $membership['contact_id.display_name']]),
        'status' => $membership['status_id:label'],
        'is_ended' => in_array($membership['status_id:name'], Processor::ENDED_STATUSES, TRUE),
        'start_date' => (string) $membership['start_date'],
        'end_date' => (string) $membership['end_date'],
        'start_date_display' => self::formatDate($membership['start_date']),
        'end_date_display' => self::formatDate($membership['end_date']),
      ];
    }

    foreach ($rows as &$row) {
      $row['too_early_hint'] = ts('The end date cannot be before the start date of %1 (%2).', [
        1 => $row['type'],
        2 => $row['start_date_display'],
      ]);
    }

    return $rows;
  }

  private function getUnpaidContributions(): array {
    $contributions = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('id', 'contribution_recur_id', 'total_amount', 'currency', 'receive_date', 'contribution_status_id:name')
      ->addWhere('contribution_recur_id', 'IN', $this->classification->getRecurIDsToCancel())
      ->addWhere('contribution_status_id:name', 'IN', ['Pending', 'Partially paid', 'Failed'])
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->addOrderBy('receive_date')
      ->addOrderBy('id')
      ->execute();

    $unpaid = [];
    foreach ($contributions as $contribution) {
      $unpaid[$contribution['contribution_recur_id']][$contribution['contribution_status_id:name']][] = $contribution;
    }

    return $unpaid;
  }

  private function getSubmittedContributions(): array {
    $ids = array_merge([], ...array_values($this->mandate->getSubmittedContributionIDs()));
    if (empty($ids)) {
      return [];
    }

    $contributions = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('id', 'contribution_recur_id', 'total_amount', 'currency', 'receive_date')
      ->addWhere('id', 'IN', $ids)
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->addOrderBy('receive_date')
      ->addOrderBy('id')
      ->execute();

    $submitted = [];
    foreach ($contributions as $contribution) {
      $submitted[$contribution['contribution_recur_id']][] = $contribution;
    }

    return $submitted;
  }

}
