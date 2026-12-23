<?php

use CRM_MembershipExtras_Service_RecurringContributionCancellation_Answers as Answers;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification as Classification;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate as Mandate;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Wording as Wording;

/**
 * Records what a cancellation changed, and why.
 *
 * It is built from what really changed, not from what staff asked for, so a
 * colleague can rely on it later.
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_Activity {

  public const ACTIVITY_TYPE = 'cancel_payment_plan';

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
   * @param array[] $membershipsBefore
   *   Keyed by membership ID.
   * @param array[] $membershipsAfter
   *   Keyed by membership ID.
   * @param array[] $pendingContributions
   *   The contributions that were Pending before.
   * @param bool $areContributionsCancelled
   */
  public function create(array $membershipsBefore, array $membershipsAfter, array $pendingContributions, bool $areContributionsCancelled): void {
    $ownerID = (int) CRM_Core_DAO::getFieldValue('CRM_Contribute_DAO_ContributionRecur', $this->classification->getRecurID(), 'contact_id');
    $subject = $this->classification->isPaymentPlan() ? ts('Payment plan #%1 cancelled', [1 => $this->classification->getRecurID()])
      : ts('Recurring contribution #%1 cancelled', [1 => $this->classification->getRecurID()]);
    $details = array_merge(
      $this->describeReason(),
      $this->describeMemberships($membershipsBefore, $membershipsAfter),
      $this->describeEarlierPlans(),
      Wording::describeEarlierSubscriptions($this->mandate),
      $this->describeContributions($pendingContributions, $areContributionsCancelled),
      [Wording::describeMandate($this->mandate)]
    );

    \Civi\Api4\Activity::create(FALSE)
      ->addValue('activity_type_id:name', self::ACTIVITY_TYPE)
      ->addValue('subject', $subject)
      ->addValue('details', '<ul><li>' . implode('</li><li>', array_map('htmlspecialchars', $details)) . '</li></ul>')
      ->addValue('status_id:name', 'Completed')
      ->addValue('activity_date_time', CRM_Utils_Time::date('Y-m-d H:i:s'))
      ->addValue('source_contact_id', CRM_Core_Session::getLoggedInContactID() ?: $ownerID)
      ->addValue('target_contact_id', array_values(array_unique(array_merge([$ownerID], array_column($membershipsBefore, 'contact_id')))))
      ->addValue('source_record_id', $this->classification->getRecurID())
      ->execute();
  }

  private function describeReason(): array {
    return $this->classification->hasMemberships() ? [ts('Reason: %1', [1 => $this->answers->getReasonLabel()])] : [];
  }

  private function describeMemberships(array $before, array $after): array {
    $lines = [];
    foreach ($before as $membershipID => $old) {
      $name = [
        1 => $old['membership_type_id:label'],
        2 => $old['contact_id.display_name'],
        3 => $membershipID,
      ];
      if (!isset($after[$membershipID])) {
        // For example when the relationship that it was inherited through is no
        // longer active.
        $lines[] = ts('%1 membership of %2 (ID %3) deleted by CiviCRM, because it can no longer be inherited', $name);
        continue;
      }

      $new = $after[$membershipID];
      if ($new['status_id:name'] !== $old['status_id:name']) {
        $lines[] = ts('%1 membership of %2 (ID %3) set to Cancelled', $name);
      }
      elseif ($this->answers->isMemberLeaving()) {
        $lines[] = ts('%1 membership of %2 (ID %3) was already %4, not changed', $name + [4 => $old['status_id:name']]);
      }
      else {
        $lines[] = ts('%1 membership of %2 (ID %3) detached, status and dates unchanged', $name);
      }

      if ($new['end_date'] !== $old['end_date']) {
        $dates = [4 => $this->formatDate($old['end_date']), 5 => $this->formatDate($new['end_date'])];
        $lines[] = ts('End date of the %1 membership of %2 (ID %3) changed from %4 to %5', $name + $dates);
      }
    }

    return $lines;
  }

  private function formatDate(?string $date): string {
    return empty($date) ? ts('no end date') : CRM_Utils_Date::customFormat($date);
  }

  private function describeEarlierPlans(): array {
    return array_map(fn($planID) => ts('Earlier plan #%1 cancelled', [1 => $planID]), $this->classification->getEarlierOpenPlanIDs());
  }

  private function describeContributions(array $contributions, bool $areCancelled): array {
    if (empty($contributions)) {
      return [ts('No unpaid contributions')];
    }

    $count = [
      1 => count($contributions),
      2 => CRM_Utils_Money::format(array_sum(array_column($contributions, 'total_amount')), $contributions[0]['currency']),
    ];

    return [$areCancelled ? ts('Unpaid contributions cancelled: %1 (%2)', $count) : ts('Unpaid contributions left open: %1 (%2)', $count)];
  }

}
