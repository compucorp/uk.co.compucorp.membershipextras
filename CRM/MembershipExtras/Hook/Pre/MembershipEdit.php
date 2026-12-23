<?php

use CRM_MembershipExtras_Hook_Config_OrderCompletion as OrderCompletion;
use CRM_MembershipExtras_Service_MembershipEndDateCalculator as MembershipEndDateCalculator;
use CRM_MembershipExtras_Service_SupportedPaymentProcessors as SupportedPaymentProcessors;

/**
 * Implements hook to be run before a membership is created/edited.
 */
class CRM_MembershipExtras_Hook_Pre_MembershipEdit {

  /**
   * Parameters that will be used to create the membership.
   *
   * @var array
   */
  private $params;

  /**
   * ID of the membership.
   *
   * @var int
   */
  private $id;

  /**
   * We don't want to extend the same membership
   * more than one time if for whatever reason
   * this hook get called more than one time
   * during the same session, so here
   * we keep the list of already extended
   * memberships to achieve that.
   *
   * @var array
   */
  private static $extendedMemberships = [];

  public function __construct($id, &$params) {
    $this->id = $id;
    $this->params = &$params;
  }

  /**
   * Preprocesses parameters used for Membership operations.
   */
  public function preProcess() {
    if (OrderCompletion::isRenewingMemberships()) {
      $this->applyPaymentRules();
      return;
    }

    if ($this->isExtensionPreventedByHook(FALSE, 0)) {
      unset($this->params['end_date'], $this->params['membership_activity_status']);
    }

    if (!in_array($this->id, self::$extendedMemberships)) {
      $isPaymentPlan = $this->isPaymentPlanBeingRecordedOnForm();
      $isMembershipRenewal = CRM_Utils_Request::retrieve('action', 'String') & CRM_Core_Action::RENEW;
      if ($isMembershipRenewal && $isPaymentPlan) {
        self::$extendedMemberships[] = $this->id;
        $this->extendPendingPaymentPlanMembershipOnRenewal();
      }
    }

    if ($this->isSupportedPaymentPlanMembership() && !$this->isPaymentPlanCancelled()) {
      $this->verifyMembershipStartDate();
    }
  }

  /**
   * Decides what a completed payment does to the membership.
   *
   * Core is about to add a term to it. That is only right when the membership
   * still waits for the term that this payment pays for:
   * - A Pending membership is activated by core, with the dates it already has.
   * - A membership with an unused term flag gets one term from core.
   * - Any other membership got its term before the payment, so it keeps its
   *   dates.
   *
   * A membership that was cancelled doesn't change at all. Core only gets here
   * with one when the contribution also pays for a membership that is live.
   *
   * @see CRM_MembershipExtras_Service_MembershipTermFlag
   */
  private function applyPaymentRules() {
    $before = OrderCompletion::getMembershipBefore((int) $this->id);
    if ($before === NULL) {
      // Not on the contribution, e.g. inherited from a membership that is. Core
      // copies the dates and status of that one.
      return;
    }

    if (OrderCompletion::isProtected((int) $this->id)) {
      $this->keepMembership($before);
      return;
    }

    if ($this->isPending($before['status_id'])) {
      return;
    }

    $isExtensionPrevented = !OrderCompletion::hasUnpaidTerm((int) $this->id);
    if ($this->isExtensionPreventedByHook($isExtensionPrevented, OrderCompletion::getCompletingContributionID())) {
      $this->keepMembershipDates($before);
      return;
    }

    OrderCompletion::allowTerm((int) $this->id);
  }

  /**
   * Lets other extensions prevent the membership from being extended, e.g.
   * Finance Extras when a credit note paid for part of the contribution.
   */
  private function isExtensionPreventedByHook(bool $preventMembershipDateExtension, int $contributionId): bool {
    $null = NULL;
    CRM_Utils_Hook::singleton()->invoke(
      ['preventMembershipDateExtension', 'contributionId'],
      $preventMembershipDateExtension, $contributionId, $null, $null, $null, $null,
      'membershipextras_preventMembershipDateExtension'
    );

    return $preventMembershipDateExtension;
  }

