<?php

use CRM_MembershipExtras_Service_PaymentPlanStatusCalculator as PaymentPlanStatusCalculator;
use CRM_MembershipExtras_Test_Entity_PaymentPlanMembershipOrder as PaymentPlanMembershipOrder;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Fabricator_PaymentPlanOrder as PaymentPlanOrderFabricator;

/**
 * Class CRM_MembershipExtras_Service_PaymentPlanStatusCalculatorTest
 *
 * @group headless
 */
class CRM_MembershipExtras_Service_PaymentPlanStatusCalculatorTest extends BaseHeadlessTest {

  public function testPlanWithNoCompletedPaymentIsPending() {
    $paymentPlan = $this->createPaymentPlan('Monthly');

    $this->assertEquals('Pending', (new PaymentPlanStatusCalculator($paymentPlan['id']))->calculate());
  }

  public function testMultipleInstalmentPlanWithSomePaymentsCompletedIsInProgress() {
    $paymentPlan = $this->createPaymentPlan('Monthly');
    $this->setPaymentStatusInDatabase($paymentPlan['id'], 1, 'Completed');

    $this->assertEquals('In Progress', (new PaymentPlanStatusCalculator($paymentPlan['id']))->calculate());
  }

  public function testMultipleInstalmentPlanWithPartiallyPaidPaymentIsInProgress() {
    $paymentPlan = $this->createPaymentPlan('Monthly');
    $this->setPaymentStatusInDatabase($paymentPlan['id'], 1, 'Partially paid');

    $this->assertEquals('In Progress', (new PaymentPlanStatusCalculator($paymentPlan['id']))->calculate());
  }

  public function testMultipleInstalmentPlanWithAllPaymentsCompletedIsCompleted() {
    $paymentPlan = $this->createPaymentPlan('Monthly');
    $this->setPaymentStatusInDatabase($paymentPlan['id'], 12, 'Completed');

    $this->assertEquals('Completed', (new PaymentPlanStatusCalculator($paymentPlan['id']))->calculate());
  }

  /**
   * A single-instalment plan is renewed on the same plan every period, so it
   * never completes.
   */
  public function testSingleInstalmentPlanWithItsPaymentCompletedIsInProgress() {
    $paymentPlan = $this->createPaymentPlan('Yearly');
    $this->setPaymentStatusInDatabase($paymentPlan['id'], 1, 'Completed');

    $this->assertEquals('In Progress', (new PaymentPlanStatusCalculator($paymentPlan['id']))->calculate());
  }

  public function testCancelledPlanIsNotRecalculated() {
    $paymentPlan = $this->createPaymentPlan('Monthly');
    $this->setPlanStatusInDatabase($paymentPlan['id'], 'Cancelled');

    $this->assertNull((new PaymentPlanStatusCalculator($paymentPlan['id']))->calculate());
  }

  /**
   * Sites installed since CiviCRM 5.55 have no "In Progress" in the
   * contribution_status option group. The plan statuses are read from
   * contribution_recur_status, which has held them since 5.15.
   */
  public function testStatusIsCalculatedWithoutInProgressInContributionStatusGroup() {
    civicrm_api3('OptionValue', 'get', [
      'option_group_id' => 'contribution_status',
      'name' => 'In Progress',
      'api.OptionValue.delete' => ['id' => '$value.id'],
    ]);
    $paymentPlan = $this->createPaymentPlan('Monthly');
    $this->setPaymentStatusInDatabase($paymentPlan['id'], 1, 'Completed');
    $this->setPlanStatusInDatabase($paymentPlan['id'], 'In Progress');

    $this->assertEquals('In Progress', (new PaymentPlanStatusCalculator($paymentPlan['id']))->calculate());
  }

