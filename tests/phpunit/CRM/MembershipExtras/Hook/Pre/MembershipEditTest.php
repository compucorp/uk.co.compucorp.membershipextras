<?php

use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Entity_PaymentPlanMembershipOrder as PaymentPlanMembershipOrder;
use CRM_MembershipExtras_Test_Fabricator_PaymentPlanOrder as PaymentPlanOrderFabricator;
use CRM_MembershipExtras_Hook_Pre_MembershipEdit as MembershipEditHook;

/**
 * Class CRM_MembershipExtras_Hook_Pre_MembershipEditTest
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_Pre_MembershipEditTest extends BaseHeadlessTest {

  /**
   * Helper function to create memberships and its default price field value.
   *
   * @param array $params
   *
   * @return \stdClass
   * @throws \CiviCRM_API3_Exception
   */
  private function createMembershipType($params) {
    $membershipType = MembershipTypeFabricator::fabricate($params);
    $priceFieldValue = civicrm_api3('PriceFieldValue', 'get', [
      'sequential' => 1,
      'membership_type_id' => $membershipType['id'],
      'options' => ['limit' => 1],
    ])['values'][0];

    $result = new stdClass();
    $result->membershipType = $membershipType;
    $result->priceFieldValue = $priceFieldValue;

    return $result;
  }

  /**
   * Creates a payment plan with the given mebership type.
   *
   * @param $membershipType
   * @param string $frequency
   *
   * @return array
   */
  private function createPaymentPlan($membershipType, $frequency = 'Monthly') {
    $paymentPlanMembershipOrder = new PaymentPlanMembershipOrder();
    $paymentPlanMembershipOrder->membershipStartDate = date('Y-m-d', strtotime('-1 year -1 month'));
    $paymentPlanMembershipOrder->paymentPlanFrequency = $frequency;
    $paymentPlanMembershipOrder->paymentPlanStatus = 'Completed';
    $paymentPlanMembershipOrder->lineItems[] = [
      'entity_table' => 'civicrm_membership',
      'price_field_id' => $membershipType->priceFieldValue['price_field_id'],
      'price_field_value_id' => $membershipType->priceFieldValue['id'],
      'label' => $membershipType->membershipType['name'],
      'qty' => 1,
      'unit_price' => $membershipType->priceFieldValue['amount'],
      'line_total' => $membershipType->priceFieldValue['amount'],
      'financial_type_id' => 'Member Dues',
      'non_deductible_amount' => 0,
      'auto_renew' => 1,
    ];

    return PaymentPlanOrderFabricator::fabricate($paymentPlanMembershipOrder);
  }

  /**
   * Creates a payment plan with Pending contributions for integration testing.
   */
  private function createPendingPaymentPlan($membershipType) {
    $paymentPlanMembershipOrder = new PaymentPlanMembershipOrder();
    $paymentPlanMembershipOrder->membershipStartDate = date('Y-m-d', strtotime('-1 year -1 month'));
    $paymentPlanMembershipOrder->paymentPlanFrequency = 'Monthly';
    $paymentPlanMembershipOrder->paymentPlanStatus = 'Pending';
    $paymentPlanMembershipOrder->lineItems[] = [
      'entity_table' => 'civicrm_membership',
      'price_field_id' => $membershipType->priceFieldValue['price_field_id'],
      'price_field_value_id' => $membershipType->priceFieldValue['id'],
      'label' => $membershipType->membershipType['name'],
      'qty' => 1,
      'unit_price' => $membershipType->priceFieldValue['amount'],
      'line_total' => $membershipType->priceFieldValue['amount'],
      'financial_type_id' => 'Member Dues',
      'non_deductible_amount' => 0,
      'auto_renew' => 1,
    ];

    return PaymentPlanOrderFabricator::fabricate($paymentPlanMembershipOrder);
  }

  /**
   * Obtains memberships set to auto-renew for payment plan.
   *
   * @param int $paymentPlanID
   *
   * @return array
   * @throws \CiviCRM_API3_Exception
   */
  private function getPaymentPlanRenewableMemberships($paymentPlanID) {
    return civicrm_api3('Membership', 'get', [
      'sequential' => 1,
      'contribution_recur_id' => $paymentPlanID,
    ])['values'];
  }

  /**
   * Returns list of contributions associated to given recurring contribution.
   *
   * @param int $paymentPlanID
   *
   * @return mixed
   * @throws \CiviCRM_API3_Exception
   */
  private function getPaymentPlanContributions($paymentPlanID) {
    return civicrm_api3('Contribution', 'get', [
      'sequential' => 1,
      'contribution_recur_id' => $paymentPlanID,
      'options' => ['limit' => 0],
    ])['values'];
  }

  public function testExtendPendingPaymentPlanMembershipOnRenewal() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType);
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);
    $membershipEndDate = $membershipParams['end_date'];

    $tmpGlobals = [];
    $tmpGlobals['_REQUEST']['action'] = CRM_Core_Action::RENEW;
    $tmpGlobals['_REQUEST']['contribution_status_id'] = civicrm_api3('OptionValue', 'getvalue', [
      'return' => 'value',
      'option_group_id' => 'contribution_status',
      'name' => 'Pending',
    ]);
    $tmpGlobals['_REQUEST']['installments'] = $paymentPlan['installments'];
    $tmpGlobals['_REQUEST']['record_contribution'] = 1;
    $tmpGlobals['_REQUEST']['contribution_type_toggle'] = 'payment_plan';
    CRM_Utils_GlobalStack::singleton()->push($tmpGlobals);

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams);
    $hook->preProcess();

    $this->assertEquals(
      date('Y-m-d', strtotime($membershipEndDate . ' +12 months')),
      date('Y-m-d', strtotime($membershipParams['end_date']))
    );
    CRM_Utils_GlobalStack::singleton()->pop();
  }

  public function testEndDateIsLeftAloneWhenNoPaymentIsCompleted() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType);
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams);
    $hook->preProcess();

    $this->assertArrayHasKey('end_date', $membershipParams, 'end_date should not be removed when no payment is being completed');
  }

  /**
   * Integration test: simulates the real webhook scenario with two
   * completeTransaction calls in the same PHP request.
   */
  public function testSecondCompleteTransactionDoesNotResetMembershipEndDate() {
    $membershipTypeA = $this->createMembershipType([
      'name' => 'Membership Type A',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);
    $membershipTypeB = $this->createMembershipType([
      'name' => 'Membership Type B',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);

    $paymentPlanA = $this->createPendingPaymentPlan($membershipTypeA);
    $paymentPlanB = $this->createPendingPaymentPlan($membershipTypeB);

    $contributionsA = $this->getPaymentPlanContributions($paymentPlanA['id']);
    $contributionsB = $this->getPaymentPlanContributions($paymentPlanB['id']);

    // Payment 1: complete contribution A (simulates first event in webhook)
    civicrm_api3('Contribution', 'completetransaction', [
      'id' => $contributionsA[0]['id'],
      'trxn_id' => 'GC_TEST_PM001',
      'is_transactional' => FALSE,
    ]);

    // Payment 2: complete contribution B (simulates second event in same webhook)
    civicrm_api3('Contribution', 'completetransaction', [
      'id' => $contributionsB[0]['id'],
      'trxn_id' => 'GC_TEST_PM002',
      'is_transactional' => FALSE,
    ]);

    // Refresh both memberships from DB
    $membershipAAfter = civicrm_api3('Membership', 'getsingle', [
      'contribution_recur_id' => $paymentPlanA['id'],
    ]);
    $membershipBAfter = civicrm_api3('Membership', 'getsingle', [
      'contribution_recur_id' => $paymentPlanB['id'],
    ]);

    // Both memberships should have valid end_dates — neither should be
    // nulled or changed by the other payment.
    $this->assertNotEmpty(
      $membershipAAfter['end_date'],
      'First completeTransaction should not null membership A end_date'
    );
    $this->assertNotEmpty(
      $membershipBAfter['end_date'],
      'Second completeTransaction in same request should not null membership B end_date'
    );
  }

  public function testExtendPendingPlanWithFixedMembershipAndOneInstalment() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Test Fixed Membership',
      'period_type' => 'fixed',
      'minimum_fee' => 0,
      'duration_unit' => 'year',
      'duration_interval' => 1,
      'fixed_period_start_day' => '1201',
      'fixed_period_rollover_day' => '1130',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType, 'Yearly');
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);
    $membershipEndDate = $membershipParams['end_date'];

    $tmpGlobals['_REQUEST']['action'] = CRM_Core_Action::RENEW;
    $tmpGlobals['_REQUEST']['contribution_status_id'] = civicrm_api3('OptionValue', 'getvalue', [
      'return' => 'value',
      'option_group_id' => 'contribution_status',
      'name' => 'Pending',
    ]);
    $tmpGlobals['_REQUEST']['installments'] = $paymentPlan['installments'];
    $tmpGlobals['_REQUEST']['record_contribution'] = 1;
    $tmpGlobals['_REQUEST']['contribution_type_toggle'] = 'payment_plan';
    CRM_Utils_GlobalStack::singleton()->push($tmpGlobals);

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams);
    $hook->preProcess();

    $this->assertEquals(
      date('Y-m-d', strtotime($membershipEndDate . ' +12 months')),
      date('Y-m-d', strtotime($membershipParams['end_date']))
    );
    CRM_Utils_GlobalStack::singleton()->pop();
  }

  public function testCreateRenewalActivityPaymentPlanMembershipOnRenewal() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType);
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);
    $membershipParams['membership_activity_status'] = 'Completed';

    $tmpGlobals = [];
    $tmpGlobals['_REQUEST']['action'] = CRM_Core_Action::RENEW;
    $tmpGlobals['_REQUEST']['contribution_status_id'] = civicrm_api3('OptionValue', 'getvalue', [
      'return' => 'value',
      'option_group_id' => 'contribution_status',
      'name' => 'Pending',
    ]);
    $tmpGlobals['_REQUEST']['installments'] = $paymentPlan['installments'];
    $tmpGlobals['_REQUEST']['record_contribution'] = 1;
    $tmpGlobals['_REQUEST']['contribution_type_toggle'] = 'payment_plan';
    CRM_Utils_GlobalStack::singleton()->push($tmpGlobals);

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams);
    $hook->preProcess();

    $this->assertTrue(isset($membershipParams['membership_activity_status']));
    CRM_Utils_GlobalStack::singleton()->pop();
  }

  public function testVerifyMembershipStartDate() {
    $mainMembershipType = $this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]);

    $paymentPlan = $this->createPaymentPlan($mainMembershipType);
    $memberships = $this->getPaymentPlanRenewableMemberships($paymentPlan['id']);
    $membershipParams = array_shift($memberships);
    $originalStartDate = $membershipParams['start_date'];
    $membershipParams['start_date'] = date('Y-m-d', strtotime('+1000 years'));

    $hook = new MembershipEditHook($membershipParams['id'], $membershipParams);
    $hook->preProcess();

    $this->assertEquals($originalStartDate, $membershipParams['start_date']);
  }

  public function testStartDateIsKeptAsEnteredAfterThePlanWasCancelled() {
    [$membershipID, $planID] = $this->createMembershipOnPlan();
    $this->setPlanStatus($planID, 'Cancelled');
    $this->detachMembership($membershipID);

    $this->assertStartDateAfterSaving('2027-02-01', $membershipID, '2027-02-01');
  }

  public function testStartDateIsKeptAsEnteredWhenTheCancelledPlanIsStillLinked() {
    [$membershipID, $planID] = $this->createMembershipOnPlan();
    $this->setPlanStatus($planID, 'Cancelled');

    $this->assertStartDateAfterSaving('2027-02-01', $membershipID, '2027-02-01');
  }

  /**
   * The first plan of the membership is Completed, only the latest one is
   * Cancelled.
   */
  public function testStartDateIsKeptAsEnteredAfterARenewedPlanWasCancelled() {
    [$membershipID, $firstPlanID] = $this->createMembershipOnPlan();
    $latestPlanID = $this->renewPlan($firstPlanID, $membershipID);
    $this->setPlanStatus($firstPlanID, 'Completed');
    $this->setPlanStatus($latestPlanID, 'Cancelled');
    $this->detachMembership($membershipID);

    $this->assertStartDateAfterSaving('2027-02-01', $membershipID, '2027-02-01');
  }

  public function testStartDateIsPutBackWhenOnlyAnEarlierPlanWasCancelled() {
    [$membershipID, $firstPlanID] = $this->createMembershipOnPlan();
    $latestPlanID = $this->renewPlan($firstPlanID, $membershipID);
    $this->setPlanStatus($firstPlanID, 'Cancelled');
    $this->setPlanStatus($latestPlanID, 'In Progress');
    $startDate = $this->getMembership($membershipID)['start_date'];

    $this->assertStartDateAfterSaving($startDate, $membershipID, '2027-02-01');

    $this->detachMembership($membershipID);
    $this->assertStartDateAfterSaving($startDate, $membershipID, '2027-02-01');
  }

  /**
   * The plan that the membership is linked to counts, not a later one that once
   * had it on a line.
   */
  public function testStartDateIsPutBackWhenTheLinkedPlanIsNotTheCancelledOne() {
    [$membershipID, $linkedPlanID] = $this->createMembershipOnPlan();
    $laterPlanID = $this->renewPlan($linkedPlanID, $membershipID);
    $this->setPlanStatus($linkedPlanID, 'In Progress');
    $this->setPlanStatus($laterPlanID, 'Cancelled');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$linkedPlanID} WHERE id = {$membershipID}");

    $this->assertStartDateAfterSaving($this->getMembership($membershipID)['start_date'], $membershipID, '2027-02-01');
  }

  /**
   * An inherited membership has no line of its own.
   */
  public function testStartDateIsKeptAsEnteredForAMembershipWithoutALine() {
    [$membershipID, $planID] = $this->createMembershipOnPlan();
    CRM_Core_DAO::executeQuery(
      'INSERT INTO civicrm_membership (contact_id, membership_type_id, join_date, start_date, end_date, status_id, contribution_recur_id)
       SELECT contact_id, membership_type_id, join_date, start_date, end_date, status_id, contribution_recur_id FROM civicrm_membership WHERE id = %1',
      [1 => [$membershipID, 'Integer']]
    );
    $membershipWithoutLineID = (int) CRM_Core_DAO::singleValueQuery('SELECT LAST_INSERT_ID()');
    $this->setPlanStatus($planID, 'Cancelled');

    $this->assertStartDateAfterSaving('2027-02-01', $membershipWithoutLineID, '2027-02-01');
  }

  /**
   * Another record can have the same ID as the membership.
   */
  public function testLineOfSomethingElseWithTheSameIDDoesNotCount() {
    [$membershipID, $planID] = $this->createMembershipOnPlan();
    $otherPlanID = $this->renewPlan($planID, $membershipID);
    CRM_Core_DAO::executeQuery(
      "UPDATE civicrm_line_item li JOIN membershipextras_subscription_line sl ON sl.line_item_id = li.id SET li.entity_table = 'civicrm_contribution' WHERE sl.contribution_recur_id = %1",
      [1 => [$otherPlanID, 'Integer']]
    );
    $this->setPlanStatus($planID, 'In Progress');
    $this->setPlanStatus($otherPlanID, 'Cancelled');
    $this->detachMembership($membershipID);

    $this->assertStartDateAfterSaving($this->getMembership($membershipID)['start_date'], $membershipID, '2027-02-01');
  }

  public function testStartDateIsPutBackOnAPlanWithoutAPaymentProcessor() {
    [$membershipID, $planID] = $this->createMembershipOnPlan();
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET payment_processor_id = NULL WHERE id = {$planID}");

    $this->assertStartDateAfterSaving($this->getMembership($membershipID)['start_date'], $membershipID, '2027-02-01');
  }

  /**
   * @dataProvider getPlanStatusesThatProtectTheStartDate
   */
  public function testStartDateIsPutBackWhileThePlanIsNotCancelled(string $status) {
    [$membershipID, $planID] = $this->createMembershipOnPlan();
    $this->setPlanStatus($planID, $status);
    $startDate = $this->getMembership($membershipID)['start_date'];

    $this->assertStartDateAfterSaving($startDate, $membershipID, '2027-02-01');
  }

  public function getPlanStatusesThatProtectTheStartDate(): array {
    return [['Pending'], ['In Progress'], ['Overdue'], ['Completed'], ['Failed']];
  }

  public function testPayingAnOpenInstalmentOfACancelledPlanKeepsTheDates() {
    [$membershipID, $planID] = $this->createMembershipOnPlan();
    CRM_Core_DAO::executeQuery('UPDATE civicrm_membership SET end_date = %1 WHERE id = %2', [
      1 => [date('Ymd', strtotime('+2 months')), 'Date'],
      2 => [$membershipID, 'Integer'],
    ]);
    $this->setPlanStatus($planID, 'Cancelled');
    $this->detachMembership($membershipID);
    $before = $this->getMembership($membershipID);

    civicrm_api3('Contribution', 'completetransaction', [
      'id' => max(array_column($this->getPaymentPlanContributions($planID), 'id')),
      'is_email_receipt' => 0,
    ]);

    $this->assertSame($before, $this->getMembership($membershipID));
  }

  private function assertStartDateAfterSaving(string $expected, int $membershipID, string $entered): void {
    civicrm_api3('Membership', 'create', ['id' => $membershipID, 'start_date' => $entered]);

    $this->assertSame($expected, $this->getMembership($membershipID)['start_date']);
  }

  /**
   * @return int[]
   *   The membership and its payment plan.
   */
  private function createMembershipOnPlan(): array {
    $planID = (int) $this->createPendingPaymentPlan($this->createMembershipType([
      'name' => 'Main Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 12,
      'duration_unit' => 'month',
    ]))['id'];

    return [(int) $this->getPaymentPlanRenewableMemberships($planID)[0]['id'], $planID];
  }

  /**
   * Makes the plan of the next period, as a renewal does.
   */
  private function renewPlan(int $planID, int $membershipID): int {
    $newPlanID = (int) civicrm_api3('ContributionRecur', 'create', array_diff_key(
      civicrm_api3('ContributionRecur', 'getsingle', ['id' => $planID]),
      array_flip(['id', 'invoice_id', 'trxn_id'])
    ))['id'];
    $line = civicrm_api3('LineItem', 'create', [
      'entity_table' => 'civicrm_membership',
      'entity_id' => $membershipID,
      'label' => 'Main Rolling Membership',
      'qty' => 1,
      'unit_price' => 60,
      'line_total' => 60,
    ]);
    civicrm_api3('ContributionRecurLineItem', 'create', [
      'contribution_recur_id' => $newPlanID,
      'line_item_id' => $line['id'],
      'auto_renew' => 1,
    ]);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$newPlanID} WHERE id = {$membershipID}");

    return $newPlanID;
  }

  /**
   * With SQL, because the extension works the status out again when a plan is
   * saved.
   */
  private function setPlanStatus(int $planID, string $status): void {
    CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution_recur SET contribution_status_id = %1 WHERE id = %2', [
      1 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $status), 'Integer'],
      2 => [$planID, 'Integer'],
    ]);
  }

  private function detachMembership(int $membershipID): void {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = NULL WHERE id = {$membershipID}");
  }

  private function getMembership(int $membershipID): array {
    return \Civi\Api4\Membership::get(FALSE)
      ->addSelect('start_date', 'end_date', 'join_date', 'status_id:name')
      ->addWhere('id', '=', $membershipID)
      ->execute()
      ->single();
  }

}
