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
   * Core clears the date by passing 'null'. On CiviCRM 6.4 that reaches the
   * pre hook as an empty string. None of the empty values may get through.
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
    $dummyPaymentProcessorId = $this->createDummyPaymentProcessor();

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
    $dummyPaymentProcessorId = $this->createDummyPaymentProcessor();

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
   * On a single-instalment plan, one completed payment reaches the plan's
   * number of instalments, so core tries to complete the plan and clear its
   * next date whenever a payment completes.
   *
   * @dataProvider paymentCompletionMethodProvider
   */
  public function testCompletingOnlyPaymentKeepsNextDateAndInProgressStatusOnSingleInstalmentPlan($completionMethod) {
    $nextDate = date('Y-m-d', strtotime('+1 year'));
    $paymentPlan = $this->createPaymentPlan('Yearly', $nextDate);

    $this->completePayment($this->getContributionIds($paymentPlan['id'])[0], $completionMethod);

    $this->assertNextScheduledContributionDate($nextDate, $paymentPlan['id']);
    $this->assertPaymentPlanStatus('In Progress', $paymentPlan['id']);
  }

  /**
   * The ESESPRT-281 case: an annual plan that already has a completed payment
   * from last year, and a pending renewal payment on the same plan, which is
   * then completed.
   *
   * @dataProvider paymentCompletionMethodProvider
   */
  public function testCompletingRenewalPaymentKeepsNextDateAndInProgressStatusOnSingleInstalmentPlan($completionMethod) {
    $nextDate = date('Y-m-d', strtotime('+2 years'));
    $paymentPlan = $this->createPaymentPlan('Yearly', $nextDate);
    $this->markPaymentsCompletedInDatabase($paymentPlan['id'], 1);
    $renewalPaymentId = $this->addPendingPayment($paymentPlan, date('Y-m-d', strtotime('+1 year')));

    $this->completePayment($renewalPaymentId, $completionMethod);

    $this->assertNextScheduledContributionDate($nextDate, $paymentPlan['id']);
    $this->assertPaymentPlanStatus('In Progress', $paymentPlan['id']);
  }

  /**
   * @dataProvider paymentCompletionMethodProvider
   */
  public function testCompletingLastPaymentKeepsNextDateAndCompletesTwelveInstalmentPlan($completionMethod) {
    $nextDate = date('Y-m-d', strtotime('+1 year'));
    $paymentPlan = $this->createPaymentPlan('Monthly', $nextDate);
    $contributionIds = $this->getContributionIds($paymentPlan['id']);
    $this->assertCount(12, $contributionIds);
    $this->markPaymentsCompletedInDatabase($paymentPlan['id'], 11);

    $this->completePayment($contributionIds[11], $completionMethod);

    $this->assertNextScheduledContributionDate($nextDate, $paymentPlan['id']);
    $this->assertPaymentPlanStatus('Completed', $paymentPlan['id']);
  }

  public function paymentCompletionMethodProvider() {
    return [
      // What Record Payment and the Direct Debit webhook do.
      'Payment.create' => ['Payment.create'],
      'Contribution.completetransaction' => ['Contribution.completetransaction'],
      'contribution edited to Completed' => ['Contribution.create'],
    ];
  }

  /**
   * Core runs the same "is the plan complete" check when a payment fails, and
   * does not check whether the payment completed or failed.
   */
  public function testFailingPaymentKeepsNextDateOnSingleInstalmentPlanWithEarlierPayment() {
    $nextDate = date('Y-m-d', strtotime('+2 years'));
    $paymentPlan = $this->createPaymentPlan('Yearly', $nextDate);
    $this->markPaymentsCompletedInDatabase($paymentPlan['id'], 1);
    $renewalPaymentId = $this->addPendingPayment($paymentPlan, date('Y-m-d', strtotime('+1 year')));

    civicrm_api3('Contribution', 'create', [
      'id' => $renewalPaymentId,
      'contribution_status_id' => 'Failed',
    ]);

    $this->assertNextScheduledContributionDate($nextDate, $paymentPlan['id']);
    $this->assertPaymentPlanStatus('In Progress', $paymentPlan['id']);
  }

  /**
   * The guard only applies to processors MembershipExtras supports. Core keeps
   * its own behaviour for the rest.
   */
  public function testCompletingPaymentStillClearsNextDateOnNonSupportedProcessorPlan() {
    $this->createDummyPaymentProcessor();
    $nextDate = date('Y-m-d', strtotime('+1 year'));
    $paymentPlan = $this->createPaymentPlan('Yearly', $nextDate, 'dummy_processor');

    $this->completePayment($this->getContributionIds($paymentPlan['id'])[0], 'Payment.create');

    $this->assertNull($this->getNextScheduledContributionDate($paymentPlan['id']));
  }

  public function testCancelledMembershipPlanIsNotMarkedAsCompleted() {
    $paymentPlan = $this->createPaymentPlan('Monthly', date('Y-m-d', strtotime('+1 year')));
    $this->forcePaymentPlanStatus($paymentPlan['id'], 'Cancelled');

    $paymentPlanParams = [
      'contribution_status_id' => $this->getContributionStatusId('Completed'),
      'end_date' => 'now',
      'next_sched_contribution_date' => NULL,
    ];

    $hook = new CRM_MembershipExtras_Hook_Pre_ContributionRecur('edit', $paymentPlan['id'], $paymentPlanParams);
    $hook->preProcess();

    $this->assertArrayNotHasKey('contribution_status_id', $paymentPlanParams);
    $this->assertArrayNotHasKey('end_date', $paymentPlanParams);
    $this->assertArrayNotHasKey('next_sched_contribution_date', $paymentPlanParams);
  }

  public function testCancelledRecurringContributionNotLinkedToMembershipCanBeMarkedAsCompleted() {
    $recurringContributionID = civicrm_api3('ContributionRecur', 'create', [
      'contact_id' => 1,
      'amount' => 10,
      'frequency_interval' => 1,
      'payment_processor_id' => 'Offline Recurring Contribution',
      'contribution_status_id' => 'Cancelled',
    ])['id'];

    $completedStatusId = $this->getContributionStatusId('Completed');
    $paymentPlanParams = ['contribution_status_id' => $completedStatusId];

    $hook = new CRM_MembershipExtras_Hook_Pre_ContributionRecur('edit', $recurringContributionID, $paymentPlanParams);
    $hook->preProcess();

    $this->assertEquals($completedStatusId, $paymentPlanParams['contribution_status_id']);
  }

  public function testPaymentOnCancelledMembershipPlanKeepsThePlanCancelled() {
    $paymentPlan = $this->createPaymentPlan('Yearly', date('Y-m-d', strtotime('+1 year')));
    $this->forcePaymentPlanStatus($paymentPlan['id'], 'Cancelled');
    $planBeforePayment = civicrm_api3('ContributionRecur', 'getsingle', ['id' => $paymentPlan['id']]);

    $contribution = civicrm_api3('Contribution', 'getsingle', [
      'contribution_recur_id' => $paymentPlan['id'],
    ]);
    civicrm_api3('Payment', 'create', [
      'contribution_id' => $contribution['id'],
      'total_amount' => $contribution['total_amount'],
      'trxn_date' => date('Y-m-d H:i:s'),
      'is_send_contribution_notification' => 0,
    ]);

    $contributionStatus = civicrm_api3('Contribution', 'getvalue', [
      'id' => $contribution['id'],
      'return' => 'contribution_status_id',
    ]);
    $planAfterPayment = civicrm_api3('ContributionRecur', 'getsingle', ['id' => $paymentPlan['id']]);

    $this->assertEquals($this->getContributionStatusId('Completed'), $contributionStatus);
    $this->assertEquals($this->getContributionStatusId('Cancelled'), $planAfterPayment['contribution_status_id']);
    $this->assertEquals($planBeforePayment['end_date'] ?? NULL, $planAfterPayment['end_date'] ?? NULL);
    $this->assertEquals($planBeforePayment['next_sched_contribution_date'] ?? NULL, $planAfterPayment['next_sched_contribution_date'] ?? NULL);
  }

  /**
   * @dataProvider planFrequencyProvider
   */
  public function testCancellingPlanTurnsOffAutoRenewOnThePlanAndItsLines($frequency) {
    $paymentPlan = $this->createPaymentPlan($frequency, date('Y-m-d', strtotime('+1 year')));
    $this->setAutoRenew($paymentPlan['id'], 1);
    $this->assertAutoRenew(1, $paymentPlan['id']);

    $this->cancelPlanLikeTheCancelForm($paymentPlan['id']);

    $this->assertPaymentPlanStatus('Cancelled', $paymentPlan['id']);
    $this->assertAutoRenew(0, $paymentPlan['id']);
  }

  public function planFrequencyProvider() {
    return [
      'one instalment' => ['Yearly'],
      'twelve instalments' => ['Monthly'],
    ];
  }

  public function testCancellingFailedPlanTurnsOffAutoRenew() {
    $paymentPlan = $this->createPaymentPlan('Yearly', date('Y-m-d', strtotime('+1 year')));
    $this->setAutoRenew($paymentPlan['id'], 1);
    $this->forcePaymentPlanStatus($paymentPlan['id'], 'Failed');

    $this->cancelPlanLikeTheCancelForm($paymentPlan['id']);

    $this->assertPaymentPlanStatus('Cancelled', $paymentPlan['id']);
    $this->assertAutoRenew(0, $paymentPlan['id']);
  }

  /**
   * GoCardless cancels the plan with direct SQL when its mandate is cancelled,
   * then turns auto-renew off on the plan only.
   */
  public function testTurningOffAutoRenewOnCancelledPlanTurnsItOffOnTheLines() {
    $paymentPlan = $this->createPaymentPlan('Yearly', date('Y-m-d', strtotime('+1 year')));
    $this->setAutoRenew($paymentPlan['id'], 1);
    $this->forcePaymentPlanStatus($paymentPlan['id'], 'Cancelled');

    civicrm_api3('ContributionRecur', 'create', ['id' => $paymentPlan['id'], 'auto_renew' => 0]);

    $this->assertAutoRenew(0, $paymentPlan['id']);
  }

  public function testFailedPlanKeepsAutoRenew() {
    $paymentPlan = $this->createPaymentPlan('Yearly', date('Y-m-d', strtotime('+1 year')));
    $this->setAutoRenew($paymentPlan['id'], 1);
    $this->forcePaymentPlanStatus($paymentPlan['id'], 'Failed');

    civicrm_api3('ContributionRecur', 'create', ['id' => $paymentPlan['id'], 'failure_count' => 1]);

    $this->assertPaymentPlanStatus('Failed', $paymentPlan['id']);
    $this->assertAutoRenew(1, $paymentPlan['id']);
  }

  public function testCancellingOnePlanKeepsAutoRenewOnTheOthers() {
    $cancelledPlan = $this->createPaymentPlan('Yearly', date('Y-m-d', strtotime('+1 year')));
    $otherPlan = $this->createPaymentPlan('Yearly', date('Y-m-d', strtotime('+1 year')));
    $this->setAutoRenew($cancelledPlan['id'], 1);
    $this->setAutoRenew($otherPlan['id'], 1);

    $this->cancelPlanLikeTheCancelForm($cancelledPlan['id']);

    $this->assertAutoRenew(0, $cancelledPlan['id']);
    $this->assertAutoRenew(1, $otherPlan['id']);
  }

  public function testAutoRenewStaysOffWhenCancelledPlanIsActiveAgain() {
    $paymentPlan = $this->createPaymentPlan('Yearly', date('Y-m-d', strtotime('+1 year')));
    $this->setAutoRenew($paymentPlan['id'], 1);
    $this->cancelPlanLikeTheCancelForm($paymentPlan['id']);

    $this->forcePaymentPlanStatus($paymentPlan['id'], 'In Progress');
    civicrm_api3('ContributionRecur', 'create', ['id' => $paymentPlan['id'], 'failure_count' => 0]);

    $this->assertAutoRenew(0, $paymentPlan['id']);
  }

  public function testStaffCanTurnAutoRenewBackOnForCancelledPlan() {
    $paymentPlan = $this->createPaymentPlan('Yearly', date('Y-m-d', strtotime('+1 year')));
    $this->setAutoRenew($paymentPlan['id'], 1);
    $this->cancelPlanLikeTheCancelForm($paymentPlan['id']);

    $this->setAutoRenew($paymentPlan['id'], 1);
    civicrm_api3('ContributionRecur', 'create', [
      'id' => $paymentPlan['id'],
      'contribution_status_id' => 'Cancelled',
    ]);

    $this->assertAutoRenew(1, $paymentPlan['id']);
  }

  public function testCancellingPlanOfNonSupportedProcessorKeepsAutoRenew() {
    $this->createDummyPaymentProcessor();
    $paymentPlan = $this->createPaymentPlan('Yearly', date('Y-m-d', strtotime('+1 year')), 'dummy_processor');
    $this->setAutoRenew($paymentPlan['id'], 1);

    $this->cancelPlanLikeTheCancelForm($paymentPlan['id']);

    $this->assertPaymentPlanStatus('Cancelled', $paymentPlan['id']);
    $this->assertAutoRenew(1, $paymentPlan['id']);
  }

  /**
   * Creates a payment plan with pending contributions dated today, and sets
   * its next scheduled contribution date.
   *
   * @param string $frequency
   *   'Yearly' (1 instalment) or 'Monthly' (12 instalments).
   * @param string $nextDate
   * @param string $paymentProcessor
   *
   * @return array
   */
  private function createPaymentPlan($frequency, $nextDate, $paymentProcessor = 'Offline Recurring Contribution') {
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
    $paymentPlanMembershipOrder->paymentProcessor = $paymentProcessor;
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

    // Written with direct SQL, as MembershipExtras does, because the pre hook
    // removes this field from API and DAO updates.
    CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_contribution_recur SET next_sched_contribution_date = %1 WHERE id = %2',
      [
        1 => [$nextDate, 'String'],
        2 => [$paymentPlan['id'], 'Integer'],
      ]
    );

    return $paymentPlan;
  }

  /**
   * Marks the plan's first payments as completed, and the plan as In Progress,
   * without running any hooks, as if they had been paid earlier.
   *
   * @param int $paymentPlanId
   * @param int $numberOfPayments
   */
  private function markPaymentsCompletedInDatabase($paymentPlanId, $numberOfPayments) {
    $contributionIds = array_slice($this->getContributionIds($paymentPlanId), 0, $numberOfPayments);
    CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_contribution SET contribution_status_id = %1 WHERE id IN (' . implode(',', $contributionIds) . ')',
      [1 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', 'Completed'), 'Integer']]
    );
    CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_contribution_recur SET contribution_status_id = %1 WHERE id = %2',
      [
        1 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', 'In Progress'), 'Integer'],
        2 => [$paymentPlanId, 'Integer'],
      ]
    );
  }

  /**
   * Adds a pending payment to the plan, like the renewal job does each year.
   *
   * @param array $paymentPlan
   * @param string $receiveDate
   *
   * @return int
   */
  private function addPendingPayment($paymentPlan, $receiveDate) {
    return (int) civicrm_api3('Contribution', 'create', [
      'contact_id' => $paymentPlan['contact_id'],
      'contribution_recur_id' => $paymentPlan['id'],
      'financial_type_id' => 'Member Dues',
      'payment_instrument_id' => 'EFT',
      'total_amount' => $paymentPlan['amount'],
      'receive_date' => $receiveDate,
      'contribution_status_id' => 'Pending',
      'is_pay_later' => 1,
    ])['id'];
  }

  /**
   * Completes a pending payment in one of the ways core supports.
   *
   * @param int $contributionId
   * @param string $completionMethod
   *   One of the values of paymentCompletionMethodProvider().
   */
  private function completePayment($contributionId, $completionMethod) {
    switch ($completionMethod) {
      case 'Payment.create':
        civicrm_api3('Payment', 'create', [
          'contribution_id' => $contributionId,
          'total_amount' => civicrm_api3('Contribution', 'getvalue', ['return' => 'total_amount', 'id' => $contributionId]),
          'trxn_date' => date('Y-m-d'),
        ]);
        break;

      case 'Contribution.completetransaction':
        civicrm_api3('Contribution', 'completetransaction', [
          'id' => $contributionId,
          'is_transactional' => FALSE,
        ]);
        break;

      case 'Contribution.create':
        civicrm_api3('Contribution', 'create', [
          'id' => $contributionId,
          'contribution_status_id' => 'Completed',
        ]);
        break;
    }
  }

  /**
   * Cancels the plan the way the Cancel Recurring Contribution form does. The
   * form sends force_cancellation, so the pre hook doesn't work out the status
   * from the payments.
   */
  private function cancelPlanLikeTheCancelForm($paymentPlanId) {
    $_REQUEST['force_cancellation'] = $_POST['force_cancellation'] = '1';
    try {
      civicrm_api3('ContributionRecur', 'cancel', ['id' => $paymentPlanId]);
    }
    finally {
      unset($_REQUEST['force_cancellation'], $_POST['force_cancellation']);
    }
  }

  /**
   * Sets auto-renew on the plan and on its lines, like the Edit form does.
   */
  private function setAutoRenew($paymentPlanId, $autoRenew) {
    civicrm_api3('ContributionRecur', 'create', ['id' => $paymentPlanId, 'auto_renew' => $autoRenew]);
    foreach ($this->getPlanLines($paymentPlanId) as $line) {
      civicrm_api3('ContributionRecurLineItem', 'create', ['id' => $line['id'], 'auto_renew' => $autoRenew]);
    }
  }

  private function getPlanLines($paymentPlanId) {
    return civicrm_api3('ContributionRecurLineItem', 'get', [
      'contribution_recur_id' => $paymentPlanId,
      'options' => ['limit' => 0],
    ])['values'];
  }

  private function assertAutoRenew($expected, $paymentPlanId) {
    $planAutoRenew = civicrm_api3('ContributionRecur', 'getvalue', ['id' => $paymentPlanId, 'return' => 'auto_renew']);
    $lines = $this->getPlanLines($paymentPlanId);

    $this->assertEquals($expected, $planAutoRenew, 'Auto-renew on the plan');
    $this->assertNotEmpty($lines);
    foreach ($lines as $line) {
      $this->assertEquals($expected, $line['auto_renew'], 'Auto-renew on a line of the plan');
    }
  }

  private function createDummyPaymentProcessor() {
    return civicrm_api3('PaymentProcessor', 'create', [
      'payment_processor_type_id' => 'Dummy',
      'financial_account_id' => $this->getFinancialAccountID('Payment Processor Account'),
      'name' => 'dummy_processor',
    ])['id'];
  }

  private function getContributionIds($paymentPlanId) {
    $contributions = civicrm_api3('Contribution', 'get', [
      'return' => ['id'],
      'contribution_recur_id' => $paymentPlanId,
      'options' => ['sort' => 'id ASC', 'limit' => 0],
    ])['values'];

    return array_map('intval', array_keys($contributions));
  }

  private function getNextScheduledContributionDate($paymentPlanId) {
    return CRM_Core_DAO::singleValueQuery(
      'SELECT next_sched_contribution_date FROM civicrm_contribution_recur WHERE id = %1',
      [1 => [$paymentPlanId, 'Integer']]
    );
  }

  private function assertNextScheduledContributionDate($expectedDate, $paymentPlanId) {
    $this->assertEquals(
      $expectedDate . ' 00:00:00',
      $this->getNextScheduledContributionDate($paymentPlanId),
      'The next scheduled contribution date was changed.'
    );
  }

  private function assertPaymentPlanStatus($expectedStatus, $paymentPlanId) {
    $statusId = civicrm_api3('ContributionRecur', 'getvalue', [
      'return' => 'contribution_status_id',
      'id' => $paymentPlanId,
    ]);

    $this->assertEquals(
      $expectedStatus,
      CRM_Core_PseudoConstant::getName('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $statusId)
    );
  }

  /**
   * The pre-hook rectifies statuses set through the API, so this uses SQL.
   */
  private function forcePaymentPlanStatus($recurringContributionId, $status) {
    CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution_recur SET contribution_status_id = %1 WHERE id = %2', [
      1 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $status), 'Integer'],
      2 => [$recurringContributionId, 'Integer'],
    ]);
  }

  private function getContributionStatusId($name) {
    return CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $name);
  }

}
