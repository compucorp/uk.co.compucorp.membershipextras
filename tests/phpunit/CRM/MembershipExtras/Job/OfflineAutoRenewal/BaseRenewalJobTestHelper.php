<?php

use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Fabricator_LineItem as LineItemFabricator;
use CRM_MembershipExtras_Test_Fabricator_RecurringLineItem as RecurringLineItemFabricator;

/**
 * Class CRM_MembershipExtras_Job_OfflineAutoRenewal_BaseRenewalJobTestHelper
 *
 * @group headless
 */
class CRM_MembershipExtras_Job_OfflineAutoRenewal_BaseRenewalJobTestHelper extends BaseHeadlessTest {

  /**
   * A rolling membership type that we
   * will use for creating payment plan orders.
   *
   * @var array
   */
  protected $testRollingMembershipType;

  /**
   * The PriceFieldValue entity for the
   * test rolling membership type.
   *
   * @var array
   */
  protected $testRollingMembershipTypePriceFieldValue;

  /**
   * @var string
   */
  private $civiLogFile;

  /**
   * @var int
   */
  private $civiLogOffset = 0;

  public function setUp(): void {
    $this->setDefaultPaymentPlanSettings();
    $this->createTestRollingMembershipType();
  }

  private function setDefaultPaymentPlanSettings() {
    Civi::settings()->set('membershipextras_paymentplan_days_to_renew_in_advance', 0);
    Civi::settings()->set('membershipextras_paymentplan_update_start_date_renewal', 0);
  }

  private function createTestRollingMembershipType() {
    $this->testRollingMembershipType = MembershipTypeFabricator::fabricate(
      [
        'name' => uniqid('Test Rolling Membership '),
        'period_type' => 'rolling',
        'minimum_fee' => 120,
        'duration_interval' => 1,
        'duration_unit' => 'year',
      ]);

    $this->testRollingMembershipTypePriceFieldValue = civicrm_api3('PriceFieldValue', 'get', [
      'sequential' => 1,
      'membership_type_id' => $this->testRollingMembershipType['id'],
      'options' => ['limit' => 1],
    ])['values'][0];
  }

  /**
   * Gets the subscription line items
   * (along with the related line item
   * for each one) for the payment plan.
   *
   * @param int $recurringContributionID
   *
   * @return array
   */
  protected function getSubscriptionLineItems($recurringContributionID) {
    $q = '
      SELECT msl.start_date, msl.end_date, li.entity_table,
        li.entity_id, li.price_field_id, li.price_field_value_id,
        li.line_total, li.label
      FROM membershipextras_subscription_line msl
      INNER JOIN civicrm_line_item li ON msl.line_item_id = li.id
        WHERE msl.contribution_recur_id = %1
        AND li.contribution_id IS NULL
        ORDER BY msl.id ASC
      ';
    $dbResultSet = CRM_Core_DAO::executeQuery($q, [
      1 => [$recurringContributionID, 'Integer'],
    ]);

    $lineItems = [];
    while ($dbResultSet->fetch()) {
      $lineItems[] = $dbResultSet->toArray();
    }

    return $lineItems;
  }

  /**
   * Adds a new membership line item to the next period of the given payment plan.
   *
   * @param array $paymentPlan
   * @param array $membershipParams
   *
   * @throws \CiviCRM_API3_Exception
   */
  protected function addRenewableNewMembershipToNextPeriodOnly($paymentPlan, $membershipParams) {
    $membershipTypeObject = $this->createMembershipType($membershipParams);
    $membershipType = $membershipTypeObject->membershipType;
    $membershipTypePriceFieldValue = $membershipTypeObject->priceFieldValue;

    $newLineItem = LineItemFabricator::fabricate([
      'entity_table' => 'civicrm_contribution_recur',
      'entity_id' => $paymentPlan['id'],
      'price_field_id' => $membershipTypePriceFieldValue['price_field_id'],
      'price_field_value_id' => $membershipTypePriceFieldValue['id'],
      'label' => $membershipType['name'],
      'qty' => 1,
      'unit_price' => $membershipTypePriceFieldValue['amount'] / $paymentPlan['installments'],
      'line_total' => $membershipTypePriceFieldValue['amount'] / $paymentPlan['installments'],
      'financial_type_id' => 'Member Dues',
      'non_deductible_amount' => 0,
    ]);
    RecurringLineItemFabricator::fabricate([
      'contribution_recur_id' => $paymentPlan['id'],
      'line_item_id' => $newLineItem['id'],
      'auto_renew' => 1,
    ]);
  }

