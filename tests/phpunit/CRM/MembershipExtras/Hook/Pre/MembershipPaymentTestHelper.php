<?php

use CRM_MembershipExtras_Test_Entity_PaymentPlanMembershipOrder as PaymentPlanMembershipOrder;
use CRM_MembershipExtras_Test_Fabricator_Contact as ContactFabricator;
use CRM_MembershipExtras_Test_Fabricator_Contribution as ContributionFabricator;
use CRM_MembershipExtras_Test_Fabricator_LineItem as LineItemFabricator;
use CRM_MembershipExtras_Test_Fabricator_Membership as MembershipFabricator;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Fabricator_PaymentPlanOrder as PaymentPlanOrderFabricator;

/**
 * Sets up memberships, their contributions and payment plans, and pays them the
 * way the site does.
 */
abstract class CRM_MembershipExtras_Hook_Pre_MembershipPaymentTestHelper extends BaseHeadlessTest {

  protected const FEE = 120;

  /**
   * The ways a payment completes a contribution.
   *
   * - Payment.create: Record Payment, the bulk status update, GoCardless and
   *   Manual Direct Debit.
   * - Contribution.completetransaction: Stripe, and Pay Online by card.
   */
  public function getPaymentRoutes(): array {
    return [
      'Payment.create' => ['Payment.create'],
      'Contribution.completetransaction' => ['Contribution.completetransaction'],
    ];
  }

  protected function pay(int $contributionID, string $route = 'Payment.create', ?float $amount = NULL): void {
    if ($route === 'Payment.create') {
      $contribution = $this->getContribution($contributionID);
      civicrm_api3('Payment', 'create', [
        'contribution_id' => $contributionID,
        'total_amount' => $amount ?? $contribution['total_amount'],
        'trxn_date' => date('YmdHis'),
        'is_send_contribution_notification' => 0,
      ]);
      return;
    }

    civicrm_api3('Contribution', 'completetransaction', [
      'id' => $contributionID,
      'trxn_id' => 'test_' . uniqid(),
      'is_email_receipt' => 0,
    ]);
  }

  protected function createMembershipType(array $params = []): array {
    return MembershipTypeFabricator::fabricate(array_merge([
      'name' => 'Test type ' . uniqid(),
      'period_type' => 'rolling',
      'minimum_fee' => self::FEE,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ], $params));
  }

  /**
   * Creates a one year membership, with the status that goes with its dates.
   *
   * @param string $endDate
   *   Anything strtotime() reads, e.g. '+2 months'.
   * @param array $params
   */
  protected function createMembership(string $endDate, array $params = []): array {
    $end = date('Y-m-d', strtotime($endDate));
    $start = date('Y-m-d', strtotime($end . ' -1 year +1 day'));
    $membership = MembershipFabricator::fabricate(array_merge([
      'contact_id' => $params['contact_id'] ?? ContactFabricator::fabricate()['id'],
      'membership_type_id' => $params['membership_type_id'] ?? $this->createMembershipType()['id'],
      'join_date' => $start,
      'start_date' => $start,
      'end_date' => $end,
      'skipLineItem' => 1,
    ], $params));

    // A membership that is created in Grace keeps an open sign-up activity. An
    // existing member doesn't have one.
    if (($params['status_id'] ?? NULL) !== 'Pending') {
      \Civi\Api4\Activity::update(FALSE)
        ->addValue('status_id:name', 'Completed')
        ->addWhere('source_record_id', '=', $membership['id'])
        ->addWhere('activity_type_id:name', '=', 'Membership Signup')
        ->execute();
    }

    return $this->getMembership((int) $membership['id']);
  }

  protected function getMembership(int $membershipID): array {
    return \Civi\Api4\Membership::get(FALSE)
      ->addSelect('*', 'status_id:name')
      ->addWhere('id', '=', $membershipID)
      ->execute()
      ->single();
  }

  protected function getContribution(int $contributionID): array {
    return civicrm_api3('Contribution', 'getsingle', ['id' => $contributionID]);
  }

  /**
   * Creates an unpaid contribution for one or more memberships.
   */
  protected function createUnpaidContribution(array $memberships, array $params = []): int {
    $contribution = ContributionFabricator::fabricate(array_merge([
      'contact_id' => $memberships[0]['contact_id'],
      'financial_type_id' => 'Member Dues',
      'payment_instrument_id' => 'EFT',
      'total_amount' => self::FEE * count($memberships),
      'receive_date' => date('Y-m-d'),
      'contribution_status_id' => 'Pending',
      'is_pay_later' => 1,
      'skipLineItem' => 1,
    ], $params));
    foreach ($memberships as $membership) {
      $this->addMembershipLine((int) $contribution['id'], $membership);
    }

    return (int) $contribution['id'];
  }