  /**
   * Updating a plan through the API recalculates its status in the pre hook
   * and saves the ID of the matching contribution_recur_status value.
   */
  public function testUpdatingPlanSavesRecalculatedStatusFromRecurStatusGroup() {
    civicrm_api3('OptionValue', 'get', [
      'option_group_id' => 'contribution_status',
      'name' => 'In Progress',
      'api.OptionValue.delete' => ['id' => '$value.id'],
    ]);
    $paymentPlan = $this->createPaymentPlan('Monthly');
    $this->setPaymentStatusInDatabase($paymentPlan['id'], 1, 'Completed');

    civicrm_api3('ContributionRecur', 'create', [
      'id' => $paymentPlan['id'],
      'amount' => $paymentPlan['amount'],
    ]);

    $savedStatusId = CRM_Core_DAO::singleValueQuery(
      'SELECT contribution_status_id FROM civicrm_contribution_recur WHERE id = %1',
      [1 => [$paymentPlan['id'], 'Integer']]
    );
    $inProgressRecurStatusId = civicrm_api3('OptionValue', 'getvalue', [
      'return' => 'value',
      'option_group_id' => 'contribution_recur_status',
      'name' => 'In Progress',
    ]);
    $this->assertEquals($inProgressRecurStatusId, $savedStatusId);
  }

  /**
   * Creates a Pending payment plan with all its contributions Pending.
   *
   * @param string $frequency
   *   'Yearly' (1 instalment) or 'Monthly' (12 instalments).
   *
   * @return array
   */
  private function createPaymentPlan($frequency) {
    $membershipType = MembershipTypeFabricator::fabricate([
      'name' => 'Yearly Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 120,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ]);
    $priceFieldValue = civicrm_api3('PriceFieldValue', 'get', [
      'sequential' => 1,
      'membership_type_id' => $membershipType['id'],
      'options' => ['limit' => 1],
    ])['values'][0];

    $paymentPlanMembershipOrder = new PaymentPlanMembershipOrder();
    $paymentPlanMembershipOrder->membershipStartDate = date('Y-m-d');
    $paymentPlanMembershipOrder->paymentPlanFrequency = $frequency;
    $paymentPlanMembershipOrder->paymentPlanStatus = 'Pending';
    $paymentPlanMembershipOrder->lineItems[] = [
      'entity_table' => 'civicrm_membership',
      'price_field_id' => $priceFieldValue['price_field_id'],
      'price_field_value_id' => $priceFieldValue['id'],
      'label' => $membershipType['name'],
      'qty' => 1,
      'unit_price' => $priceFieldValue['amount'],
      'line_total' => $priceFieldValue['amount'],
      'financial_type_id' => 'Member Dues',
      'non_deductible_amount' => 0,
      'auto_renew' => 1,
    ];

    return PaymentPlanOrderFabricator::fabricate($paymentPlanMembershipOrder);
  }

  /**
   * Sets the status of the plan's first payments without running any hooks.
   *
   * @param int $paymentPlanId
   * @param int $numberOfPayments
   * @param string $statusName
   */
  private function setPaymentStatusInDatabase($paymentPlanId, $numberOfPayments, $statusName) {
    $contributions = civicrm_api3('Contribution', 'get', [
      'return' => ['id'],
      'contribution_recur_id' => $paymentPlanId,
      'options' => ['sort' => 'id ASC', 'limit' => $numberOfPayments],
    ])['values'];

    CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_contribution SET contribution_status_id = %1 WHERE id IN (' . implode(',', array_map('intval', array_keys($contributions))) . ')',
      [1 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $statusName), 'Integer']]
    );
  }

  /**
   * Sets the plan's status without running any hooks.
   *
   * @param int $paymentPlanId
   * @param string $statusName
   */
  private function setPlanStatusInDatabase($paymentPlanId, $statusName) {
    CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_contribution_recur SET contribution_status_id = %1 WHERE id = %2',
      [
        1 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $statusName), 'Integer'],
        2 => [$paymentPlanId, 'Integer'],
      ]
    );
  }

}
