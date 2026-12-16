<?php

use CRM_MembershipExtras_Job_OfflineAutoRenewal_MultipleInstalmentPlan as MultipleInstalmentRenewalJob;
use CRM_MembershipExtras_Job_OfflineAutoRenewal_PaymentSchemePlan as PaymentSchemeRenewalJob;
use CRM_MembershipExtras_Job_OfflineAutoRenewal_SingleInstalmentPlan as SingleInstalmentRenewalJob;
use CRM_MembershipExtras_Service_CancelledMembershipStatus as CancelledMembershipStatus;

/**
 * The renewal job, and plans with a membership that was cancelled.
 *
 * @group headless
 */
class CRM_MembershipExtras_Job_OfflineAutoRenewal_CancelledMembershipRenewalTest extends CRM_MembershipExtras_Hook_Config_CancelledMembershipTestHelper {

  private const PLAN_TYPES = [
    'several instalments' => ['Monthly', MultipleInstalmentRenewalJob::class],
    'one instalment' => ['Yearly', SingleInstalmentRenewalJob::class],
    'payment scheme' => ['Monthly', PaymentSchemeRenewalJob::class],
  ];

  public function setUp(): void {
    parent::setUp();
    Civi::settings()->set('membershipextras_paymentplan_days_to_renew_in_advance', 0);
    Civi::settings()->set('membershipextras_paymentplan_update_start_date_renewal', 0);
    // The job's queue locks a table, which commits everything before it. So the
    // plans of earlier tests can still be there.
    CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution_recur SET auto_renew = 0');
  }

  public function getPlanTypes(): array {
    return self::PLAN_TYPES;
  }

  public function getPlanTypesAndStatuses(): array {
    $cases = [];
    foreach (self::PLAN_TYPES as $name => $planType) {
      foreach (['Cancelled', 'Deceased'] as $status) {
        $cases["$name, $status"] = array_merge($planType, [$status]);
      }
    }

    return $cases;
  }

  /**
   * A late payment, or staff, can leave a plan live after its membership was
   * cancelled.
   *
   * @dataProvider getPlanTypesAndStatuses
   */
  public function testPlanWithOnlyCancelledMembershipIsNotRenewed(string $frequency, string $jobClass, string $status): void {
    $plans = [];
    foreach (['Completed', 'In Progress'] as $planStatus) {
      $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id']]);
      $this->setPlanStatus($plan['id'], $planStatus);
      $this->endMembership($plan['membership_ids'][0], $status);
      $plans[] = [$plan, $this->getMembershipRecords($plan['membership_ids'][0]), $this->getPlanRecords($plan['id'])];
    }

    $this->runJob($jobClass);

    foreach ($plans as [$plan, $membership, $records]) {
      $this->assertEquals($membership, $this->getMembershipRecords($plan['membership_ids'][0]));
      $this->assertEquals($records, $this->getPlanRecords($plan['id']), 'No new plan, contribution or line');
    }
  }

  /**
   * The CIWEM case: a member pays for Chartered Member and CEnv on one plan and
   * cancels only CEnv.
   *
   * @dataProvider getPlanTypesAndStatuses
   */
  public function testOnlyMembershipThatIsNotCancelledIsRenewed(string $frequency, string $jobClass, string $status): void {
    $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id'], $this->createMembershipType()['id']]);
    [$live, $cancelled] = array_map([$this, 'getMembership'], $plan['membership_ids']);
    $this->endMembership($cancelled['id'], $status);
    $before = $this->getMembershipRecords($cancelled['id']);

    $this->runJob($jobClass);

    $this->assertOneTermAdded($live);
    $this->assertEquals($before, $this->getMembershipRecords($cancelled['id']));
    $this->assertNewPeriodPaysFor([$live], $plan);
  }

