<?php

use CRM_MembershipExtras_BAO_ContributionRecurLineItem as ContributionRecurLineItem;
use CRM_MembershipExtras_Helper_RecurringContributionHelper as RecurringContributionHelper;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Activity as Activity;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Answers as Answers;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationException as CancellationException;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification as Classification;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate as Mandate;
use CRM_MembershipExtras_Setup_Manage_PaymentPlanActivityTypes as PaymentPlanActivityTypes;

/**
 * Cancels a recurring contribution and what hangs on it.
 *
 * Either everything is done, or nothing changes in CiviCRM. The payment
 * provider is asked first, because what it cancels can't be undone.
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_Processor {

  /**
   * Memberships with one of these statuses have already ended for good.
   */
  public const ENDED_STATUSES = ['Cancelled', 'Deceased'];

  private const CONTRIBUTION_CANCEL_REASON = 'Cancelled because related recurring contribution was cancelled.';

  /**
   * @var int[]
   */
  private static $recurIDsBeingCancelled = [];

  /**
   * @var \CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification
   */
  private $classification;

  /**
   * @var \CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate
   */
  private $mandate;

  /**
   * @var \CRM_MembershipExtras_Service_RecurringContributionCancellation_Answers
   */
  private $answers;

  public function __construct(Classification $classification, Mandate $mandate, Answers $answers) {
    $this->classification = $classification;
    $this->mandate = $mandate;
    $this->answers = $answers;
  }

  /**
   * Is this recurring contribution being cancelled right now?
   *
   * Membership Extras works the status of a payment plan out again whenever it
   * is saved, which would undo the cancellation.
   */
  public static function isCancelling(int $recurID): bool {
    return in_array($recurID, self::$recurIDsBeingCancelled, TRUE);
  }

  /**
   * @throws \CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationException
   */
  public function process(): void {
    // During a release this code runs before the upgrade step that adds the
    // activity type. Without it the activity fails, and by then the payment
    // provider has already cancelled the mandate.
    (new PaymentPlanActivityTypes())->create();

    $transaction = new CRM_Core_Transaction(TRUE);
    self::$recurIDsBeingCancelled = $this->classification->getRecurIDsToCancel();
    try {
      $this->checkIsStillActive();
      $membershipsBefore = $this->getMemberships();
      $this->checkEndDate($membershipsBefore);
      $this->mandate->cancel();

      if ($this->answers->isMemberLeaving()) {
        $this->cancelMemberships();
      }
      $this->detachMemberships();
      $pendingContributions = $this->getPendingContributions();
      if ($this->arePendingContributionsCancelled()) {
        $this->cancelContributions($pendingContributions);
      }
      $this->cancelRecurringContributions();

      (new Activity($this->classification, $this->mandate, $this->answers))->create(
        $membershipsBefore,
        $this->getMemberships(),
        $pendingContributions,
        $this->arePendingContributionsCancelled()
      );
      if (!CRM_Core_Transaction::willCommit()) {
        throw new CancellationException(ts('Something that runs when a record is saved has failed.'));
      }
    }
    catch (\Throwable $e) {
      $transaction->rollback();
      throw new CancellationException($e->getMessage(), $this->mandate->isStoppedByProvider(), $e);
    }
    finally {
      $transaction->commit();
      self::$recurIDsBeingCancelled = [];
    }
  }

  /**
   * Stops a second cancellation of the same recurring contribution.
   *
   * Two people can confirm at the same time. The second one waits here until
   * the first one is done.
   */
  private function checkIsStillActive(): void {
    $statusID = CRM_Core_DAO::singleValueQuery(
      'SELECT contribution_status_id FROM civicrm_contribution_recur WHERE id = %1 FOR UPDATE',
      [1 => [$this->classification->getRecurID(), 'Integer']]
    );
    $status = CRM_Core_PseudoConstant::getName('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $statusID);
    if (in_array($status, CRM_Contribute_BAO_ContributionRecur::getInactiveStatuses(), TRUE)) {
      throw new CancellationException(ts('It is already %1.', [1 => $status]));
    }
  }

  /**
   * Are the pending contributions cancelled too?
   *
   * Staff choose for a payment plan. For anything else they always are.
   */
  private function arePendingContributionsCancelled(): bool {
    return !$this->classification->isPaymentPlan() || $this->answers->areInstalmentsCancelled();
  }

  /**
   * Reads the memberships as they are now.
   *
   * @return array[]
   *   Keyed by membership ID.
   */
  private function getMemberships(): array {
    if (!$this->classification->hasMemberships()) {
      return [];
    }

    return (array) \Civi\Api4\Membership::get(FALSE)
      ->addSelect('id', 'contact_id', 'contact_id.display_name', 'membership_type_id:label', 'status_id:name', 'start_date', 'end_date', 'contribution_recur_id')
      ->addWhere('id', 'IN', $this->classification->getMembershipIDs())
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->execute()
      ->indexBy('id');
  }

  /**
   * Checks the new end date before anything is cancelled.
   *
   * The form checks it too, but the memberships can have changed since.
   */
  private function checkEndDate(array $memberships): void {
    $newEndDate = $this->answers->getNewEndDate();
    if ($newEndDate === NULL) {
      return;
    }

    foreach ($memberships as $membership) {
      if (!$this->hasEnded($membership) && !empty($membership['start_date']) && $newEndDate < $membership['start_date']) {
        throw new CancellationException(ts('The end date cannot be before the start date of %1 (%2).', [
          1 => $membership['membership_type_id:label'],
          2 => CRM_Utils_Date::customFormat($membership['start_date']),
        ]));
      }
    }
  }

  private function hasEnded(array $membership): bool {
    return in_array($membership['status_id:name'], self::ENDED_STATUSES, TRUE);
  }

  /**
   * Sets the memberships to Cancelled, for good.
   *
   * Core passes the status and dates of a membership on to the ones inherited
   * from it. Each one is read again here, so an inherited one is only saved
   * when that didn't happen.
   */
  private function cancelMemberships(): void {
    $before = $this->getValuesThatCoreCopies();
    $endedIDs = array_keys(array_filter($this->getMemberships(), [$this, 'hasEnded']));
    foreach ($this->classification->getMembershipIDs() as $membershipID) {
      $membership = $this->getMemberships()[$membershipID] ?? NULL;
      if ($membership === NULL || $this->hasEnded($membership)) {
        continue;
      }

      civicrm_api3('Membership', 'create', [
        'id' => $membershipID,
        'status_id' => 'Cancelled',
        'is_override' => 1,
        'status_override_end_date' => '',
        'end_date' => $this->getEndDateAfterCancelling($membership['end_date'] ?? ''),
      ]);
    }

    foreach ($this->classification->getMembershipIDs() as $membershipID) {
      $this->undoWhatCoreCopied($membershipID, $before[$membershipID] ?? NULL, in_array($membershipID, $endedIDs, TRUE));
    }
  }

  /**
   * Puts back what an inherited membership should not have been given.
   *
   * One that had already ended doesn't change at all. Any other one can have
   * another end date than the membership that it is inherited from. The answer
   * counts for its own date.
   */
  private function undoWhatCoreCopied(int $membershipID, ?array $before, bool $hadEnded): void {
    $now = $this->getValuesThatCoreCopies()[$membershipID] ?? NULL;
    if ($before === NULL || $now === NULL) {
      return;
    }

    $values = $hadEnded ? $before : ['end_date' => $this->getEndDateAfterCancelling($before['end_date'])] + $now;
    if ($values != $now) {
      civicrm_api3('Membership', 'create', $values + ['skipStatusCal' => 1]);
    }
  }

  /**
   * Works out the end date of a membership that is cancelled.
   *
   * Never later than it already is. Without an end date it would go on for
   * ever, so it gets the new one.
   *
   * @param string $endDate
   *   The end date before, or an empty string.
   */
  private function getEndDateAfterCancelling(string $endDate): string {
    $newEndDate = $this->answers->getNewEndDate();

    return $newEndDate !== NULL && ($endDate === '' || $endDate > $newEndDate) ? $newEndDate : $endDate;
  }

  /**
   * Reads what core copies from a membership to the ones inherited from it.
   *
   * @return array[]
   *   Keyed by membership ID.
   */
  private function getValuesThatCoreCopies(): array {
    return array_map(
      fn($values) => array_map(fn($value) => $value ?? '', $values),
      array_column(CRM_Core_DAO::executeQuery(
        'SELECT id, status_id, is_override, status_override_end_date, join_date, start_date, end_date FROM civicrm_membership WHERE id IN (%1)',
        [1 => [implode(',', $this->classification->getMembershipIDs()) ?: 0, 'CommaSeparatedIntegers']]
      )->fetchAll(), NULL, 'id')
    );
  }

  /**
   * Takes the memberships off the recurring contribution.
   *
   * CiviCRM shows "Auto-renew error" on a membership that points at a cancelled
   * one. Saved with SQL, as core does for this field, because saving the
   * membership would work its status out again from its dates.
   *
   * A membership can point at something else that is still active and is not
   * cancelled here. It keeps that link.
   */
  private function detachMemberships(): void {
    $linkedRecurIDs = array_filter(array_map('intval', array_column($this->getMemberships(), 'contribution_recur_id')));
    $others = array_values(array_diff($linkedRecurIDs, $this->classification->getRecurIDsToCancel()));
    $recurIDs = array_diff($linkedRecurIDs, RecurringContributionHelper::filterActive($others));
    if (empty($recurIDs)) {
      return;
    }

    CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_membership SET contribution_recur_id = NULL WHERE id IN (%1) AND contribution_recur_id IN (%2)',
      [
        1 => [implode(',', $this->classification->getMembershipIDs()), 'CommaSeparatedIntegers'],
        2 => [implode(',', $recurIDs), 'CommaSeparatedIntegers'],
      ]
    );
  }

  private function getPendingContributions(): array {
    return (array) \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('id', 'total_amount', 'currency')
      ->addWhere('contribution_recur_id', 'IN', $this->classification->getRecurIDsToCancel())
      ->addWhere('contribution_status_id:name', '=', 'Pending')
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->addOrderBy('id')
      ->execute();
  }

  private function cancelContributions(array $contributions): void {
    foreach ($contributions as $contribution) {
      \Civi\Api4\Contribution::update(FALSE)
        ->addValue('contribution_status_id:name', 'Cancelled')
        ->addValue('cancel_date', CRM_Utils_Time::date('Y-m-d H:i:s'))
        ->addValue('cancel_reason', self::CONTRIBUTION_CANCEL_REASON)
        ->addWhere('id', '=', $contribution['id'])
        ->execute();
    }
  }

  /**
   * Cancels the recurring contribution, and the earlier periods still open.
   *
   * CiviCRM adds its own "Cancel Recurring Contribution" activity here.
   */
  private function cancelRecurringContributions(): void {
    foreach ($this->classification->getEarlierOpenPlanIDs() as $planID) {
      $this->cancelRecurringContribution($planID, NULL);
    }

    $reason = $this->classification->hasMemberships() ? $this->answers->getReasonLabel() : NULL;
    $this->cancelRecurringContribution($this->classification->getRecurID(), $reason);
  }

  private function cancelRecurringContribution(int $recurID, ?string $reason): void {
    civicrm_api3('ContributionRecur', 'cancel', array_filter(['id' => $recurID, 'cancel_reason' => $reason]));
    \Civi\Api4\ContributionRecur::update(FALSE)
      ->addValue('auto_renew', FALSE)
      ->addWhere('id', '=', $recurID)
      ->execute();

    $this->stopRenewingLines($recurID);
  }

  /**
   * Keeps the lines of a plan, but stops them from renewing.
   *
   * The lines of the latest period also get the end date of their membership.
   */
  private function stopRenewingLines(int $recurID): void {
    $lines = CRM_Core_DAO::executeQuery(
      "SELECT sl.id, sl.end_date, sl.is_removed, m.end_date AS membership_end_date
         FROM membershipextras_subscription_line sl
    LEFT JOIN civicrm_line_item li ON li.id = sl.line_item_id AND li.entity_table = 'civicrm_membership'
    LEFT JOIN civicrm_membership m ON m.id = li.entity_id
        WHERE sl.contribution_recur_id = %1",
      [1 => [$recurID, 'Integer']]
    )->fetchAll();

    $isLatestPeriod = $recurID === $this->classification->getRecurID() && !$this->classification->isOldPeriod();
    foreach ($lines as $line) {
      $params = ['id' => $line['id'], 'auto_renew' => 0];
      if ($isLatestPeriod && !$line['is_removed'] && empty($line['end_date']) && !empty($line['membership_end_date'])) {
        $params['end_date'] = CRM_Utils_Date::isoToMysql($line['membership_end_date']);
      }
      ContributionRecurLineItem::create($params);
    }
  }

}