  protected function addMembershipLine(?int $contributionID, array $membership): int {
    $priceFieldValue = $this->getPriceFieldValue($membership['membership_type_id']);
    $lineItem = LineItemFabricator::fabricate(array_filter([
      'entity_table' => 'civicrm_membership',
      'entity_id' => $membership['id'],
      'contribution_id' => $contributionID,
      'price_field_id' => $priceFieldValue['price_field_id'],
      'price_field_value_id' => $priceFieldValue['id'],
      'label' => $priceFieldValue['label'],
      'qty' => 1,
      'unit_price' => self::FEE,
      'line_total' => self::FEE,
      'financial_type_id' => 'Member Dues',
    ]));

    return (int) $lineItem['id'];
  }

  protected function getPriceFieldValue(int $membershipTypeID): array {
    return civicrm_api3('PriceFieldValue', 'get', [
      'sequential' => 1,
      'membership_type_id' => $membershipTypeID,
      'options' => ['limit' => 1],
    ])['values'][0];
  }

  /**
   * Creates an unpaid payment plan for memberships.
   *
   * @param string $startDate
   * @param int[] $membershipTypeIDs
   * @param array $properties
   *   Properties of PaymentPlanMembershipOrder.
   *
   * @return array
   *   With keys id, contribution_ids and membership_ids.
   */
  protected function createPaymentPlan(string $startDate, array $membershipTypeIDs, array $properties = []): array {
    $order = new PaymentPlanMembershipOrder();
    $order->membershipStartDate = date('Y-m-d', strtotime($startDate));
    $order->paymentPlanFrequency = 'Monthly';
    $order->paymentPlanStatus = 'Pending';
    foreach ($membershipTypeIDs as $membershipTypeID) {
      $priceFieldValue = $this->getPriceFieldValue($membershipTypeID);
      $order->lineItems[] = [
        'entity_table' => 'civicrm_membership',
        'price_field_id' => $priceFieldValue['price_field_id'],
        'price_field_value_id' => $priceFieldValue['id'],
        'label' => $priceFieldValue['label'],
        'qty' => 1,
        'unit_price' => self::FEE / 12,
        'line_total' => self::FEE / 12,
        'financial_type_id' => 'Member Dues',
        'non_deductible_amount' => 0,
      ];
    }
    foreach ($properties as $property => $value) {
      $order->$property = $value;
    }

    return $this->getPaymentPlan((int) PaymentPlanOrderFabricator::fabricate($order)['id']);
  }

  protected function getPaymentPlan(int $paymentPlanID): array {
    $contributions = civicrm_api3('Contribution', 'get', [
      'sequential' => 1,
      'contribution_recur_id' => $paymentPlanID,
      'options' => ['limit' => 0, 'sort' => 'receive_date ASC, id ASC'],
    ])['values'];
    $membershipIDs = \Civi\Api4\LineItem::get(FALSE)
      ->addSelect('entity_id')
      ->addWhere('contribution_id', '=', $contributions[0]['id'])
      ->addWhere('entity_table', '=', 'civicrm_membership')
      ->addOrderBy('id')
      ->execute()
      ->column('entity_id');

    return [
      'id' => $paymentPlanID,
      'contribution_ids' => array_map('intval', array_column($contributions, 'id')),
      'membership_ids' => array_map('intval', $membershipIDs),
    ];
  }

  /**
   * Counts the renewal activities of a membership.
   */
  protected function countRenewalActivities(int $membershipID): int {
    return \Civi\Api4\Activity::get(FALSE)
      ->selectRowCount()
      ->addWhere('source_record_id', '=', $membershipID)
      ->addWhere('activity_type_id:name', '=', 'Membership Renewal')
      ->execute()
      ->count();
  }

  /**
   * Gets what is written to the CiviCRM log while something runs.
   */
  protected function getCiviLogOf(callable $action): string {
    $file = CRM_Core_Error::generateLogFileName('');
    clearstatcache();
    $start = file_exists($file) ? filesize($file) : 0;
    $action();
    clearstatcache();

    return file_exists($file) ? (string) file_get_contents($file, FALSE, NULL, $start) : '';
  }

  protected function assertDatesNotMoved(array $before, string $message = ''): void {
    $after = $this->getMembership((int) $before['id']);
    foreach (['join_date', 'start_date', 'end_date'] as $dateField) {
      $this->assertEquals($before[$dateField], $after[$dateField], trim("$message $dateField"));
    }
  }

  protected function assertOneTermAdded(array $before, string $message = '', string $term = '+1 year'): void {
    $this->assertEquals(
      date('Y-m-d', strtotime($before['end_date'] . ' ' . $term)),
      $this->getMembership((int) $before['id'])['end_date'],
      $message ?: 'One term is added'
    );
  }

}