  /**
   * Returns list of contributions associated to the given payment plan ID.
   * @param int $paymentPlanID
   *
   * @return array
   * @throws \CiviCRM_API3_Exception
   */
  protected function getPaymentPlanContributions($paymentPlanID) {
    return civicrm_api3('Contribution', 'get', [
      'sequential' => 1,
      'contribution_recur_id' => $paymentPlanID,
      'options' => [
        'limit' => 0,
        'sort' => 'id',
      ],
    ])['values'];
  }

  /**
   * Helper function to create memberships and its default price field value.
   *
   * @param array $params
   *
   * @return \stdClass
   * @throws \CiviCRM_API3_Exception
   */
  protected function createMembershipType($params) {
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

  protected function createPaymentScheme() {
    $params = [
      'name' => 'Test scheme',
      'admin_title' => 'Admin title',
      'description' => 'description',
      'public_title' => 'Public value',
      'public_description' => 'Public description',
      'permission' => 'public',
      'enabled' => TRUE,
      'parameters' => '{"instalments_count": 2,"instalments": [{"charge_date": "{next_period_start_date}, + 1 month"},{"charge_date": "{next_period_start_date}, + 4 months"}]}',
      'payment_processor' => 1,
    ];

    return CRM_MembershipExtras_BAO_PaymentScheme::create($params);
  }

  protected function getTheNewRecurContributionIdFromCurrentOne($currentRecurContributionId) {
    $contactId = civicrm_api3('ContributionRecur', 'get', [
      'sequential' => 1,
      'return' => 'contact_id',
      'id' => $currentRecurContributionId,
    ])['values'][0]['contact_id'];

    $lastRecurContribution = civicrm_api3('ContributionRecur', 'get', [
      'sequential' => 1,
      'contact_id' => $contactId,
      'options' => ['limit' => 1, 'sort' => 'id DESC'],
    ]);

    if (empty($lastRecurContribution['values'][0]['id'])) {
      return NULL;
    }

    $lastRecurContributionId = $lastRecurContribution['values'][0]['id'];

    if ($lastRecurContributionId != $currentRecurContributionId) {
      return $lastRecurContributionId;
    }

    return NULL;
  }

  /**
   * Fabricates a payment plan whose membership ended a month ago, so it is
   * due for renewal.
   *
   * @param string $frequency
   *   'Monthly' for a multiple instalments plan or 'Yearly' for a single
   *   instalment one.
   *
   * @return array
   */
  protected function fabricateDuePaymentPlan($frequency) {
    $paymentPlanMembershipOrder = new CRM_MembershipExtras_Test_Entity_PaymentPlanMembershipOrder();
    $paymentPlanMembershipOrder->membershipStartDate = date('Y-m-d', strtotime('-2 year -1 month'));
    $paymentPlanMembershipOrder->paymentPlanFrequency = $frequency;
    $paymentPlanMembershipOrder->paymentPlanStatus = 'Completed';
    $paymentPlanMembershipOrder->lineItems[] = [
      'entity_table' => 'civicrm_membership',
      'price_field_id' => $this->testRollingMembershipTypePriceFieldValue['price_field_id'],
      'price_field_value_id' => $this->testRollingMembershipTypePriceFieldValue['id'],
      'label' => $this->testRollingMembershipType['name'],
      'qty' => 1,
      'unit_price' => $this->testRollingMembershipTypePriceFieldValue['amount'],
      'line_total' => $this->testRollingMembershipTypePriceFieldValue['amount'],
      'financial_type_id' => 'Member Dues',
      'non_deductible_amount' => 0,
    ];

    return CRM_MembershipExtras_Test_Fabricator_PaymentPlanOrder::fabricate($paymentPlanMembershipOrder);
  }

  /**
   * Makes the membership lines of the given payment plan point to a
   * membership that does not exist, as happens when the membership is deleted
   * while the plan is still set to auto-renew.
   *
   * @param int $paymentPlanID
   */
  protected function pointPaymentPlanLinesToDeletedMembership($paymentPlanID) {
    $deletedMembershipID = (int) CRM_Core_DAO::singleValueQuery('SELECT COALESCE(MAX(id), 0) + 1000 FROM civicrm_membership');

    CRM_Core_DAO::executeQuery("
      UPDATE civicrm_line_item cli
      INNER JOIN membershipextras_subscription_line msl ON msl.line_item_id = cli.id
         SET cli.entity_id = %1
       WHERE msl.contribution_recur_id = %2
         AND cli.entity_table = 'civicrm_membership'
    ", [
      1 => [$deletedMembershipID, 'Integer'],
      2 => [$paymentPlanID, 'Integer'],
    ]);

    return $deletedMembershipID;
  }

