<?php
use CRM_MembershipExtras_Service_SupportedPaymentProcessors as SupportedPaymentProcessors;
use CRM_MembershipExtras_Helper_RecurringContributionHelper as RecurringContributionHelper;

/**
 * Implements post-process hooks on ContributionRecur entity.
 */
class CRM_MembershipExtras_Hook_Post_ContributionRecur {

  /**
   * Reference to the recurring contribution's BAO that was stored.
   *
   * @var \CRM_Contribute_BAO_ContributionRecur
   */
  private $contributionRecurBAO;

  /**
   * CRM_MembershipExtras_Hook_Post_ContributionRecur constructor.
   *
   * @param $contribution
   */
  public function __construct($contribution) {
    try {
      $this->contributionRecurBAO = CRM_Contribute_BAO_ContributionRecur::findById($contribution->id ?? $contribution['id']);
    }
    catch (Throwable $e) {
    }
  }

  /**
   * Post processes recurring contribution entity.
   */
  public function postProcess() {
    if (empty($this->contributionRecurBAO)) {
      return;
    }

    $isSupportedPaymentPlan = SupportedPaymentProcessors::isSupportedPaymentProcessor($this->contributionRecurBAO->payment_processor_id);
    if (!$isSupportedPaymentPlan) {
      return;
    }

    $this->turnOffAutoRenewOfCancelledPlanLines();

    if (!RecurringContributionHelper::isRecurringContributionLinkedToMembership($this->contributionRecurBAO->id)) {
      return;
    }

    $this->updateLineItemEndDates();
  }

  /**
   * Turns auto-renew off on the lines of a cancelled plan that doesn't renew.
   *
   * The pre hook turns it off on the plan itself when the plan is cancelled. If
   * staff turn it back on, the lines are left alone.
   */
  private function turnOffAutoRenewOfCancelledPlanLines() {
    $planStatus = CRM_Core_PseudoConstant::getName('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $this->contributionRecurBAO->contribution_status_id);
    if ($planStatus !== 'Cancelled' || $this->contributionRecurBAO->auto_renew) {
      return;
    }

    $line = new CRM_MembershipExtras_DAO_ContributionRecurLineItem();
    $line->contribution_recur_id = $this->contributionRecurBAO->id;
    $line->auto_renew = 1;
    $line->find();
    while ($line->fetch()) {
      CRM_MembershipExtras_BAO_ContributionRecurLineItem::create([
        'id' => $line->id,
        'auto_renew' => 0,
      ]);
    }
  }

  /**
   * Updates end dates for line items associated to the recurring contribution.
   */
  private function updateLineItemEndDates() {
    $contributionStatus = CRM_Contribute_PseudoConstant::contributionStatus($this->contributionRecurBAO->contribution_status_id, 'name');

    if ($contributionStatus === 'Completed' && $this->contributionRecurBAO->installments > 1) {
      $subscriptionLines = $this->getSubscriptionLines();

      foreach ($subscriptionLines as $line) {
        if (!empty($line['start_date']) && empty($line['end_date'])) {
          civicrm_api3('ContributionRecurLineItem', 'create', [
            'id' => $line['id'],
            'end_date' => $this->calculateSubscriptionLineItemEndDate($line),
          ]);
        }
      }
    }
  }

  /**
   * Returns LineItems associated to a recurring contribution
   *
   * @return array
   */
  private function getSubscriptionLines() {
    $result = civicrm_api3('ContributionRecurLineItem', 'get', [
      'sequential' => 1,
      'contribution_recur_id' => $this->contributionRecurBAO->id,
      'options' => ['limit' => 0],
      'api.LineItem.getsingle' => [
        'id' => '$value.line_item_id',
        'entity_table' => ['IS NOT NULL' => 1],
        'entity_id' => ['IS NOT NULL' => 1],
      ],
    ]);

    if ($result['count']) {
      return $result['values'];
    }

    return [];
  }

  private function calculateSubscriptionLineItemEndDate($subscriptionLineItem) {
    $entityTable = $subscriptionLineItem['api.LineItem.getsingle']['entity_table'];
    if ($entityTable == 'civicrm_membership') {
      $membershipId = $subscriptionLineItem['api.LineItem.getsingle']['entity_id'];
      return civicrm_api3('Membership', 'getvalue', [
        'return' => 'end_date',
        'id' => $membershipId,
      ]);
    }
    else {
      return $this->contributionRecurBAO->end_date;
    }
  }

}