  /**
   * Keeps the membership's dates, and the status that goes with them.
   *
   * The dates are set rather than removed, because core also writes them to the
   * membership log. Without membership_activity_status core adds no renewal
   * activity.
   *
   * @param array $before
   *   The membership before core changed it.
   */
  private function keepMembershipDates(array $before) {
    if ($this->isStatusSetByHand($before)) {
      $this->keepMembership($before);
      return;
    }

    $this->putBackDates($before);

    $status = CRM_Member_BAO_MembershipStatus::getMembershipStatusByDate(
      $before['start_date'],
      $before['end_date'],
      $before['join_date'],
      'now',
      TRUE,
      $this->params['membership_type_id'] ?? $before['membership_type_id'],
      $this->params
    );
    $this->params['status_id'] = $status['id'] ?? $before['status_id'];
  }

  /**
   * Keeps the membership's dates and the status that staff gave it.
   *
   * @param array $before
   *   The membership before core changed it.
   */
  private function keepMembership(array $before) {
    $this->putBackDates($before);
    $this->params['status_id'] = $before['status_id'];
    $this->params['is_override'] = $before['is_override'];
    $this->params['status_override_end_date'] = $before['status_override_end_date'] ?: 'null';
  }

  private function putBackDates(array $before) {
    foreach (['join_date', 'start_date', 'end_date'] as $dateField) {
      $this->params[$dateField] = empty($before[$dateField]) ? 'null' : CRM_Utils_Date::isoToMysql($before[$dateField]);
    }
    unset($this->params['log_start_date'], $this->params['membership_activity_status']);
  }

  private function isPending(int $statusID): bool {
    return $statusID === (int) CRM_Core_PseudoConstant::getKey('CRM_Member_BAO_Membership', 'status_id', 'Pending');
  }

  /**
   * Did staff set the status, rather than the membership's dates?
   *
   * A Cancelled or Deceased status is never worked out from the dates, so it
   * counts even when the override isn't set.
   */
  private function isStatusSetByHand(array $before): bool {
    return !empty($before['is_override'])
      || CRM_MembershipExtras_Service_CancelledMembershipStatus::includes($before['status_id']);
  }

