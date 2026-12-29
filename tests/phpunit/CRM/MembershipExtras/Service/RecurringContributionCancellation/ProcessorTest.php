<?php

use CRM_MembershipExtras_Helper_LatestPaymentPlan as LatestPaymentPlan;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Answers as Answers;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationException as CancellationException;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier as Classifier;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate as Mandate;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Processor as Processor;

/**
 * @group headless
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_ProcessorTest extends BaseHeadlessTest implements \Civi\Test\HookInterface {

  use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationTestTrait;

  /**
   * @var string|null
   */
  private $failOnSaveOf;

  /**
   * @var string|null
   */
  private $rollBackOnSaveOf;

  /**
   * @var array
   */
  private $usage = [];

  /**
   * @var int
   */
  private $cancelCalls = 0;

  public function hook_civicrm_pre($op, $objectName, $id, &$params) {
    if ($objectName === $this->failOnSaveOf) {
      throw new CRM_Core_Exception('Could not be saved');
    }
    if ($objectName === $this->rollBackOnSaveOf) {
      (new CRM_Core_Transaction())->rollback()->commit();
    }
  }

  public function hook_membershipextras_recurContributionMandateUsage($recurContribution, &$usage) {
    $usage = $this->usage + $usage;
  }

  public function hook_membershipextras_preRecurContributionCancellation($recurContribution, $isPaymentPlan, &$isProcessed) {
    $this->cancelCalls++;
    $isProcessed = TRUE;
  }

  public function testMemberIsLeaving() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $before = $this->getMembership($this->getMembershipIDsOnPlan($planID)[0]);

    $this->cancel($planID, new Answers());

    $plan = $this->getPlan($planID);
    $this->assertSame('Cancelled', $plan['contribution_status_id:name']);
    $this->assertNotEmpty($plan['cancel_date']);
    $this->assertSame('The member is leaving', $plan['cancel_reason']);
    $this->assertFalse($plan['auto_renew']);
    $this->assertTrue(LatestPaymentPlan::isLatest($planID));

    $membership = $this->getMembership($before['id']);
    $this->assertSame('Cancelled', $membership['status_id:name']);
    $this->assertTrue($membership['is_override']);
    $this->assertNull($membership['status_override_end_date']);
    $this->assertSame($before['end_date'], $membership['end_date']);
    $this->assertNull($membership['contribution_recur_id'], 'Otherwise CiviCRM shows "Auto-renew error"');

    $line = $this->getLines($planID)[0];
    $this->assertEquals(0, $line['auto_renew']);
    $this->assertEquals(0, $line['is_removed']);
    $this->assertSame($before['end_date'], substr($line['end_date'], 0, 10));

    $this->assertSame(['Cancelled' => 12], $this->countContributions($planID));
  }

  public function testCancelledInstalmentsGetADateAndAReason() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()], ['frequency' => 'Yearly']);

    $this->cancel($planID, new Answers());

    $contribution = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('cancel_date', 'cancel_reason')
      ->addWhere('contribution_recur_id', '=', $planID)
      ->execute()
      ->single();
    $this->assertNotEmpty($contribution['cancel_date']);
    $this->assertSame('Cancelled because related recurring contribution was cancelled.', $contribution['cancel_reason']);
  }

  /**
   * @dataProvider provideMembershipStatuses
   */
  public function testMemberWillPayAnotherWay(string $status) {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $this->setMembershipStatus($membershipID, $status);
    $before = $this->getMembership($membershipID);

    $this->cancel($planID, new Answers(Answers::REASON_PAY_ANOTHER_WAY));

    $this->assertSame(['contribution_recur_id' => NULL] + $before, ['contribution_recur_id' => NULL] + $this->getMembership($membershipID));
    $this->assertNull($this->getMembership($membershipID)['contribution_recur_id']);
    $this->assertSame('The member will pay another way', $this->getPlan($planID)['cancel_reason']);
  }

  /**
   * @dataProvider provideOtherRecurringContributions
   */
  public function testMembershipThatPointsAtSomethingElse(string $status, bool $isLinkKept) {
    $contactID = $this->createContact();
    $planID = $this->createPlan($contactID, [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $otherID = $this->createRecurringContribution($contactID);
    $this->setPlanStatus($otherID, $status);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$otherID} WHERE id = {$membershipID}");

    $this->cancel($planID, new Answers(Answers::REASON_PAY_ANOTHER_WAY));

    $this->assertSame($isLinkKept ? $otherID : NULL, $this->getMembership($membershipID)['contribution_recur_id']);
  }

  public function provideOtherRecurringContributions(): array {
    return ['still active' => ['In Progress', TRUE], 'already cancelled' => ['Cancelled', FALSE]];
  }

  public function provideMembershipStatuses(): array {
    return ['Current' => ['Current'], 'Pending' => ['Pending'], 'Grace' => ['Grace'], 'Cancelled' => ['Cancelled']];
  }

  public function testUnpaidInstalmentsCanBeLeftOpen() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $this->cancel($planID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_KEEP, NULL, Answers::INSTALMENTS_LEAVE));

    $this->assertSame(['Pending' => 12], $this->countContributions($planID));
    $this->assertSame('Cancelled', $this->getPlan($planID)['contribution_status_id:name']);
  }

  /**
   * An instalment that was already submitted to GoCardless or added to a Direct
   * Debit batch can still be collected. Both record the payment as is done here.
   *
   * @dataProvider provideAnswers
   */
  public function testPaymentThatArrivesAfterwardsIsRecorded(string $reason, string $instalments) {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $contributionID = \Civi\Api4\Contribution::get(FALSE)->addWhere('contribution_recur_id', '=', $planID)->addOrderBy('id')->execute()->first()['id'];
    $this->cancel($planID, new Answers($reason, Answers::END_DATE_KEEP, NULL, $instalments));
    $membership = $this->getMembership($this->getMembershipIDsOnPlan($planID)[0]);

    civicrm_api3('Payment', 'create', ['contribution_id' => $contributionID, 'total_amount' => 10, 'payment_instrument_id' => 'EFT']);

    $contribution = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name', 'paid_amount')
      ->addWhere('id', '=', $contributionID)
      ->execute()
      ->single();
    $this->assertSame('Completed', $contribution['contribution_status_id:name']);
    $this->assertEquals(10, $contribution['paid_amount']);
    $this->assertSame('Cancelled', $this->getPlan($planID)['contribution_status_id:name']);
    $this->assertSame($membership, $this->getMembership($membership['id']));
    $activities = \Civi\Api4\Activity::get(FALSE)
      ->addWhere('activity_type_id:name', '=', CRM_MembershipExtras_Service_LatePaymentActivity::ACTIVITY_TYPE)
      ->addWhere('source_record_id', '=', $contributionID)
      ->execute();
    $this->assertCount(1, $activities, 'Staff are told, so that they can refund it');
  }

  public function provideAnswers(): array {
    return [
      'member leaving, instalments cancelled' => [Answers::REASON_LEAVING, Answers::INSTALMENTS_CANCEL],
      'member leaving, instalments left open' => [Answers::REASON_LEAVING, Answers::INSTALMENTS_LEAVE],
      'member paying another way, instalments cancelled' => [Answers::REASON_PAY_ANOTHER_WAY, Answers::INSTALMENTS_CANCEL],
      'member paying another way, instalments left open' => [Answers::REASON_PAY_ANOTHER_WAY, Answers::INSTALMENTS_LEAVE],
    ];
  }

  public function testUnpaidTestInstalmentsAreCancelledToo() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET is_test = 1 WHERE contribution_recur_id = {$planID}");

    $this->cancel($planID, new Answers());

    $pendingID = CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', 'Pending');
    $this->assertSame('0', CRM_Core_DAO::singleValueQuery("SELECT COUNT(*) FROM civicrm_contribution WHERE contribution_recur_id = {$planID} AND contribution_status_id = {$pendingID}"));
  }

  public function testOnlyPendingInstalmentsAreCancelled() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $contributionIDs = \Civi\Api4\Contribution::get(FALSE)->addWhere('contribution_recur_id', '=', $planID)->addOrderBy('id')->execute()->column('id');
    foreach (['Partially paid', 'Failed', 'Completed'] as $index => $status) {
      $statusID = CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $status);
      CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET contribution_status_id = {$statusID} WHERE id = {$contributionIDs[$index]}");
    }

    $this->cancel($planID, new Answers());

    $this->assertEquals(['Partially paid' => 1, 'Failed' => 1, 'Completed' => 1, 'Cancelled' => 9], $this->countContributions($planID));
    $this->assertSame('Cancelled', $this->getPlan($planID)['contribution_status_id:name']);
  }

  public function testEndDateCanBeTheStartDate() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $startDate = $this->getMembership($membershipID)['start_date'];

    $this->cancel($planID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_OTHER, $startDate));

    $this->assertSame($startDate, $this->getMembership($membershipID)['end_date']);
  }

  public function testEndDateToday() {
    $contactID = $this->createContact();
    $types = [$this->createMembershipType('Gold'), $this->createMembershipType('Student'), $this->createMembershipType('Associate'), $this->createMembershipType('Life')];
    $planID = $this->createPlan($contactID, $types);
    [$live, $ended, $cancelled, $lifetime] = $this->getMembershipIDsOnPlan($planID);
    $lastMonth = date('Y-m-d', strtotime('-1 month'));
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET end_date = '{$lastMonth}' WHERE id = {$ended}");
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET end_date = NULL WHERE id = {$lifetime}");
    $this->setMembershipStatus($cancelled, 'Cancelled');
    $cancelledBefore = $this->getMembership($cancelled);

    $this->cancel($planID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_TODAY));

    $this->assertSame(date('Y-m-d'), $this->getMembership($live)['end_date']);
    $this->assertSame($lastMonth, $this->getMembership($ended)['end_date'], 'An end date never moves later');
    $this->assertSame('Cancelled', $this->getMembership($ended)['status_id:name']);
    $this->assertSame(date('Y-m-d'), $this->getMembership($lifetime)['end_date']);
    $this->assertSame($cancelledBefore['end_date'], $this->getMembership($cancelled)['end_date']);
    $this->assertSame($cancelledBefore['is_override'], $this->getMembership($cancelled)['is_override']);
    $this->assertSame(
      [date('Y-m-d'), $lastMonth, $cancelledBefore['end_date'], date('Y-m-d')],
      array_map(fn($line) => substr($line['end_date'], 0, 10), $this->getLines($planID)),
      'Each line ends with its membership'
    );
  }

  public function testDeceasedMembershipIsNotChanged() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $this->setMembershipStatus($membershipID, 'Deceased');
    $before = $this->getMembership($membershipID);

    $this->cancel($planID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_TODAY));

    $this->assertSame(['contribution_recur_id' => NULL] + $before, ['contribution_recur_id' => NULL] + $this->getMembership($membershipID));
  }

  public function testKeepingTheEndDateLeavesALifetimeMembershipWithoutOne() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET end_date = NULL WHERE id = {$membershipID}");

    $this->cancel($planID, new Answers());

    $this->assertNull($this->getMembership($membershipID)['end_date']);
    $this->assertSame('Cancelled', $this->getMembership($membershipID)['status_id:name']);
  }

  public function testEndDateInTheFuture() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $nextMonth = date('Y-m-d', strtotime('+1 month'));

    $this->cancel($planID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_OTHER, $nextMonth));

    $membership = $this->getMembership($this->getMembershipIDsOnPlan($planID)[0]);
    $this->assertSame('Cancelled', $membership['status_id:name']);
    $this->assertSame($nextMonth, $membership['end_date']);
  }

  /**
   * It has to be found before the mandate is cancelled, which can't be undone.
   */
  public function testEndDateBeforeTheStartDateChangesNothing() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET payment_processor_id = {$this->createPaymentProvider()} WHERE id = {$planID}");
    $this->usage = ['provider' => 'gocardless', 'has_mandate' => TRUE, 'used_by' => [$planID]];

    try {
      $this->cancel($planID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_OTHER, '2001-01-01'));
      $this->fail('It should not be cancelled');
    }
    catch (CancellationException $e) {
      $this->assertStringContainsString('Gold Member', $e->getMessage());
      $this->assertFalse($e->isStoppedByProvider());
    }
    $this->assertSame(0, $this->cancelCalls);
    $this->assertSame('In Progress', $this->getPlan($planID)['contribution_status_id:name']);
  }

  public function testPlanWithoutAStatusCanBeCancelled() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->setPlanStatus($planID, NULL);

    $this->cancel($planID, new Answers());

    $this->assertSame('Cancelled', $this->getPlan($planID)['contribution_status_id:name']);
  }

  public function testInheritedMembershipFollows() {
    [$planID, $membershipID, $inheritedID, $employeeID] = $this->createPlanWithInheritedMembership();

    $this->cancel($planID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_TODAY));

    foreach ([$membershipID, $inheritedID] as $id) {
      $membership = $this->getMembership($id);
      $this->assertSame('Cancelled', $membership['status_id:name']);
      $this->assertSame(date('Y-m-d'), $membership['end_date']);
      $this->assertNull($membership['contribution_recur_id']);
    }
    $this->assertContains($employeeID, $this->getActivity($planID)['target_contact_id']);
  }

  /**
   * Core copies the end date too, but each membership has its own.
   *
   * @dataProvider provideEndDatesOfInheritedMemberships
   */
  public function testEndDateOfAnInheritedMembership(?string $ownDate, string $endDateOption, ?string $otherDate, ?string $expectedDate, ?string $mainDate = '+6 months') {
    [$planID, $membershipID, $inheritedID] = $this->createPlanWithInheritedMembership();
    $secondLevelID = $this->createMembershipInheritedFrom($inheritedID, $this->createContact('Amy'));
    $toDate = fn($date) => $date === NULL ? NULL : date('Y-m-d', strtotime($date));
    foreach ([$membershipID => $mainDate, $inheritedID => $ownDate, $secondLevelID => $ownDate] as $id => $date) {
      CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET end_date = NULLIF('{$toDate($date)}', '') WHERE id = {$id}");
    }

    $this->cancel($planID, new Answers(Answers::REASON_LEAVING, $endDateOption, $toDate($otherDate)));

    foreach ([$inheritedID, $secondLevelID] as $id) {
      $membership = $this->getMembership($id);
      $this->assertSame($toDate($expectedDate), $membership['end_date']);
      $this->assertSame('Cancelled', $membership['status_id:name']);
      $this->assertTrue($membership['is_override']);
      $this->assertNull($membership['contribution_recur_id']);
    }
  }

  public function provideEndDatesOfInheritedMemberships(): array {
    return [
      'kept, ends before the main one' => ['+2 months', Answers::END_DATE_KEEP, NULL, '+2 months'],
      'kept, ends after the main one' => ['+9 months', Answers::END_DATE_KEEP, NULL, '+9 months'],
      'kept, has no end date' => [NULL, Answers::END_DATE_KEEP, NULL, NULL],
      'kept, the main one has no end date' => ['+2 months', Answers::END_DATE_KEEP, NULL, '+2 months', NULL],
      'another date, after the main one' => ['+9 months', Answers::END_DATE_OTHER, '+8 months', '+8 months'],
      'another date, has no end date' => [NULL, Answers::END_DATE_OTHER, '+8 months', '+8 months'],
      'another date, after its own' => ['+2 months', Answers::END_DATE_OTHER, '+4 months', '+2 months'],
      'another date, before its own' => ['+5 months', Answers::END_DATE_OTHER, '+4 months', '+4 months'],
      'today' => ['+2 months', Answers::END_DATE_TODAY, NULL, 'today'],
    ];
  }

  /**
   * Core deletes an inherited membership when the relationship has ended.
   */
  public function testActivitySaysThatAnInheritedMembershipIsDeleted() {
    [$planID, , $inheritedID, $employeeID] = $this->createPlanWithInheritedMembership();
    CRM_Core_DAO::executeQuery("UPDATE civicrm_relationship SET is_active = 0 WHERE contact_id_a = {$employeeID}");

    $this->cancel($planID, new Answers());

    $this->assertNull(CRM_Core_DAO::singleValueQuery("SELECT id FROM civicrm_membership WHERE id = {$inheritedID}"));
    $this->assertStringContainsString("(ID {$inheritedID}) deleted by CiviCRM, because it can no longer be inherited", $this->getActivity($planID)['details']);
  }

  /**
   * Core copies the status and dates of a membership to the inherited ones when
   * it is saved, also to one that had already ended by itself.
   *
   * @dataProvider provideEndedInheritedMemberships
   */
  public function testInheritedMembershipThatHasEndedIsNotChanged(string $status, ?string $endDate, string $endDateOption) {
    [$planID, $membershipID, $inheritedID] = $this->createPlanWithInheritedMembership();
    $this->setMembershipStatus($inheritedID, $status);
    $endDate = $endDate === NULL ? 'NULL' : "'" . date('Y-m-d', strtotime($endDate)) . "'";
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET end_date = {$endDate}, join_date = '2020-01-01' WHERE id = {$inheritedID}");
    $before = $this->getMembership($inheritedID);

    $this->cancel($planID, new Answers(Answers::REASON_LEAVING, $endDateOption));

    $this->assertSame('Cancelled', $this->getMembership($membershipID)['status_id:name']);
    $this->assertSame(['contribution_recur_id' => NULL] + $before, ['contribution_recur_id' => NULL] + $this->getMembership($inheritedID));
    $activity = $this->getActivity($planID)['details'];
    $this->assertStringContainsString("(ID {$inheritedID}) was already {$status}, not changed", $activity);
    $this->assertStringNotContainsString("(ID {$inheritedID}) changed from", $activity);
  }

  public function provideEndedInheritedMemberships(): array {
    return [
      'ended earlier' => ['Cancelled', '-10 days', Answers::END_DATE_KEEP],
      'ends later than the new end date' => ['Cancelled', '+2 months', Answers::END_DATE_TODAY],
      'no end date' => ['Cancelled', NULL, Answers::END_DATE_KEEP],
      'deceased' => ['Deceased', '-10 days', Answers::END_DATE_KEEP],
    ];
  }

  public function testInheritedMembershipIsDetached() {
    [$planID, , $inheritedID] = $this->createPlanWithInheritedMembership();
    $before = $this->getMembership($inheritedID);

    $this->cancel($planID, new Answers(Answers::REASON_PAY_ANOTHER_WAY));

    $after = $this->getMembership($inheritedID);
    $this->assertNull($after['contribution_recur_id']);
    $this->assertSame([$before['status_id:name'], $before['end_date']], [$after['status_id:name'], $after['end_date']]);
  }

  public function testMembershipThatIsNoLongerOnThePlanIsNotTouched() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $this->removeLines($planID);
    $before = $this->getMembership($membershipID);

    $this->cancel($planID, new Answers());

    $this->assertSame($before, $this->getMembership($membershipID));
    $this->assertNull($this->getPlan($planID)['cancel_reason']);
  }

  /**
   * An annual plan is renewed on the same recurring contribution, and keeps the
   * line of what it no longer pays for.
   */
  public function testMembershipThatAnAnnualPlanDidNotRenewIsNotTouched() {
    [$planID, $renewedID, $endedID] = $this->createRenewedAnnualPlan($this->createContact(), $this->createMembershipType(), $this->createMembershipType('Student Member'));
    $before = $this->getMembership($endedID);

    $this->cancel($planID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_TODAY));

    $this->assertSame('Cancelled', $this->getMembership($renewedID)['status_id:name']);
    $this->assertSame($before, $this->getMembership($endedID));
  }

  public function testActivitySaysThatAnEarlierSubscriptionStaysActive() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->usage = ['provider' => 'gocardless', 'has_subscription' => TRUE];

    $this->cancel($newPlanID, new Answers());

    $this->assertStringContainsString("GoCardless not contacted for plan #{$oldPlanID}, its subscription stays active", $this->getActivity($newPlanID)['details']);
  }

  public function testInstalmentsOfAnEarlierOpenPeriodCanBeLeftOpen() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());

    $this->cancel($newPlanID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_KEEP, NULL, Answers::INSTALMENTS_LEAVE));

    $this->assertSame('Cancelled', $this->getPlan($oldPlanID)['contribution_status_id:name']);
    $this->assertSame(['Pending' => 12], $this->countContributions($oldPlanID));
  }

  public function testEarlierOpenPeriodIsCancelledToo() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());

    $this->cancel($newPlanID, new Answers());

    $oldPlan = $this->getPlan($oldPlanID);
    $this->assertSame('Cancelled', $oldPlan['contribution_status_id:name']);
    $this->assertFalse($oldPlan['auto_renew']);
    $this->assertNull($oldPlan['cancel_reason']);
    $this->assertEquals(0, $this->getLines($oldPlanID)[0]['auto_renew']);
    $this->assertEmpty($this->getLines($oldPlanID)[0]['end_date'], 'Only the latest period gets the end date');
    $this->assertSame(['Cancelled' => 12], $this->countContributions($oldPlanID));
  }

  public function testCompletedPeriodIsLeftAlone() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType(), ['status' => 'Completed']);
    $before = $this->getPlan($oldPlanID);

    $this->cancel($newPlanID, new Answers());

    $this->assertSame($before, $this->getPlan($oldPlanID));
  }

  public function testOldPeriodOnly() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $membershipID = $this->getMembershipIDsOnPlan($newPlanID)[0];
    $membershipBefore = $this->getMembership($membershipID);
    $newPlanBefore = $this->getPlan($newPlanID);

    $this->cancel($oldPlanID, new Answers());

    $this->assertSame('Cancelled', $this->getPlan($oldPlanID)['contribution_status_id:name']);
    $this->assertNull($this->getPlan($oldPlanID)['cancel_reason']);
    $this->assertSame(['Cancelled' => 12], $this->countContributions($oldPlanID));
    $this->assertSame($newPlanBefore, $this->getPlan($newPlanID));
    $this->assertSame(['Pending' => 12], $this->countContributions($newPlanID));
    $this->assertSame($membershipBefore, $this->getMembership($membershipID));
  }

  public function testRecurringContributionWithAMembership() {
    $contactID = $this->createContact();
    $planID = $this->createPlan($contactID, [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $recurID = $this->createRecurringContribution($contactID);
    $contributionID = $this->createContribution($contactID, $recurID);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$recurID} WHERE id = {$membershipID}");

    $this->cancel($recurID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_TODAY, NULL, Answers::INSTALMENTS_LEAVE));

    $this->assertSame('Cancelled', $this->getPlan($recurID)['contribution_status_id:name']);
    $this->assertSame('The member is leaving', $this->getPlan($recurID)['cancel_reason']);
    $this->assertSame('Cancelled', $this->getMembership($membershipID)['status_id:name']);
    $this->assertSame(date('Y-m-d'), $this->getMembership($membershipID)['end_date']);
    $this->assertSame(['Cancelled' => 1], $this->countContributions($recurID), 'Always cancelled, as there is no question for it');
    $this->assertSame('Recurring contribution #' . $recurID . ' cancelled', $this->getActivity($recurID)['subject']);
    $this->assertNotEmpty($contributionID);
  }

  public function testMemberWithoutAPlanWillPayAnotherWay() {
    $contactID = $this->createContact();
    $planID = $this->createPlan($contactID, [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $recurID = $this->createRecurringContribution($contactID);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$recurID} WHERE id = {$membershipID}");
    $before = $this->getMembership($membershipID);

    $this->cancel($recurID, new Answers(Answers::REASON_PAY_ANOTHER_WAY));

    $this->assertSame('Cancelled', $this->getPlan($recurID)['contribution_status_id:name']);
    $this->assertSame('The member will pay another way', $this->getPlan($recurID)['cancel_reason']);
    $this->assertSame(array_merge($before, ['contribution_recur_id' => NULL]), $this->getMembership($membershipID));
  }

  public function testDonation() {
    $contactID = $this->createContact();
    $recurID = $this->createRecurringContribution($contactID);
    $this->createContribution($contactID, $recurID);

    $this->cancel($recurID, new Answers());

    $this->assertSame('Cancelled', $this->getPlan($recurID)['contribution_status_id:name']);
    $this->assertNull($this->getPlan($recurID)['cancel_reason']);
    $this->assertSame(['Cancelled' => 1], $this->countContributions($recurID));
  }

  /**
   * During a release this runs before the upgrade step that adds the type.
   */
  public function testActivityIsAddedBeforeTheUpgradeStepHasRun() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $typeID = \Civi\Api4\OptionValue::get(FALSE)
      ->addWhere('option_group_id:name', '=', 'activity_type')
      ->addWhere('name', '=', 'cancel_payment_plan')
      ->execute()
      ->single()['id'];
    CRM_Core_BAO_OptionValue::deleteRecord(['id' => $typeID]);

    $this->cancel($planID, new Answers());

    $this->assertSame('Cancelled', $this->getPlan($planID)['contribution_status_id:name']);
    $this->assertSame("Payment plan #{$planID} cancelled", $this->getActivity($planID)['subject']);
  }

  public function testActivitySaysWhatChanged() {
    $contactID = $this->createContact();
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($contactID, $this->createMembershipType());
    $oldEndDate = $this->getMembership($this->getMembershipIDsOnPlan($newPlanID)[0])['end_date'];

    $this->cancel($newPlanID, new Answers(Answers::REASON_LEAVING, Answers::END_DATE_TODAY));

    $activity = $this->getActivity($newPlanID);
    $this->assertSame("Payment plan #{$newPlanID} cancelled", $activity['subject']);
    $this->assertSame('Completed', $activity['status_id:name']);
    $this->assertSame([$contactID], $activity['target_contact_id']);
    $expected = [
      'Reason: The member is leaving',
      'set to Cancelled',
      CRM_Utils_Date::customFormat($oldEndDate) . ' to ' . CRM_Utils_Date::customFormat(date('Y-m-d')),
      "Earlier plan #{$oldPlanID} cancelled",
      'Unpaid contributions cancelled: 24',
      'Nothing sent to a payment provider',
    ];
    foreach ($expected as $text) {
      $this->assertStringContainsString($text, $activity['details']);
    }
    $this->assertSame(2, \Civi\Api4\Activity::get(FALSE)
      ->selectRowCount()
      ->addWhere('activity_type_id:name', '=', 'Cancel Recurring Contribution')
      ->addWhere('source_record_id', 'IN', [$oldPlanID, $newPlanID])
      ->execute()
      ->count(), "CiviCRM's own activity is still added");
  }

  public function testFailureChangesNothingInCiviCRM() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $planBefore = $this->getPlan($planID);
    $membershipBefore = $this->getMembership($membershipID);
    $this->failOnSaveOf = 'Activity';

    try {
      $this->cancel($planID, new Answers());
      $this->fail('It should not be cancelled');
    }
    catch (CancellationException $e) {
      $this->assertFalse($e->isStoppedByProvider());
    }

    $this->assertSame($planBefore, $this->getPlan($planID));
    $this->assertSame($membershipBefore, $this->getMembership($membershipID));
    $this->assertSame(['Pending' => 12], $this->countContributions($planID));
    $this->failOnSaveOf = NULL;
    $this->cancel($planID, new Answers());
    $this->assertSame('Cancelled', $this->getPlan($planID)['contribution_status_id:name'], 'It can be run again');
  }

  /**
   * Something can undo the changes without an error, for example another
   * extension. Staff must not be told that it is cancelled then.
   */
  public function testChangesThatAreUndoneQuietlyAreAFailure() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->rollBackOnSaveOf = 'Activity';

    try {
      $this->cancel($planID, new Answers());
      $this->fail('It should not be cancelled');
    }
    catch (CancellationException $e) {
      $this->assertStringContainsString('has failed', $e->getMessage());
    }

    $this->assertSame('In Progress', $this->getPlan($planID)['contribution_status_id:name']);
  }

  /**
   * Two people can have the form open, and both confirm.
   */
  public function testCancellingTwiceChangesNothingTheSecondTime() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $classification = Classifier::classify($planID);
    $mandate = new Mandate($classification);
    $this->cancel($planID, new Answers(Answers::REASON_PAY_ANOTHER_WAY));
    $before = $this->getMembership($membershipID);

    try {
      (new Processor($classification, $mandate, new Answers()))->process();
      $this->fail('It should not be cancelled again');
    }
    catch (CancellationException $e) {
      $this->assertSame('It is already Cancelled.', $e->getMessage());
    }

    $this->assertSame(1, $this->cancelCalls);
    $this->assertSame($before, $this->getMembership($membershipID));
    $this->assertSame('The member will pay another way', $this->getPlan($planID)['cancel_reason']);
  }

  /**
   * The mandate is cancelled first, and that can't be undone.
   */
  public function testFailureAfterTheProviderHasStoppedCollecting() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $processorID = $this->createPaymentProvider();
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET payment_processor_id = {$processorID} WHERE id = {$planID}");
    $this->usage = ['provider' => 'gocardless', 'has_mandate' => TRUE, 'used_by' => [$planID]];
    $planBefore = $this->getPlan($planID);
    $this->failOnSaveOf = 'Activity';

    try {
      $this->cancel($planID, new Answers());
      $this->fail('It should not be cancelled');
    }
    catch (CancellationException $e) {
      $this->assertTrue($e->isStoppedByProvider());
    }

    $this->assertSame($planBefore, $this->getPlan($planID));
    $this->assertSame(['Pending' => 12], $this->countContributions($planID));
    $this->failOnSaveOf = NULL;
    $this->cancel($planID, new Answers());
    $this->assertSame('Cancelled', $this->getPlan($planID)['contribution_status_id:name'], 'It can be run again');
  }

  /**
   * Otherwise a save of the plan later in the same request would keep whatever
   * status it is given.
   */
  public function testStatusIsWorkedOutAgainAfterwards() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->failOnSaveOf = 'Activity';
    try {
      $this->cancel($planID, new Answers());
    }
    catch (CancellationException $e) {
      $this->failOnSaveOf = NULL;
    }

    $this->assertFalse(Processor::isCancelling($planID));
  }

  public function testNoEmailIsSent() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    Civi::settings()->set('mailing_backend', ['outBound_option' => CRM_Mailing_Config::OUTBOUND_OPTION_REDIRECT_TO_DB]);
    $mailsBefore = CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_mailing_spool');

    $this->cancel($planID, new Answers());

    $this->assertSame($mailsBefore, CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_mailing_spool'));
  }

  /**
   * @dataProvider provideKindsOfRecurringContribution
   */
  public function testAutoRenewIsTurnedOff(string $kind) {
    $contactID = $this->createContact();
    $type = $this->createMembershipType();
    $keptPlanID = NULL;
    if ($kind === 'plan') {
      $recurID = $this->createPlan($contactID, [$type]);
    }
    elseif ($kind === 'previous period') {
      [$recurID, $keptPlanID] = $this->createRenewedPlan($contactID, $type);
    }
    else {
      $recurID = $this->createRecurringContribution($contactID);
    }
    if ($kind === 'with a membership') {
      $membershipID = $this->getMembershipIDsOnPlan($this->createPlan($contactID, [$type]))[0];
      CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$recurID} WHERE id = {$membershipID}");
    }
    CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution_recur SET auto_renew = 1');
    CRM_Core_DAO::executeQuery('UPDATE membershipextras_subscription_line SET auto_renew = 1');

    $this->cancel($recurID, new Answers());

    $this->assertFalse($this->getPlan($recurID)['auto_renew']);
    $this->assertNotContains('1', array_column($this->getLines($recurID), 'auto_renew'));
    if ($keptPlanID) {
      $this->assertTrue($this->getPlan($keptPlanID)['auto_renew'], 'The current plan goes on');
      $this->assertContains('1', array_column($this->getLines($keptPlanID), 'auto_renew'));
    }
  }

  public function provideKindsOfRecurringContribution(): array {
    return [
      'plan' => ['plan'],
      'previous period' => ['previous period'],
      'with a membership' => ['with a membership'],
      'donation' => ['donation'],
    ];
  }

  public function testCancelledAnnualPlanIsNotRenewed() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()], [
      'frequency' => 'Yearly',
      'start_date' => date('Y-m-d', strtotime('-1 year')),
      'end_date' => date('Y-m-d', strtotime('-1 day')),
    ]);
    $job = new CRM_MembershipExtras_Job_OfflineAutoRenewal_SingleInstalmentPlan();
    $this->assertContains($planID, $this->getPlansDueForRenewal($job));

    $this->cancel($planID, new Answers(Answers::REASON_PAY_ANOTHER_WAY));

    $this->assertNotContains($planID, $this->getPlansDueForRenewal($job));
  }

  public function testCancelledPlanIsNotRenewed() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()], ['start_date' => date('Y-m-01', strtotime('-13 months'))]);
    $job = new CRM_MembershipExtras_Job_OfflineAutoRenewal_MultipleInstalmentPlan();
    $this->assertContains($planID, $this->getPlansDueForRenewal($job));

    $this->cancel($planID, new Answers(Answers::REASON_PAY_ANOTHER_WAY));

    $this->assertNotContains($planID, $this->getPlansDueForRenewal($job));
  }

  public function testCancelledPaymentSchemePlanIsNotRenewed() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()], ['start_date' => date('Y-m-01', strtotime('-13 months'))]);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_value_payment_plan_extra_attributes SET payment_scheme_id = 1 WHERE entity_id = {$planID}");
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET next_sched_contribution_date = CURDATE() WHERE id = {$planID}");
    $job = new CRM_MembershipExtras_Job_OfflineAutoRenewal_PaymentSchemePlan();
    $this->assertContains($planID, $this->getPlansDueForRenewal($job));

    $this->cancel($planID, new Answers(Answers::REASON_PAY_ANOTHER_WAY));

    $this->assertNotContains($planID, $this->getPlansDueForRenewal($job));
  }

  /**
   * Gets the plans that a renewal job would renew, without running the job. Its
   * queue locks tables, which commits the data of the test.
   *
   * @return int[]
   */
  private function getPlansDueForRenewal(CRM_MembershipExtras_Job_OfflineAutoRenewal_PaymentPlan $job): array {
    $method = new ReflectionMethod($job, 'getRecurringContributions');
    $method->setAccessible(TRUE);

    return array_map('intval', array_column($method->invoke($job), 'contribution_recur_id'));
  }

  private function cancel(int $recurID, Answers $answers): void {
    $classification = Classifier::classify($recurID);
    (new Processor($classification, new Mandate($classification), $answers))->process();
  }

  private function getPlan(int $recurID): array {
    return \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name', 'cancel_date', 'cancel_reason', 'auto_renew', 'end_date')
      ->addWhere('id', '=', $recurID)
      ->execute()
      ->single();
  }

  private function getMembership(int $membershipID): array {
    return \Civi\Api4\Membership::get(FALSE)
      ->addSelect('id', 'status_id:name', 'is_override', 'status_override_end_date', 'join_date', 'start_date', 'end_date', 'contribution_recur_id')
      ->addWhere('id', '=', $membershipID)
      ->execute()
      ->single();
  }

  private function setMembershipStatus(int $membershipID, string $status): void {
    $statusID = CRM_Core_PseudoConstant::getKey('CRM_Member_BAO_Membership', 'status_id', $status);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET status_id = {$statusID} WHERE id = {$membershipID}");
  }

  private function getLines(int $recurID): array {
    return CRM_Core_DAO::executeQuery("SELECT * FROM membershipextras_subscription_line WHERE contribution_recur_id = {$recurID} ORDER BY id")->fetchAll();
  }

  /**
   * @return int[]
   *   Keyed by status.
   */
  private function countContributions(int $recurID): array {
    $contributions = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('contribution_recur_id', '=', $recurID)
      ->execute()
      ->column('contribution_status_id:name');

    return array_count_values($contributions);
  }

  private function getActivity(int $recurID): array {
    $activity = \Civi\Api4\Activity::get(FALSE)
      ->addSelect('subject', 'details', 'status_id:name', 'target_contact_id')
      ->addWhere('activity_type_id:name', '=', 'cancel_payment_plan')
      ->addWhere('source_record_id', '=', $recurID)
      ->execute()
      ->single();
    $activity['target_contact_id'] = array_map('intval', $activity['target_contact_id']);

    return $activity;
  }

}
