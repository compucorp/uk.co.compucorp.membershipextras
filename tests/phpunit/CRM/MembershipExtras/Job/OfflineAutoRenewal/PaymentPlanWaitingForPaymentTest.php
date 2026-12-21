<?php

use CRM_MembershipExtras_Job_OfflineAutoRenewal_MultipleInstalmentPlan as MultipleInstalmentRenewalJob;
use CRM_MembershipExtras_Job_OfflineAutoRenewal_PaymentSchemePlan as PaymentSchemeRenewalJob;
use CRM_MembershipExtras_Job_OfflineAutoRenewal_SingleInstalmentPlan as SingleInstalmentRenewalJob;
use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;

/**
 * The renewal job, and plans that a member set up on a webform but didn't pay
 * yet.
 *
 * @group headless
 */
class CRM_MembershipExtras_Job_OfflineAutoRenewal_PaymentPlanWaitingForPaymentTest extends CRM_MembershipExtras_Hook_Pre_MembershipPaymentTestHelper {

  public function setUp(): void {
    Civi::settings()->set('membershipextras_paymentplan_days_to_renew_in_advance', 0);
    Civi::settings()->set('membershipextras_paymentplan_update_start_date_renewal', 0);
    // The job's queue locks a table, which commits everything before it. So the
    // plans of earlier tests can still be there.
    CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution_recur SET auto_renew = 0');
  }

  public function getPlanTypes(): array {
    return [
      'several instalments' => ['Monthly', MultipleInstalmentRenewalJob::class],
      'one instalment' => ['Yearly', SingleInstalmentRenewalJob::class],
      'payment scheme' => ['Monthly', PaymentSchemeRenewalJob::class],
    ];
  }

