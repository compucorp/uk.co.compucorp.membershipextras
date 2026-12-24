<?php

use CRM_MembershipExtras_Service_SupportedPaymentProcessors as SupportedPaymentProcessors;
use CRM_MembershipExtras_Service_PaymentPlanStatusCalculator as PaymentPlanStatusCalculator;
use CRM_MembershipExtras_Helper_RecurringContributionHelper as RecurringContributionHelper;

/**
 * Implements pre hook on ContributionRecur entity.
 */
class CRM_MembershipExtras_Hook_Pre_ContributionRecur {

  /**
   * Operation being performed.
   *
   * @var string
   */
  private $operation;

  /**
   * Current data for the recurring contribution, if it's being updated.
   *
   * @var array
   */
  private $recurringContribution;

  /**
   * List of parameters that are being used to create/update the recurring
   * contribution.
   *
   * @var array
   */
  private $params;

  /**
   * CRM_MembershipExtras_Hook_Pre_ContributionRecur constructor.
   *
   * @param string $op
   * @param int $id
   * @param array $params
   */
  public function __construct($op, $id, &$params) {
    $this->operation = $op;
    $this->recurringContribution = $this->getRecurringContribution($id);
    $this->params = &$params;
  }

  /**
   * Loads the data for the given recurring contribution ID and returns it.
   *
   * @param int $id
   *
   * @return array
   */
  private function getRecurringContribution($id) {
    if (empty($id)) {
      return [];
    }

    return civicrm_api3('ContributionRecur', 'getsingle', [
      'sequential' => 1,
      'id' => $id,
    ]);
  }

  /**
   * Pre-processes the parameters being used to create or update the recurring
   * contribution.
   */
  public function preProcess() {
    if ($this->operation == 'create') {
      $this->calculateCycleDay();
    }

    $paymentProcessorID = CRM_Utils_Array::value('payment_processor_id', $this->recurringContribution, 0);
    $isSupportedPaymentPlan = SupportedPaymentProcessors::isSupportedPaymentProcessor($paymentProcessorID);
    if ($isSupportedPaymentPlan) {
      $this->preventUpdatingNextScheduledContributionDate();
    }

    if ($this->operation == 'edit' && $isSupportedPaymentPlan && $this->isCancelledPlanBeingCompleted()
      && RecurringContributionHelper::isRecurringContributionLinkedToMembership($this->recurringContribution['id'])
    ) {
      $this->keepPaymentPlanCancelled();
    }

    $forceCancellation = (bool) CRM_Utils_Request::retrieve('force_cancellation', 'String');
    if ($this->operation == 'edit' && $isSupportedPaymentPlan
      && RecurringContributionHelper::isRecurringContributionLinkedToMembership($this->recurringContribution['id']) && !$forceCancellation
    ) {
      $this->rectifyPaymentPlanStatus();
    }

    // Comes last, because the status can still change above.
    if ($this->operation == 'edit' && $isSupportedPaymentPlan && $this->isPlanBeingCancelled()) {
      $this->params['auto_renew'] = 0;
    }
  }

  private function calculateCycleDay() {
    if (!empty($this->params['start_date']) && !empty($this->params['frequency_unit'])) {
      $this->params['cycle_day'] =
        CRM_MembershipExtras_Service_CycleDayCalculator::calculate($this->params['start_date'], $this->params['frequency_unit']);
    }
  }

  /**
   * Prevents any update to 'next_sched_contribution_date' field through API or DAO.
   * We do this since we don't want CiviCRM core or webform_civicrm module to alter
   * the value of this field, any update to it should only happen through Membershipextras,
   * since this field has an impact on auto-renewal.
   * This also means that Membershipextras cannot alter the value of
   * this field through DAO or API, but rather through direct SQL query
   * or otherwise the value will be unset here.
   *
   * The key is removed whatever its value, including an empty one, so core
   * cannot clear the field either. CiviCRM core clears it when it thinks a
   * plan has reached its number of instalments, and in CiviCRM 6.4
   * (ContributionRecur::add() going through CRM_Core_DAO::writeRecord())
   * core's 'null' reaches this hook as an empty string.
   */
  private function preventUpdatingNextScheduledContributionDate() {
    if (array_key_exists('next_sched_contribution_date', $this->params)) {
      unset($this->params['next_sched_contribution_date']);
    }
  }