  /**
   * The cancelled one must not bring the renewal forward.
   *
   * @dataProvider getPlanTypesAndStatuses
   */
  public function testPlanIsRenewedWhenMembershipThatIsNotCancelledEnds(string $frequency, string $jobClass, string $status): void {
    $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id'], $this->createMembershipType()['id']]);
    [$live, $cancelled] = $plan['membership_ids'];
    $this->setEndDate($live, '+2 months');
    $this->endMembership($cancelled, $status);
    $records = $this->getPlanRecords($plan['id']);
    $before = $this->getMembership($live);

    $this->runJob($jobClass);

    $this->assertDatesNotMoved($before, 'Not due yet:');
    $this->assertEquals($records, $this->getPlanRecords($plan['id']), 'Not due yet');

    Civi::settings()->set('membershipextras_paymentplan_days_to_renew_in_advance', 70);
    $this->runJob($jobClass);

    $this->assertOneTermAdded($before);
    $this->assertNewPeriodPaysFor([$before], $plan);
    $this->assertNewPeriodStartsAfter($before['end_date'], $plan);
  }

  /**
   * The new period starts after the membership that renews, also when the
   * cancelled one would have ended later.
   *
   * @dataProvider getPlanTypes
   */
  public function testNewPeriodDoesNotDependOnCancelledMembershipThatEndsLater(string $frequency, string $jobClass): void {
    $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id'], $this->createMembershipType()['id']], [
      ['charge_date' => '{next_period_start_date}, +5 days'],
      ['charge_date' => '{next_period_start_date}, +1 month'],
    ]);
    $this->setEndDate($plan['membership_ids'][1], '+8 months');
    $this->endMembership($plan['membership_ids'][1]);
    $before = $this->getMembership($plan['membership_ids'][0]);

    $this->runJob($jobClass);

    $this->assertOneTermAdded($before);
    $this->assertNewPeriodStartsAfter($before['end_date'], $plan);
    if ($jobClass === PaymentSchemeRenewalJob::class) {
      $this->assertEquals(
        date('Y-m-d', strtotime($before['end_date'] . ' +6 days')),
        substr($this->getNewContributions($plan)[0]['receive_date'], 0, 10),
        'The payment scheme counts from the membership that renews'
      );
    }
  }

  /**
   * @dataProvider getPlanTypes
   */
  public function testDonationOnPlanRenewsWithMembershipThatIsNotCancelled(string $frequency, string $jobClass): void {
    $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id'], $this->createMembershipType()['id']]);
    $this->addDonation($plan, 5);
    [$live, $cancelled] = array_map([$this, 'getMembership'], $plan['membership_ids']);
    $this->endMembership($cancelled['id']);

    $this->runJob($jobClass);

    $this->assertOneTermAdded($live);
    foreach ($this->getNewContributions($plan) as $contribution) {
      $this->assertEquals(self::FEE / 12 + 5, (float) $contribution['total_amount']);
    }
  }

  /**
   * @dataProvider getPlanTypes
   */
  public function testDonationStopsWhenAllMembershipsAreCancelled(string $frequency, string $jobClass): void {
    $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id']]);
    $this->addDonation($plan, 5);
    $this->endMembership($plan['membership_ids'][0]);
    $records = $this->getPlanRecords($plan['id']);

    $this->runJob($jobClass);

    $this->assertEquals($records, $this->getPlanRecords($plan['id']));
  }

  /**
   * @dataProvider getPlanTypes
   */
  public function testPlanWithOnlyDonationIsRenewedAsBefore(string $frequency, string $jobClass): void {
    $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id']]);
    $this->addDonation($plan, 5);
    CRM_Core_DAO::executeQuery(
      "DELETE sl FROM membershipextras_subscription_line sl JOIN civicrm_line_item li ON li.id = sl.line_item_id WHERE li.entity_table = 'civicrm_membership' AND sl.contribution_recur_id = %1",
      [1 => [$plan['id'], 'Integer']]
    );
    if ($jobClass === SingleInstalmentRenewalJob::class) {
      // This job works out when a donation is due from the plan's start date.
      CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution_recur SET start_date = start_date - INTERVAL 1 DAY WHERE id = %1', [1 => [$plan['id'], 'Integer']]);
    }

    // Creating the instalments looks for a membership, and PHP warns that there
    // is none. PHPUnit would turn that into an exception.
    set_error_handler(fn($number, $message) => $message === 'Undefined array key 0' || str_starts_with($message, 'Trying to access array offset on'), E_WARNING);
    try {
      $this->runJob($jobClass);
    }
    finally {
      restore_error_handler();
    }

    $contributions = $this->getNewContributions($plan);
    $this->assertCount(['several instalments' => 12, 'one instalment' => 1, 'payment scheme' => 2][$this->dataName()], $contributions);
    foreach ($contributions as $contribution) {
      $this->assertEquals(5.0, (float) $contribution['total_amount']);
    }
  }

  /**
   * DTA has its own status, "Cancelled (D&TA)".
   *
   * @dataProvider getPlanTypes
   */
  public function testStatusThatClientAddedCounts(string $frequency, string $jobClass): void {
    $this->chooseStatuses(array_merge(CancelledMembershipStatus::getIDs(), [$this->addClientStatus()]));
    $stopped = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id']]);
    $this->endMembership($stopped['membership_ids'][0], 'Cancelled_DTA');
    $records = $this->getPlanRecords($stopped['id']);
    $mixed = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id'], $this->createMembershipType()['id']]);
    $live = $this->getMembership($mixed['membership_ids'][0]);
    $this->endMembership($mixed['membership_ids'][1], 'Cancelled_DTA');

    $this->runJob($jobClass);

    $this->assertEquals($records, $this->getPlanRecords($stopped['id']));
    $this->assertOneTermAdded($live);
    $this->assertNewPeriodPaysFor([$live], $mixed);
  }

  /**
   * Staff can add a membership to the next period that the contact cancelled
   * before, e.g. when a member wants CEnv again from next year.
   *
   * @dataProvider getPlanTypesAndStatuses
   */
  public function testMembershipAddedForNextPeriodIsNewWhenOldOneIsCancelled(string $frequency, string $jobClass, string $status): void {
    $type = $this->createMembershipType();
    $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id']]);
    $live = $this->getMembership($plan['membership_ids'][0]);
    $cancelled = $this->createMembership('-6 months', ['contact_id' => $live['contact_id'], 'membership_type_id' => $type['id']]);
    $this->endMembership($cancelled['id'], $status);
    $before = $this->getMembershipRecords($cancelled['id']);
    $this->addMembershipToNextPeriod($plan, $type['id']);

    $this->runJob($jobClass);

    $this->assertOneTermAdded($live);
    $this->assertEquals($before, $this->getMembershipRecords($cancelled['id']));
    $added = \Civi\Api4\Membership::get(FALSE)
      ->addSelect('*', 'status_id:name')
      ->addWhere('contact_id', '=', $live['contact_id'])
      ->addWhere('id', '>', $cancelled['id'])
      ->execute()
      ->single();
    $this->assertEquals($type['id'], $added['membership_type_id']);
    $this->assertNewPeriodPaysFor([$live, $added], $plan);

    $this->payLate((int) $this->getNewContributions($plan)[0]['id']);

    $this->assertNotContains($this->getMembership($added['id'])['status_id:name'], ['Cancelled', 'Deceased']);
    $this->assertDatesNotMoved($added);
    $this->assertEquals($before, $this->getMembershipRecords($cancelled['id']));
  }

  /**
   * An empty setting must not stop the job, and must not renew cancelled
   * memberships.
   */
  public function testJobRunsWithEmptySetting(): void {
    $this->chooseStatuses([]);
    $stopped = $this->createDuePlan('Monthly', MultipleInstalmentRenewalJob::class, [$this->createMembershipType()['id']]);
    $this->endMembership($stopped['membership_ids'][0]);
    $records = $this->getPlanRecords($stopped['id']);
    $due = $this->createDuePlan('Monthly', MultipleInstalmentRenewalJob::class, [$this->createMembershipType()['id']]);
    $before = $this->getMembership($due['membership_ids'][0]);

    $this->runJob(MultipleInstalmentRenewalJob::class);

    $this->assertEquals($records, $this->getPlanRecords($stopped['id']));
    $this->assertOneTermAdded($before);
  }

  /**
   * Changes the setting for this test only, because the job's queue would commit
   * a stored one.
   */
  private function chooseStatuses(array $statusIDs): void {
    Civi::settings()->loadMandatory([CancelledMembershipStatus::SETTING => $statusIDs]);
    $this->assertEquals($statusIDs, Civi::settings()->get(CancelledMembershipStatus::SETTING));
  }

  private function runJob(string $jobClass): void {
    $log = $this->markLog();

    (new $jobClass())->run();

    $this->assertStringNotContainsString('Failed to renew', $this->getLogSince($log));
  }

  /**
   * Creates an unpaid plan whose memberships ended yesterday.
   */
  private function createDuePlan(string $frequency, string $jobClass, array $membershipTypeIDs, array $instalments = []): array {
    $properties = ['paymentPlanFrequency' => $frequency];
    if ($jobClass === PaymentSchemeRenewalJob::class) {
      $properties['paymentSchemeId'] = CRM_MembershipExtras_BAO_PaymentScheme::create([
        'name' => 'Scheme',
        'admin_title' => 'Scheme',
        'public_title' => 'Scheme',
        'public_description' => 'Scheme',
        'enabled' => TRUE,
        'permission' => 'public',
        'parameters' => json_encode([
          'instalments_count' => 2,
          'instalments' => $instalments ?: [['charge_date' => '+1 day'], ['charge_date' => '+1 month']],
        ]),
        'payment_processor' => civicrm_api3('PaymentProcessor', 'getvalue', ['name' => 'Offline Recurring Contribution', 'is_test' => 0, 'return' => 'id']),
      ])->id;
    }

    return $this->createPaymentPlan('-1 year', $membershipTypeIDs, $properties);
  }

  private function addDonation(array $plan, float $amount): void {
    $lineItem = CRM_MembershipExtras_Test_Fabricator_LineItem::fabricate([
      'entity_table' => 'civicrm_contribution_recur',
      'entity_id' => $plan['id'],
      'label' => 'Donation',
      'qty' => 1,
      'unit_price' => $amount,
      'line_total' => $amount,
      'financial_type_id' => 'Donation',
    ]);
    CRM_MembershipExtras_Test_Fabricator_RecurringLineItem::fabricate([
      'contribution_recur_id' => $plan['id'],
      'line_item_id' => $lineItem['id'],
      'start_date' => date('Y-m-d', strtotime('-1 year')),
      'auto_renew' => 1,
    ]);
  }

  /**
   * Adds a membership on the next period tab of View/Modify Future Instalments.
   */
  private function addMembershipToNextPeriod(array $plan, int $membershipTypeID): void {
    $priceFieldValue = $this->getPriceFieldValue($membershipTypeID);
    $lineItem = CRM_MembershipExtras_Test_Fabricator_LineItem::fabricate([
      'entity_table' => 'civicrm_contribution_recur',
      'entity_id' => $plan['id'],
      'price_field_id' => $priceFieldValue['price_field_id'],
      'price_field_value_id' => $priceFieldValue['id'],
      'label' => $priceFieldValue['label'],
      'qty' => 1,
      'unit_price' => self::FEE / 12,
      'line_total' => self::FEE / 12,
      'financial_type_id' => 'Member Dues',
    ]);
    CRM_MembershipExtras_Test_Fabricator_RecurringLineItem::fabricate([
      'contribution_recur_id' => $plan['id'],
      'line_item_id' => $lineItem['id'],
      'auto_renew' => 1,
    ]);
  }

  private function setEndDate(int $membershipID, string $endDate): void {
    CRM_Core_DAO::executeQuery('UPDATE civicrm_membership SET end_date = %1 WHERE id = %2', [
      1 => [date('Y-m-d', strtotime($endDate)), 'String'],
      2 => [$membershipID, 'Integer'],
    ]);
  }

  /**
   * Everything the renewal job adds to or changes on a contact's plans.
   */
  private function getPlanRecords(int $paymentPlanID): array {
    $contactID = (int) CRM_Core_DAO::singleValueQuery('SELECT contact_id FROM civicrm_contribution_recur WHERE id = ' . $paymentPlanID);

    return [
      CRM_Core_DAO::executeQuery("SELECT id, amount, next_sched_contribution_date, contribution_status_id FROM civicrm_contribution_recur WHERE contact_id = $contactID ORDER BY id")->fetchAll(),
      CRM_Core_DAO::executeQuery("SELECT id, total_amount, receive_date FROM civicrm_contribution WHERE contact_id = $contactID ORDER BY id")->fetchAll(),
      $this->getLines($paymentPlanID),
    ];
  }

  private function getLines(int $paymentPlanID): array {
    return CRM_Core_DAO::executeQuery(
      'SELECT sl.id, sl.start_date, sl.end_date, sl.auto_renew, sl.is_removed, li.entity_table, li.entity_id
         FROM membershipextras_subscription_line sl JOIN civicrm_line_item li ON li.id = sl.line_item_id
        WHERE sl.contribution_recur_id = %1 ORDER BY sl.id',
      [1 => [$paymentPlanID, 'Integer']]
    )->fetchAll();
  }

  /**
   * Gets the contributions that the renewal job created, oldest first.
   */
  private function getNewContributions(array $plan): array {
    $contactID = $this->getContribution($plan['contribution_ids'][0])['contact_id'];
    $contributions = civicrm_api3('Contribution', 'get', [
      'sequential' => 1,
      'contact_id' => $contactID,
      'id' => ['>' => max($plan['contribution_ids'])],
      'options' => ['limit' => 0, 'sort' => 'id'],
    ])['values'];
    $this->assertNotEmpty($contributions, 'The plan is renewed');

    return $contributions;
  }

  /**
   * Checks that the new contributions, the plan's amount and its renewing lines
   * are for these memberships only.
   */
  private function assertNewPeriodPaysFor(array $memberships, array $plan): void {
    $expectedIDs = array_map('intval', array_column($memberships, 'id'));
    $expectedAmount = count($memberships) * self::FEE / 12;
    $contributions = $this->getNewContributions($plan);
    foreach ($contributions as $contribution) {
      $this->assertEquals($expectedAmount, (float) $contribution['total_amount']);
      $lineMembershipIDs = \Civi\Api4\LineItem::get(FALSE)
        ->addWhere('contribution_id', '=', $contribution['id'])
        ->addWhere('entity_table', '=', 'civicrm_membership')
        ->execute()
        ->column('entity_id');
      $this->assertEquals($expectedIDs, $lineMembershipIDs);
      $paymentMembershipIDs = array_column(civicrm_api3('MembershipPayment', 'get', ['contribution_id' => $contribution['id']])['values'], 'membership_id');
      $this->assertEquals($expectedIDs, $paymentMembershipIDs);
    }

    $newPlanID = (int) $contributions[0]['contribution_recur_id'];
    $this->assertEquals($expectedAmount, (float) CRM_Core_DAO::singleValueQuery("SELECT amount FROM civicrm_contribution_recur WHERE id = $newPlanID"));
    $renewingLines = array_filter($this->getLines($newPlanID), fn($line) => $line['auto_renew'] && empty($line['end_date']));
    $this->assertEquals($expectedIDs, array_values(array_column($renewingLines, 'entity_id')));
  }

  private function assertNewPeriodStartsAfter(string $endDate, array $plan): void {
    $newPlanID = (int) $this->getNewContributions($plan)[0]['contribution_recur_id'];
    $renewingLines = array_filter($this->getLines($newPlanID), fn($line) => $line['auto_renew'] && empty($line['end_date']));
    foreach ($renewingLines as $line) {
      $this->assertEquals(date('Y-m-d', strtotime("$endDate +1 day")), substr($line['start_date'], 0, 10));
    }
  }

}