  /**
   * Determines if the payment for a membership
   * subscription is paid by a supported payment
   * processor.
   *
   * @return bool
   */
  private function isSupportedPaymentPlanMembership() {
    $recContributionID = $this->getRecurringContributionFromMembership($this->id);

    if ($recContributionID === NULL) {
      return FALSE;
    }

    $recurringContribution = civicrm_api3('ContributionRecur', 'get', [
      'sequential' => 1,
      'id' => $recContributionID,
    ])['values'][0];

    $isSupportedPaymentProcessor = SupportedPaymentProcessors::isSupportedPaymentProcessor($recurringContribution['payment_processor_id'] ?? NULL);
    if ($isSupportedPaymentProcessor) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Obtains recurring contribution from the membership.
   *
   * @param $membershipID
   *
   * @return mixed|null
   * @throws \CiviCRM_API3_Exception
   */
  private function getRecurringContributionFromMembership($membershipID) {
    $membership = civicrm_api3('Membership', 'getsingle', [
      'sequential' => 1,
      'id' => $membershipID,
      'options' => ['limit' => 0],
    ]);
    $recurringContributionID = CRM_Utils_Array::value('contribution_recur_id', $membership, NULL);
    if (!empty($recurringContributionID)) {
      return $recurringContributionID;
    }

    $result = civicrm_api3('LineItem', 'get', [
      'sequential' => 1,
      'entity_id' => $membershipID,
      'contribution_id' => ['IS NULL' => 1],
      'options' => ['limit' => 0],
      'api.ContributionRecurLineItem.get' => [
        'sequential' => 1,
        'line_item_id' => '$value.id',
        'options' => ['limit' => 0],
      ],
    ]);

    if ($result['count'] < 1) {
      return NULL;
    }

    $line = $result['values'][0];
    if ($line['api.ContributionRecurLineItem.get']['count'] < 1) {
      return NULL;
    }

    $recurringLine = $line['api.ContributionRecurLineItem.get']['values'][0];

    return $recurringLine['contribution_recur_id'];
  }

  /**
   * Was the membership kept after its payment plan was cancelled?
   *
   * Nothing renews it any more, so staff choose its start date themselves.
   *
   * A membership that was detached from its plan doesn't point at one, so the
   * latest plan that had it counts. That is not always the plan that
   * getRecurringContributionFromMembership() finds: on a plan that was renewed
   * it finds the first period, which is Completed.
   */
  private function isPaymentPlanCancelled(): bool {
    $planStatusID = CRM_Core_DAO::singleValueQuery("
      SELECT ccr.contribution_status_id
        FROM civicrm_membership cm
   LEFT JOIN civicrm_line_item cli ON cli.entity_id = cm.id AND cli.entity_table = 'civicrm_membership'
   LEFT JOIN membershipextras_subscription_line msl ON msl.line_item_id = cli.id
  INNER JOIN civicrm_contribution_recur ccr ON ccr.id = COALESCE(cm.contribution_recur_id, msl.contribution_recur_id)
       WHERE cm.id = %1
    ORDER BY ccr.id DESC
       LIMIT 1
    ", [1 => [$this->id, 'Integer']]);

    return (int) $planStatusID === (int) CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', 'Cancelled');
  }

  /**
   * Determines if the membership is paid using payment plan option.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  private function isPaymentPlanBeingRecordedOnForm() {
    $isSavingContribution = CRM_Utils_Request::retrieve('record_contribution', 'Int');
    $contributionIsPaymentPlan = CRM_Utils_Request::retrieve('contribution_type_toggle', 'String') === 'payment_plan';

    if ($isSavingContribution && $contributionIsPaymentPlan) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   *
   * Extends the payment plan membership
   * for renewal.
   *
   */
  public function extendPendingPaymentPlanMembershipOnRenewal() {
    $pendingStatusValue = civicrm_api3('OptionValue', 'getvalue', [
      'return' => 'value',
      'option_group_id' => 'contribution_status',
      'name' => 'Pending',
    ]);
    $isPaymentPending = (CRM_Utils_Request::retrieve('contribution_status_id', 'String') === $pendingStatusValue);
    if (!$isPaymentPending) {
      return;
    }

    $this->params['end_date'] = MembershipEndDateCalculator::calculate($this->id);
  }

  /**
   * Checks if the start_date set in $params array is changed and if so, if it
   * makes sense within payment plan. If not, it corrects it.
   */
  private function verifyMembershipStartDate() {
    if (empty($this->params['start_date']) || $this->startDateSetInForm()) {
      return;
    }

    $membershipStartDate = $this->getCurrentMembershipStartDate();
    if ($this->params['start_date'] == $membershipStartDate) {
      return;
    }

    $this->params['start_date'] = $membershipStartDate;
  }

  /**
   * Checks if start_date has been sent on a form by checkin if the value is on
   * the request.
   *
   * @return bool
   */
  private function startDateSetInForm() {
    try {
      $startDateFromForm = CRM_Utils_Request::retrieve('start_date', 'Date');
    }
    catch (CRM_Core_Exception $e) {
      return FALSE;
    }

    if (empty($startDateFromForm)) {
      return FALSE;
    }

    $formDate = new Date($startDateFromForm);
    $paramsDate = new Date($this->params['start_date']);

    if ($formDate === $paramsDate) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Returns start_date of membership to be updated.
   *
   * @return string
   */
  private function getCurrentMembershipStartDate() {
    try {
      $membership = civicrm_api3('Membership', 'getsingle', [
        'sequential' => 1,
        'id' => $this->id,
      ]);
    }
    catch (Exception $e) {
      return '';
    }

    return $membership['start_date'];
  }

}