  /**
   * Checks if a cancelled payment plan is being marked as completed.
   *
   * CiviCRM core does this when a payment recorded after cancellation pays
   * the last instalment, e.g. a Direct Debit payment already sent to the bank.
   *
   * @return bool
   */
  private function isCancelledPlanBeingCompleted() {
    return $this->getCurrentPlanStatus() === 'Cancelled'
      && $this->getNewPlanStatus() === PaymentPlanStatusCalculator::CONTRIBUTION_STATUS_COMPLETED;
  }

  /**
   * Checks if a payment plan that isn't cancelled yet is being cancelled.
   *
   * A plan that is already cancelled doesn't count, so staff can still turn its
   * auto-renew back on.
   *
   * @return bool
   */
  private function isPlanBeingCancelled() {
    return $this->getCurrentPlanStatus() !== 'Cancelled' && $this->getNewPlanStatus() === 'Cancelled';
  }

  /**
   * Gets the name of the status the plan has now.
   *
   * @return string|null
   */
  private function getCurrentPlanStatus() {
    return $this->getPlanStatusName($this->recurringContribution['contribution_status_id'] ?? NULL);
  }

  /**
   * Gets the name of the status the plan is being saved with.
   *
   * @return string|null
   *   NULL if the status isn't being saved.
   */
  private function getNewPlanStatus() {
    return $this->getPlanStatusName($this->params['contribution_status_id'] ?? NULL);
  }

  /**
   * Gets the name of a plan status.
   *
   * Plan statuses come from the recurring contribution status options, not the
   * contribution ones (CIVIMM-593).
   *
   * @param int|string|null $status
   *   The status ID, or its name.
   *
   * @return string|null
   */
  private function getPlanStatusName($status) {
    if (empty($status)) {
      return NULL;
    }

    $planStatuses = CRM_Contribute_BAO_ContributionRecur::buildOptions('contribution_status_id', 'validate');

    return $planStatuses[$status] ?? $status;
  }

  private function keepPaymentPlanCancelled() {
    unset(
      $this->params['contribution_status_id'],
      $this->params['end_date'],
      $this->params['next_sched_contribution_date']
    );
  }

  /**
   * Calculates recurring contribution status.
   */
  private function rectifyPaymentPlanStatus() {
    $paymentPlanStatusCalculator = new PaymentPlanStatusCalculator($this->recurringContribution['id']);
    $newStatus = $paymentPlanStatusCalculator->calculate();

    if ($newStatus == NULL) {
      return;
    }

    $this->params['contribution_status_id'] = CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $newStatus);

    if ($newStatus === PaymentPlanStatusCalculator::CONTRIBUTION_STATUS_COMPLETED && $this->recurringContribution['installments'] > 1) {
      $this->params['end_date'] = $this->generateNewPaymentPlanEndDate();
    }
  }

  /**
   * Generates end date for recurring contribution from last paid contribution.
   *
   * @return string
   */
  private function generateNewPaymentPlanEndDate() {
    $lastPaymentPlanContribution = civicrm_api3('Contribution', 'get', [
      'sequential' => 1,
      'return' => ['receive_date'],
      'contribution_recur_id' => $this->recurringContribution['id'],
      'options' => ['sort' => 'id DESC', 'limit' => 1],
    ]);

    $endDate = NULL;
    if (!empty($lastPaymentPlanContribution['values'][0]['receive_date'])) {
      $endDate = $lastPaymentPlanContribution['values'][0]['receive_date'];
    }

    return $endDate;
  }

}
