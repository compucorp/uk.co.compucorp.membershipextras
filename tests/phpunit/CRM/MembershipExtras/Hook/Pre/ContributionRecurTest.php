<?php

use CRM_MembershipExtras_Test_Entity_PaymentPlanMembershipOrder as PaymentPlanMembershipOrder;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Fabricator_PaymentPlanOrder as PaymentPlanOrderFabricator;

/**
 * Class CRM_MembershipExtras_Hook_Pre_ContributionRecurTest
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_Pre_ContributionRecurTest extends BaseHeadlessTest {

  public function testPreventUpdatingNextScheduledContributionDateForSupportedRecurContribution() {
    $offlinePaymentProcessorId = civicrm_api3('PaymentProcessor', 'getvalue', [
      'return' => 'id',
      'name' => 'Offline Recurring Contribution',
      'is_test' => 0,
    ]);

    $recurringContributionID = civicrm_api3('ContributionRecur', 'create', [
      'contact_id' => 1,
      'amount' => 10,
      'frequency_interval' => 1,
      'payment_processor_id' => 'Offline Recurring Contribution',
      'next_sched_contribution_date' => date('Y-m-d', strtotime('+1 month')),
    ])['id'];

    $paymentPlanParams = [
      'next_sched_contribution_date' => date('Y-m-d', strtotime('+1 month')),
      'payment_processor_id' => $offlinePaymentProcessorId,
    ];

    $hook = new CRM_MembershipExtras_Hook_Pre_ContributionRecur('edit', $recurringContributionID, $paymentPlanParams);
    $hook->preProcess();

    $this->assertFalse(array_key_exists('next_sched_contribution_date', $paymentPlanParams));
  }

  /**
   * Core clears the date by passing 'null', which reaches the pre hook as an
   * empty string in CiviCRM 6.4. None of the empty values may get through.
   *
   * @dataProvider emptyNextScheduledContributionDateProvider
   */
  public function testPreventClearingNextScheduledContributionDateForSupportedRecurContribution($emptyValue) {
    $offlinePaymentProcessorId = civicrm_api3('PaymentProcessor', 'getvalue', [
      'return' => 'id',
      'name' => 'Offline Recurring Contribution',
      'is_test' => 0,
    ]);

    $recurringContributionID = civicrm_api3('ContributionRecur', 'create', [
      'contact_id' => 1,
      'amount' => 10,
      'frequency_interval' => 1,
      'payment_processor_id' => 'Offline Recurring Contribution',
    ])['id'];

    $paymentPlanParams = [
      'next_sched_contribution_date' => $emptyValue,
      'payment_processor_id' => $offlinePaymentProcessorId,
    ];

    $hook = new CRM_MembershipExtras_Hook_Pre_ContributionRecur('edit', $recurringContributionID, $paymentPlanParams);
    $hook->preProcess();

    $this->assertFalse(array_key_exists('next_sched_contribution_date', $paymentPlanParams));
  }

  public function testKeepingNextScheduledContributionDateForNonSupportedRecurContribution() {
    $dummyPaymentProcessorId = civicrm_api3('PaymentProcessor', 'create', [
      'payment_processor_type_id' => 'Dummy',
      'financial_account_id' => $this->getFinancialAccountID('Payment Processor Account'),
      'name' => 'dummy_processor',
    ])['id'];

    $recurringContributionID = civicrm_api3('ContributionRecur', 'create', [
      'contact_id' => 1,
      'amount' => 10,
      'frequency_interval' => 1,
      'payment_processor_id' => 'dummy_processor',
      'next_sched_contribution_date' => date('Y-m-d', strtotime('+1 month')),
    ])['id'];

    $paymentPlanParams = [
      'next_sched_contribution_date' => date('Y-m-d', strtotime('+1 month')),
      'payment_processor_id' => $dummyPaymentProcessorId,
    ];

    $hook = new CRM_MembershipExtras_Hook_Pre_ContributionRecur('edit', $recurringContributionID, $paymentPlanParams);
    $hook->preProcess();

    $this->assertTrue(array_key_exists('next_sched_contribution_date', $paymentPlanParams));
  }

  /**
   * @dataProvider emptyNextScheduledContributionDateProvider
   */
  public function testKeepingEmptyNextScheduledContributionDateForNonSupportedRecurContribution($emptyValue) {
    $dummyPaymentProcessorId = civicrm_api3('PaymentProcessor', 'create', [
      'payment_processor_type_id' => 'Dummy',
      'financial_account_id' => $this->getFinancialAccountID('Payment Processor Account'),
      'name' => 'dummy_processor',
    ])['id'];

    $recurringContributionID = civicrm_api3('ContributionRecur', 'create', [
      'contact_id' => 1,
      'amount' => 10,
      'frequency_interval' => 1,
      'payment_processor_id' => 'dummy_processor',
    ])['id'];

    $paymentPlanParams = [
      'next_sched_contribution_date' => $emptyValue,
      'payment_processor_id' => $dummyPaymentProcessorId,
    ];

    $hook = new CRM_MembershipExtras_Hook_Pre_ContributionRecur('edit', $recurringContributionID, $paymentPlanParams);
    $hook->preProcess();

    $this->assertTrue(array_key_exists('next_sched_contribution_date', $paymentPlanParams));
    $this->assertSame($emptyValue, $paymentPlanParams['next_sched_contribution_date']);
  }

  public function emptyNextScheduledContributionDateProvider() {
    return [
      'empty string' => [''],
      'string null' => ['null'],
      'NULL' => [NULL],
    ];
  }

  /**
   * A single-instalment plan has reached its number of instalments as soon
   * as one payment is completed, so core tries to clear the next date when
   * that payment completes. On CiviCRM 5.x core's 'null' was already blocked;
   * on 6.4 this fails unless empty values are blocked too.
   */
  public function testCompletingTransactionKeepsNextScheduledContributionDateOnSingleInstalmentPlan() {
    $nextContributionDate = date('Y-m-d', strtotime('+1 year'));
    $paymentPlan = $this->createPendingYearlyPaymentPlan($nextContributionDate);

    civicrm_api3('Contribution', 'completetransaction', [
      'id' => $this->getFirstContributionId($paymentPlan['id']),
      'is_transactional' => FALSE,
    ]);

    $this->assertEquals(
      $nextContributionDate . ' 00:00:00',
      $this->getNextScheduledContributionDate($paymentPlan['id'])
    );
  }

  /**
   * Same as above, for a payment recorded with Payment.create, as when a
   * staff user records a payment.
   */
  public function testRecordingPaymentKeepsNextScheduledContributionDateOnSingleInstalmentPlan() {
    $nextContributionDate = date('Y-m-d', strtotime('+1 year'));
    $paymentPlan = $this->createPendingYearlyPaymentPlan($nextContributionDate);

    civicrm_api3('Payment', 'create', [
      'contribution_id' => $this->getFirstContributionId($paymentPlan['id']),
      'total_amount' => $paymentPlan['amount'],
      'trxn_date' => date('Y-m-d'),
    ]);

    $this->assertEquals(
      $nextContributionDate . ' 00:00:00',
      $this->getNextScheduledContributionDate($paymentPlan['id'])
    );
  }

  /**
   * Creates a yearly (single-instalment) payment plan with one Pending
   * contribution dated today, and sets its next scheduled contribution date.
   *
   * @param string $nextContributionDate
   *
   * @return array
   */
  private function createPendingYearlyPaymentPlan($nextContributionDate) {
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
    $paymentPlanMembershipOrder->paymentPlanFrequency = 'Yearly';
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
    $paymentPlan = PaymentPlanOrderFabricator::fabricate($paymentPlanMembershipOrder);

    // MembershipExtras writes this field with direct SQL, as the pre hook
    // removes it from API and DAO updates.
    CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_contribution_recur SET next_sched_contribution_date = %1 WHERE id = %2',
      [
        1 => [$nextContributionDate, 'String'],
        2 => [$paymentPlan['id'], 'Integer'],
      ]
    );

    return $paymentPlan;
  }

  private function getFirstContributionId($recurringContributionId) {
    return civicrm_api3('Contribution', 'getvalue', [
      'return' => 'id',
      'contribution_recur_id' => $recurringContributionId,
      'options' => ['sort' => 'id ASC', 'limit' => 1],
    ]);
  }

  private function getNextScheduledContributionDate($recurringContributionId) {
    return CRM_Core_DAO::singleValueQuery(
      'SELECT next_sched_contribution_date FROM civicrm_contribution_recur WHERE id = %1',
      [1 => [$recurringContributionId, 'Integer']]
    );
  }

}