  /**
   * Runs the given renewal job and returns the message of the exception it
   * throws, or NULL if it does not throw.
   *
   * @param \CRM_MembershipExtras_Job_OfflineAutoRenewal_PaymentPlan $renewalJob
   *
   * @return string|null
   */
  protected function runRenewalJobAndGetErrorMessage($renewalJob) {
    try {
      $renewalJob->run();
    }
    catch (CRM_Core_Exception $e) {
      return $e->getMessage();
    }

    return NULL;
  }

  /**
   * Asserts the given payment plan is not among the failures reported by a
   * renewal job run. Other plans in the database may still fail, so the test
   * only checks its own plan.
   *
   * @param int $paymentPlanID
   * @param string|null $errorMessage
   *   As returned by runRenewalJobAndGetErrorMessage().
   */
  protected function assertPaymentPlanNotInRenewalErrors($paymentPlanID, $errorMessage) {
    $this->assertStringNotContainsString("Recurring contribution ID {$paymentPlanID}:", (string) $errorMessage);
  }

  /**
   * Creates the offline renewal queue with error mode 'abort', as sites that
   * ran the renewal job before this mode was changed have it stored in
   * civicrm_queue. Civi::queue() keeps loading that stored mode.
   */
  protected function createOfflineRenewalQueueInAbortMode() {
    Civi::queue('membershipextras_offline_renewal', [
      'type' => 'Sql',
      'error' => 'abort',
      'reset' => TRUE,
    ]);
    // A stored row keeps its own mode over the one passed above, so it is
    // set explicitly.
    \Civi\Api4\Queue::update(FALSE)
      ->addWhere('name', '=', 'membershipextras_offline_renewal')
      ->addValue('error', 'abort')
      ->execute();

    $storedErrorMode = \Civi\Api4\Queue::get(FALSE)
      ->addSelect('error')
      ->addWhere('name', '=', 'membershipextras_offline_renewal')
      ->execute()
      ->first();
    $this->assertEquals('abort', $storedErrorMode['error'] ?? NULL);
  }

  /**
   * Sets a plan's next scheduled contribution date with direct SQL, as
   * MembershipExtras does, since the pre hook removes the field from API and
   * DAO updates.
   *
   * @param int $paymentPlanId
   * @param string|null $date
   *   NULL leaves the plan with no next scheduled contribution date.
   */
  protected function setNextScheduledContributionDate($paymentPlanId, $date) {
    if ($date === NULL) {
      CRM_Core_DAO::executeQuery(
        'UPDATE civicrm_contribution_recur SET next_sched_contribution_date = NULL WHERE id = %1',
        [1 => [$paymentPlanId, 'Integer']]
      );

      return;
    }

    CRM_Core_DAO::executeQuery(
      'UPDATE civicrm_contribution_recur SET next_sched_contribution_date = %1 WHERE id = %2',
      [
        1 => [$date, 'String'],
        2 => [$paymentPlanId, 'Integer'],
      ]
    );
  }

  /**
   * @param int $paymentPlanId
   *
   * @return string|null
   */
  protected function getNextScheduledContributionDate($paymentPlanId) {
    return CRM_Core_DAO::singleValueQuery(
      'SELECT next_sched_contribution_date FROM civicrm_contribution_recur WHERE id = %1',
      [1 => [$paymentPlanId, 'Integer']]
    );
  }

  /**
   * Remembers where the CiviCRM log file ends, so that getCiviLogSinceMark()
   * returns only what is logged after this call. The renewal job's task log
   * and Civi::log() both write to this file.
   */
  protected function markCiviLog() {
    $this->civiLogFile = CRM_Core_Error::generateLogFileName('');
    clearstatcache();
    $this->civiLogOffset = file_exists($this->civiLogFile) ? filesize($this->civiLogFile) : 0;
  }

  /**
   * @return string
   */
  protected function getCiviLogSinceMark() {
    clearstatcache();
    if (!file_exists($this->civiLogFile)) {
      return '';
    }

    return (string) file_get_contents($this->civiLogFile, FALSE, NULL, $this->civiLogOffset);
  }

  /**
   * @param int $paymentPlanId
   *
   * @return string
   */
  protected function getSkippedRenewalWarning($paymentPlanId) {
    return "Skipped renewal of payment plan {$paymentPlanId}: its next scheduled contribution date is empty.";
  }

  /**
   * @param int $paymentPlanId
   *
   * @return string
   *   Receive date of the plan's newest contribution, as Y-m-d.
   */
  protected function getLatestContributionReceiveDate($paymentPlanId) {
    $receiveDate = civicrm_api3('Contribution', 'get', [
      'sequential' => 1,
      'return' => ['receive_date'],
      'contribution_recur_id' => $paymentPlanId,
      'options' => ['limit' => 1, 'sort' => 'id DESC'],
    ])['values'][0]['receive_date'];

    return date('Y-m-d', strtotime($receiveDate));
  }

}