  /**
   * @dataProvider getPlanTypes
   */
  public function testPlanWaitingForFirstPaymentIsNotRenewed(string $frequency, string $jobClass): void {
    $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    MembershipTermFlag::createForPaymentPlan($plan['id'], $before['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $recordsBefore = $this->countPlansAndContributions($before['contact_id']);

    $log = $this->getCiviLogOf(fn() => (new $jobClass())->run());

    $this->assertMatchesRegularExpression("/Skipped the renewal of these payment plans.*: (\d+, )*{$plan['id']}\b/", $log);
    $this->assertDatesNotMoved($before);
    $this->assertEquals($recordsBefore, $this->countPlansAndContributions($before['contact_id']), 'No new plan or contribution');

    $this->pay($plan['contribution_ids'][0]);
    $this->assertOneTermAdded($before, 'The payment adds the term');
  }

  /**
   * Once the flag is used, the plan renews when it is due again.
   *
   * @dataProvider getPlanTypes
   */
  public function testPlanWithUsedFlagIsRenewed(string $frequency, string $jobClass): void {
    $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    MembershipTermFlag::createForPaymentPlan($plan['id'], $before['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $flagID = array_values(MembershipTermFlag::lockUnusedFlags($plan['contribution_ids'][0], $plan['id'], [$before['id']]))[0];
    MembershipTermFlag::markAsUsed($flagID, $plan['contribution_ids'][0]);

    (new $jobClass())->run();

    $this->assertOneTermAdded($before, 'The renewal job adds the term');
  }

  /**
   * The renewal job gives the term, so the payment of the new contribution adds
   * nothing.
   *
   * @dataProvider getPlanTypes
   */
  public function testPaymentAfterRenewalJobDoesNotMoveEndDate(string $frequency, string $jobClass): void {
    $plan = $this->createDuePlan($frequency, $jobClass, [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    $lastContributionID = max($plan['contribution_ids']);

    (new $jobClass())->run();

    $this->assertOneTermAdded($before);
    $renewed = $this->getMembership($before['id']);
    $newContributions = \Civi\Api4\Contribution::get(FALSE)
      ->addWhere('id', '>', $lastContributionID)
      ->addWhere('contact_id', '=', $before['contact_id'])
      ->addOrderBy('id')
      ->execute()
      ->column('id');
    $this->assertNotEmpty($newContributions);
    $this->assertCount(0, \Civi\Api4\MembershipTermFlag::get(FALSE)->addWhere('membership_id', '=', $before['id'])->execute(), 'The job creates no flag');

    foreach (array_slice($newContributions, 0, 2) as $contributionID) {
      $this->pay($contributionID, 'Contribution.completetransaction');
      $this->assertDatesNotMoved($renewed, 'After the payment:');
    }
  }

  /**
   * A membership that will not renew must not keep the rest of the plan from
   * renewing.
   *
   * @dataProvider getMembershipsThatDoNotCount
   */
  public function testFlagOfMembershipThatDoesNotRenewIsIgnored(string $change): void {
    $plan = $this->createDuePlan('Monthly', MultipleInstalmentRenewalJob::class, [
      $this->createMembershipType()['id'],
      $this->createMembershipType()['id'],
    ]);
    [$renewing, $stopped] = array_map([$this, 'getMembership'], $plan['membership_ids']);
    MembershipTermFlag::createForPaymentPlan($plan['id'], $stopped['id'], MembershipTermFlag::SOURCE_WEBFORM);
    if ($change === 'removed from plan') {
      CRM_Core_DAO::executeQuery(
        'UPDATE membershipextras_subscription_line sl JOIN civicrm_line_item li ON li.id = sl.line_item_id SET sl.auto_renew = 0 WHERE li.entity_id = %1',
        [1 => [$stopped['id'], 'Integer']]
      );
    }
    else {
      civicrm_api3('Membership', 'create', ['id' => $stopped['id'], 'status_id' => $change, 'is_override' => 1]);
    }

    (new MultipleInstalmentRenewalJob())->run();

    $this->assertOneTermAdded($renewing);
  }

  public function getMembershipsThatDoNotCount(): array {
    return [
      'cancelled' => ['Cancelled'],
      'deceased' => ['Deceased'],
      'taken off the plan' => ['removed from plan'],
    ];
  }

  public function getInvoiceFlagSources(): array {
    return [
      'pay later webform' => [MembershipTermFlag::SOURCE_WEBFORM],
      'back office Renew form' => [MembershipTermFlag::SOURCE_RENEW_FORM],
    ];
  }

  /**
   * A member on a plan renews without one and gets an invoice. Until it is
   * paid, the plan waits, so the payment doesn't add a second term.
   *
   * @dataProvider getInvoiceFlagSources
   */
  public function testPlanOfMemberWithUnpaidRenewalInvoiceIsNotRenewed(string $source): void {
    $plan = $this->createDuePlan('Monthly', MultipleInstalmentRenewalJob::class, [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    MembershipTermFlag::createForContribution($this->createRenewalInvoice($before['contact_id'], 'Pending'), $before['id'], $source);
    $recordsBefore = $this->countPlansAndContributions($before['contact_id']);

    $log = $this->getCiviLogOf(fn() => (new MultipleInstalmentRenewalJob())->run());

    $this->assertMatchesRegularExpression("/Skipped the renewal of these payment plans.*: (\d+, )*{$plan['id']}\b/", $log);
    $this->assertDatesNotMoved($before);
    $this->assertEquals($recordsBefore, $this->countPlansAndContributions($before['contact_id']), 'No new plan or contribution');
  }

  /**
   * An invoice that can't be paid any more doesn't stop the plan for ever.
   *
   * @dataProvider getClosedInvoiceStatuses
   */
  public function testPlanOfMemberWithClosedRenewalInvoiceIsRenewed(string $status): void {
    $plan = $this->createDuePlan('Monthly', MultipleInstalmentRenewalJob::class, [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    $invoiceID = $this->createRenewalInvoice($before['contact_id'], 'Pending');
    MembershipTermFlag::createForContribution($invoiceID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);
    civicrm_api3('Contribution', 'create', ['id' => $invoiceID, 'contribution_status_id' => $status]);

    (new MultipleInstalmentRenewalJob())->run();

    $this->assertOneTermAdded($before);
  }

  public function getClosedInvoiceStatuses(): array {
    return [
      'cancelled' => ['Cancelled'],
      'failed' => ['Failed'],
    ];
  }

  private function createRenewalInvoice(int $contactID, string $status): int {
    return (int) civicrm_api3('Contribution', 'create', [
      'contact_id' => $contactID,
      'financial_type_id' => 'Member Dues',
      'total_amount' => 120,
      'contribution_status_id' => $status,
      'is_pay_later' => 1,
    ])['id'];
  }

  /**
   * One plan that waits must not hold up the others.
   */
  public function testOtherPlansAreRenewedInSameRun(): void {
    $waiting = $this->createDuePlan('Monthly', MultipleInstalmentRenewalJob::class, [$this->createMembershipType()['id']]);
    $due = $this->createDuePlan('Monthly', MultipleInstalmentRenewalJob::class, [$this->createMembershipType()['id']]);
    $waitingBefore = $this->getMembership($waiting['membership_ids'][0]);
    $dueBefore = $this->getMembership($due['membership_ids'][0]);
    MembershipTermFlag::createForPaymentPlan($waiting['id'], $waitingBefore['id'], MembershipTermFlag::SOURCE_WEBFORM);

    (new MultipleInstalmentRenewalJob())->run();

    $this->assertDatesNotMoved($waitingBefore);
    $this->assertOneTermAdded($dueBefore);
  }

  /**
   * Creates an unpaid plan whose membership ended yesterday.
   */
  private function createDuePlan(string $frequency, string $jobClass, array $membershipTypeIDs): array {
    $properties = ['paymentPlanFrequency' => $frequency];
    if ($jobClass === PaymentSchemeRenewalJob::class) {
      $properties['paymentSchemeId'] = CRM_MembershipExtras_BAO_PaymentScheme::create([
        'name' => 'Scheme',
        'admin_title' => 'Scheme',
        'public_title' => 'Scheme',
        'public_description' => 'Scheme',
        'enabled' => TRUE,
        'permission' => 'public',
        'parameters' => '{"instalments_count": 2, "instalments": [{"percentage": 50, "charge_date": "+1 day"}, {"percentage": 50, "charge_date": "+1 month"}]}',
        'payment_processor' => civicrm_api3('PaymentProcessor', 'getvalue', ['name' => 'Offline Recurring Contribution', 'is_test' => 0, 'return' => 'id']),
      ])->id;
    }

    return $this->createPaymentPlan('-1 year', $membershipTypeIDs, $properties);
  }

  private function countPlansAndContributions(int $contactID): array {
    return [
      \Civi\Api4\ContributionRecur::get(FALSE)->selectRowCount()->addWhere('contact_id', '=', $contactID)->execute()->count(),
      \Civi\Api4\Contribution::get(FALSE)->selectRowCount()->addWhere('contact_id', '=', $contactID)->execute()->count(),
    ];
  }

}
