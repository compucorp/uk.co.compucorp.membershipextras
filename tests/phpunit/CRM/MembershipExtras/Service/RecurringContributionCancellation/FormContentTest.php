<?php

use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier as Classifier;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_FormContent as FormContent;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate as Mandate;

/**
 * The messages on the cancel form, from the grid in the spec (RCC-002.1).
 *
 * @group headless
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_FormContentTest extends BaseHeadlessTest implements \Civi\Test\HookInterface {

  use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationTestTrait;

  /**
   * What the extension of the payment processor says about the mandate.
   *
   * @var array
   */
  private $usage = [];

  /**
   * What it says for one recurring contribution, keyed by its ID.
   *
   * @var array[]
   */
  private $usageOf = [];

  public function hook_membershipextras_recurContributionMandateUsage($recurContribution, &$usage) {
    $usage = ($this->usageOf[$recurContribution['id']] ?? $this->usage) + $usage;
  }

  public function testGoCardlessMandateThatNothingElseUses(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->useMandate('gocardless', [$planID]);

    $content = $this->getContent($planID);

    $this->assertSame(FormContent::WARNING, $content->getOpeningMessage()['type']);
    $this->assertSame('Cancelling this payment plan sets it to Cancelled and cancels the Direct Debit mandate with GoCardless. This cannot be undone: a cancelled payment plan cannot be reopened, and the mandate cannot be reinstated from here.', $content->getOpeningMessage()['text']);
    $this->assertSame([], $content->getNotices());
  }

  public function testGoCardlessMandateThatADonationAlsoUses(): void {
    $contactID = $this->createContact();
    $planID = $this->createPlan($contactID, [$this->createMembershipType()]);
    $donationID = $this->createRecurringContribution($contactID);
    $this->useMandate('gocardless', [$planID, $donationID]);

    $content = $this->getContent($planID);

    $this->assertSame('Cancelling this payment plan sets it to Cancelled. The Direct Debit mandate stays active with GoCardless. This cannot be undone: a cancelled payment plan cannot be reopened.', $content->getOpeningMessage()['text']);
    $this->assertSame([[
      'type' => FormContent::INFO,
      'lead' => 'Mandate kept:',
      'text' => "Jane Smith also gives a monthly donation (#{$donationID}) on this mandate, so the mandate stays active and the donation keeps collecting.",
    ],
    ], $content->getNotices());
  }

  public function testDonationWithASubscriptionOnASharedMandate(): void {
    $contactID = $this->createContact();
    $planID = $this->createPlan($contactID, [$this->createMembershipType()]);
    $donationID = $this->createRecurringContribution($contactID);
    $this->useMandate('gocardless', [$planID, $donationID]);
    $this->usage['has_subscription'] = TRUE;

    $content = $this->getContent($donationID);

    $this->assertSame('Cancelling this recurring contribution sets it to Cancelled and stops its GoCardless subscription. The Direct Debit mandate stays active. This cannot be undone: a cancelled recurring contribution cannot be reopened.', $content->getOpeningMessage()['text']);
    $this->assertSame("Jane Smith also pays payment plan #{$planID} on this mandate, so the mandate stays active and that plan keeps collecting.", $content->getNotices()[0]['text']);
  }

  /**
   * An older donation can have a subscription and no stored mandate.
   */
  public function testDonationWithASubscriptionAndNoStoredMandate(): void {
    $donationID = $this->createRecurringContribution($this->createContact());
    $this->usage = ['provider' => 'gocardless', 'has_mandate' => FALSE, 'has_subscription' => TRUE];

    $content = $this->getContent($donationID);

    $this->assertSame('Cancelling this recurring contribution sets it to Cancelled and stops its GoCardless subscription. This cannot be undone: a cancelled recurring contribution cannot be reopened.', $content->getOpeningMessage()['text']);
    $this->assertContains('GoCardless subscription cancelled', $this->getConfirmLines($content));
  }

  public function testManualDirectDebitMandateThatNothingElseUses(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->useMandate('manual_direct_debit', [$planID]);

    $this->assertSame('Cancelling this payment plan sets it to Cancelled. Its instalments will no longer appear in the Direct Debit batch screen. The mandate is set to 0C, so that it goes to the bank in the next cancellations batch. Any instalment already added to a batch will still be collected. This cannot be undone: a cancelled payment plan cannot be reopened.', $this->getContent($planID)->getOpeningMessage()['text']);
  }

  public function testManualDirectDebitMandateThatAnotherPlanUses(): void {
    $contactID = $this->createContact();
    $planID = $this->createPlan($contactID, [$this->createMembershipType()]);
    $otherPlanID = $this->createPlan($contactID, [$this->createMembershipType('Silver Member')]);
    $this->useMandate('manual_direct_debit', [$planID, $otherPlanID]);

    $content = $this->getContent($planID);

    $this->assertSame('Cancelling this payment plan sets it to Cancelled. Its instalments will no longer appear in the Direct Debit batch screen. The mandate stays active. Any instalment already added to a batch will still be collected. This cannot be undone: a cancelled payment plan cannot be reopened.', $content->getOpeningMessage()['text']);
    $this->assertSame("Jane Smith also pays payment plan #{$otherPlanID} on this mandate, so the mandate stays active and that plan keeps collecting.", $content->getNotices()[0]['text']);
  }

  public function testNoMandate(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $message = $this->getContent($planID)->getOpeningMessage()['text'];

    $this->assertSame('Cancelling this payment plan sets it to Cancelled. Nothing is sent to a payment provider. This cannot be undone: a cancelled payment plan cannot be reopened.', $message);
    $this->assertStringNotContainsString('mandate', $message);
  }

  public function testDonationSaysRecurringContribution(): void {
    $donationID = $this->createRecurringContribution($this->createContact());

    $this->assertSame('Cancelling this recurring contribution sets it to Cancelled. Nothing is sent to a payment provider. This cannot be undone: a cancelled recurring contribution cannot be reopened.', $this->getContent($donationID)->getOpeningMessage()['text']);
  }

  /**
   * @dataProvider provideOldPeriodBanners
   */
  public function testOldPeriodBanner(?string $provider, string $expected): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    if ($provider) {
      $this->useMandate($provider, [$oldPlanID, $newPlanID]);
    }

    $content = $this->getContent($oldPlanID);

    $this->assertSame(['type' => FormContent::INFO, 'lead' => NULL, 'text' => str_replace('{new}', $newPlanID, $expected)], $content->getOpeningMessage());
    $this->assertSame([], $content->getNotices(), 'A previous plan never changes the mandate');
  }

  public function provideOldPeriodBanners(): array {
    $start = 'This is a previous period of the plan. The memberships are now paid through plan #{new}, which is not affected. Only this period is cancelled';

    return [
      'GoCardless' => ['gocardless', $start . ', and GoCardless is not contacted. This cannot be undone.'],
      'Manual Direct Debit' => ['manual_direct_debit', $start . ', and the mandate is not changed. This cannot be undone.'],
      'Offline' => [NULL, $start . '. This cannot be undone.'],
    ];
  }

  public function testEarlierPeriodStillOpen(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->keepPending($oldPlanID, 1);

    $this->assertSame([[
      'type' => FormContent::WARNING,
      'lead' => 'Earlier period still open:',
      'text' => "plan #{$oldPlanID} has one unpaid instalment. It will be cancelled too.",
    ],
    ], $this->getContent($newPlanID)->getNotices());
  }

  public function testEarlierPeriodWithSeveralUnpaidInstalments(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->keepPending($oldPlanID, 3);

    $this->assertSame("plan #{$oldPlanID} has 3 unpaid instalments. It will be cancelled too.", $this->getContent($newPlanID)->getNotices()[0]['text']);
  }

  public function testNoEarlierPeriodOpen(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->setPlanStatus($oldPlanID, 'Completed');

    $this->assertSame([], $this->getContent($newPlanID)->getNotices());
  }

  public function testInstalmentsAlreadySubmitted(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->useMandate('gocardless', [$planID]);
    $this->usage['submitted'] = [$planID => $this->getPendingIDs($planID, 2)];
    $dates = $this->setDueDates($planID, ['2026-12-01', '2027-01-01']);

    $notice = $this->getContent($planID)->getNotices()[0];

    $this->assertSame('Already submitted:', $notice['lead']);
    $amount = CRM_Utils_Money::format(10);
    $this->assertSame("2 instalments have been sent to GoCardless and may still be collected ({$amount} due {$dates[0]}, {$amount} due {$dates[1]}).", $notice['text']);
  }

  public function testOldPeriodWithAnInstalmentAlreadySubmitted(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->useMandate('gocardless', [$oldPlanID, $newPlanID]);
    $this->usage['submitted'] = [$oldPlanID => $this->getPendingIDs($oldPlanID, 1)];
    $dates = $this->setDueDates($oldPlanID, ['2026-11-01']);
    $amount = CRM_Utils_Money::format(10);

    $this->assertSame([[
      'type' => FormContent::WARNING,
      'lead' => 'Already submitted:',
      'text' => "one instalment ({$amount}, due {$dates[0]}) has been sent to GoCardless and may still be collected.",
    ],
    ], $this->getContent($oldPlanID)->getNotices());
  }

  public function testEarlierPeriodWithAnInstalmentAlreadySubmitted(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->useMandate('gocardless', [$oldPlanID, $newPlanID]);
    $this->usage['submitted'] = [$oldPlanID => $this->getPendingIDs($oldPlanID, 1)];

    $notices = $this->getContent($newPlanID)->getNotices();

    $this->assertSame(['Earlier period still open:', "Already submitted on plan #{$oldPlanID}:"], array_column($notices, 'lead'));
  }

  /**
   * The member paid by GoCardless before, and by cheque since the plan was
   * renewed.
   */
  public function testEarlierPeriodOfAnotherProcessorWithAnInstalmentAlreadySubmitted(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->usageOf[$oldPlanID] = [
      'provider' => 'gocardless',
      'has_mandate' => TRUE,
      'used_by' => [$oldPlanID],
      'submitted' => [$oldPlanID => $this->getPendingIDs($oldPlanID, 1)],
    ];

    $notices = $this->getContent($newPlanID)->getNotices();

    $this->assertSame(['Earlier period still open:', "Already submitted on plan #{$oldPlanID}:"], array_column($notices, 'lead'));
    $this->assertStringContainsString('has been sent to GoCardless and may still be collected', $notices[1]['text']);
  }

  /**
   * GoCardless is only contacted for the latest period.
   */
  public function testEarlierPeriodWithASubscription(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->usageOf[$oldPlanID] = ['provider' => 'gocardless', 'has_mandate' => TRUE, 'has_subscription' => TRUE, 'used_by' => [$oldPlanID]];

    $content = $this->getContent($newPlanID);

    $this->assertSame([
      'type' => FormContent::WARNING,
      'lead' => "Subscription of plan #{$oldPlanID} not stopped:",
      'text' => 'GoCardless goes on collecting it. Cancel the subscription in GoCardless too.',
    ], $content->getNotices()[1]);
    $this->assertContains("GoCardless not contacted for plan #{$oldPlanID}, its subscription stays active", $this->getConfirmLines($content));
  }

  public function testManualDirectDebitHasNoSubmittedNotice(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->useMandate('manual_direct_debit', [$planID]);
    $this->usage['submitted'] = [$planID => $this->getPendingIDs($planID, 1)];

    $this->assertSame([], $this->getContent($planID)->getNotices());
  }

  public function testMembershipRows(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $graceID = $this->getStatusID('CRM_Member_BAO_Membership', 'status_id', 'Grace');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET start_date = '2026-01-01', end_date = '2026-12-31', status_id = {$graceID} WHERE id = {$membershipID}");

    $rows = $this->getContent($planID)->getMemberships();

    $this->assertCount(1, $rows);
    $this->assertSame('Gold Member', $rows[0]['label']);
    $this->assertSame('Grace', $rows[0]['status']);
    $this->assertSame('2026-01-01', $rows[0]['start_date']);
    $this->assertSame(FormContent::formatDate('2026-01-01'), $rows[0]['start_date_display']);
    $this->assertSame('2026-12-31', $rows[0]['end_date']);
    $this->assertSame(FormContent::formatDate('2026-12-31'), $rows[0]['end_date_display']);
    $this->assertFalse($rows[0]['is_ended']);
  }

  public function testInheritedMembershipNamesItsContact(): void {
    [$planID, , $inheritedID] = $this->createPlanWithInheritedMembership();

    $rows = array_column($this->getContent($planID)->getMemberships(), 'label', 'id');

    $this->assertSame(['Corporate Member', 'Corporate Member (Tom Smith, inherited)'], array_values($rows));
    $this->assertArrayHasKey($inheritedID, $rows);
  }

  /**
   * @dataProvider provideEndedStatuses
   */
  public function testEndedMembershipIsNoted(string $status): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType('Associate Member'), $this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $statusID = $this->getStatusID('CRM_Member_BAO_Membership', 'status_id', $status);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET status_id = {$statusID} WHERE id = {$membershipID}");

    $content = $this->getContent($planID);

    $this->assertSame([TRUE, FALSE], array_column($content->getMemberships(), 'is_ended'));
    $this->assertSame(["The Associate Member membership is already {$status}. It will not be changed."], $content->getEndedMembershipNotices());
  }

  public function provideEndedStatuses(): array {
    return [['Cancelled'], ['Deceased']];
  }

  /**
   * The member's own membership has the same type, so the type is not enough.
   */
  public function testEndedInheritedMembershipIsNotedWithItsContact(): void {
    [$planID, , $inheritedID] = $this->createPlanWithInheritedMembership();
    $cancelledID = $this->getStatusID('CRM_Member_BAO_Membership', 'status_id', 'Cancelled');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET status_id = {$cancelledID} WHERE id = {$inheritedID}");

    $content = $this->getContent($planID);

    $this->assertSame(['The Corporate Member (Tom Smith, inherited) membership is already Cancelled. It will not be changed.'], $content->getEndedMembershipNotices());
    $this->assertContains('Corporate Member (Tom Smith, inherited) membership already Cancelled, will not be changed', $this->getConfirmLines($content));
  }

  public function testNoMembershipRowsForAnOldPeriod(): void {
    [$oldPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());

    $this->assertSame([], $this->getContent($oldPlanID)->getMemberships());
  }

  public function testNoMembershipRowsForADonation(): void {
    $this->assertSame([], $this->getContent($this->createRecurringContribution($this->createContact()))->getMemberships());
  }

  public function testPlanWithoutAMembershipOnItsLinesOnlyAsksAboutTheInstalments(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->removeLines($planID);

    $content = $this->getContent($planID);

    $this->assertSame([], $content->getMemberships());
    $this->assertNull($content->getReasonQuestion());
    $this->assertNull($content->getEndDateQuestion());
    $this->assertSame(12, $content->getInstalmentsQuestion()['count']);
    $this->assertSame([], preg_grep('/embership|Reason/', $this->getConfirmLines($content)));
  }

  public function testReasonQuestionForAPlan(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $question = $this->getContent($planID)->getReasonQuestion();

    $this->assertSame('Why do you want to cancel the plan?', $question['label']);
    $this->assertSame([
      'member_leaving' => 'Cancels the plan and sets the status of all linked memberships to Cancelled.',
      'pay_another_way' => 'Cancels the plan and detaches the memberships without changing their status, so that you can collect payment another way.',
    ], $question['help']);
  }

  public function testReasonQuestionForARecurringContributionWithAMembership(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $recurID = $this->createRecurringContribution($this->createContact());
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$recurID} WHERE id = {$this->getMembershipIDsOnPlan($planID)[0]}");

    $question = $this->getContent($recurID)->getReasonQuestion();

    $this->assertSame('Why do you want to cancel the recurring contribution?', $question['label']);
    $this->assertStringStartsWith('Cancels the recurring contribution and', $question['help']['member_leaving']);
  }

  public function testMessagesForARecurringContributionWithAMembership(): void {
    $contactID = $this->createContact();
    $planID = $this->createPlan($contactID, [$this->createMembershipType()]);
    $recurID = $this->createRecurringContribution($contactID);
    $this->createContribution($contactID, $recurID);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$recurID} WHERE id = {$this->getMembershipIDsOnPlan($planID)[0]}");

    $content = $this->getContent($recurID);

    $this->assertSame('Cancelling this recurring contribution sets it to Cancelled. Nothing is sent to a payment provider. This cannot be undone: a cancelled recurring contribution cannot be reopened.', $content->getOpeningMessage()['text']);
    $this->assertNull($content->getInstalmentsQuestion());
    $this->assertNotNull($content->getEndDateQuestion());
  }

  public function testNoReasonQuestionForADonation(): void {
    $this->assertNull($this->getContent($this->createRecurringContribution($this->createContact()))->getReasonQuestion());
  }

  public function testEndDateQuestionForSeveralMemberships(): void {
    CRM_Utils_Time::setTime('2026-12-21 10:00:00');
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType('Associate Member'), $this->createMembershipType()]);

    $question = $this->getContent($planID)->getEndDateQuestion();
    CRM_Utils_Time::resetTime();

    $this->assertSame('When should the memberships end?', $question['label']);
    $this->assertSame([
      'keep' => 'Keep the current end dates',
      'today' => 'Today (' . FormContent::formatDate('2026-12-21') . ')',
      'date' => 'On another date',
    ], $question['options']);
    $this->assertSame('Each membership keeps the end date shown above.', $question['help']['keep']);
    $this->assertSame('This date is in the future. The memberships are still set to Cancelled today.', $question['hints']['future']);
    $this->assertSame('2026-12-21', $question['today']);
  }

  public function testEndDateQuestionForOneMembership(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $question = $this->getContent($planID)->getEndDateQuestion();

    $this->assertSame('When should the membership end?', $question['label']);
    $this->assertSame('Keep the current end date', $question['options']['keep']);
    $this->assertSame('Sets the end date of the membership to today.', $question['help']['today']);
    $this->assertSame('This date is in the future. The membership is still set to Cancelled today.', $question['hints']['future']);
  }

  public function testEndDateQuestionCountsOnlyMembershipsNotEnded(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType('Associate Member'), $this->createMembershipType()]);
    $cancelledID = $this->getStatusID('CRM_Member_BAO_Membership', 'status_id', 'Cancelled');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET status_id = {$cancelledID} WHERE id = {$this->getMembershipIDsOnPlan($planID)[0]}");

    $this->assertSame('When should the membership end?', $this->getContent($planID)->getEndDateQuestion()['label']);
  }

  public function testNoEndDateQuestionWhenEveryMembershipHasEnded(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $cancelledID = $this->getStatusID('CRM_Member_BAO_Membership', 'status_id', 'Cancelled');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET status_id = {$cancelledID} WHERE id = {$this->getMembershipIDsOnPlan($planID)[0]}");

    $this->assertNull($this->getContent($planID)->getEndDateQuestion());
  }

  public function testNoEndDateQuestionForADonation(): void {
    $this->assertNull($this->getContent($this->createRecurringContribution($this->createContact()))->getEndDateQuestion());
  }

  public function testEndDateBeforeAStartDateIsRefused(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET start_date = '2026-06-01' WHERE id = {$membershipID}");
    $content = $this->getContent($planID);

    $this->assertSame('The end date cannot be before the start date of Gold Member (' . FormContent::formatDate('2026-06-01') . ').', $content->checkEndDate('2026-05-31'));
    $this->assertNull($content->checkEndDate('2026-06-01'));
  }

  public function testEndedMembershipDoesNotLimitTheEndDate(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $cancelledID = $this->getStatusID('CRM_Member_BAO_Membership', 'status_id', 'Cancelled');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET start_date = '2026-06-01', status_id = {$cancelledID} WHERE id = {$membershipID}");

    $this->assertNull($this->getContent($planID)->checkEndDate('2026-05-31'));
  }

  public function testInstalmentsQuestionCountsThisPlanAndTheEarlierOne(): void {
    CRM_Utils_Time::setTime('2026-12-21 10:00:00');
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->keepPending($oldPlanID, 1);
    $this->keepPending($newPlanID, 3);
    $this->setDueDates($oldPlanID, ['2026-12-01']);
    $this->setDueDates($newPlanID, ['2027-01-01', '2027-02-01', '2027-03-01']);

    $question = $this->getContent($newPlanID)->getInstalmentsQuestion();
    CRM_Utils_Time::resetTime();

    $this->assertSame('What would you like to do with the unpaid instalments?', $question['label']);
    $this->assertSame(sprintf('3 on this plan (%s) and 1 on plan #%d (%s). 1 was due before today.', CRM_Utils_Money::format(30), $oldPlanID, CRM_Utils_Money::format(10)), $question['count_line']);
    $this->assertSame(['cancel' => 'Cancel them', 'leave' => 'Leave them open'], $question['options']);
    $this->assertSame('I will chase payment or cancel them myself.', $question['help']['leave']);
    $this->assertNull($question['leave_note']);
    $this->assertSame(4, $question['count']);
  }

  public function testInstalmentsQuestionCountsSeveralDueInstalments(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->keepPending($planID, 2);
    $this->setDueDates($planID, ['2026-01-01', '2026-02-01']);

    $this->assertStringEndsWith('2 were due before today.', $this->getContent($planID)->getInstalmentsQuestion()['count_line']);
  }

  public function testInstalmentWithoutADueDateIsNotCountedAsDue(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->keepPending($planID, 1);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET receive_date = NULL WHERE id = {$this->getPendingIDs($planID, 1)[0]}");

    $this->assertSame(sprintf('1 on this plan (%s).', CRM_Utils_Money::format(10)), $this->getContent($planID)->getInstalmentsQuestion()['count_line']);
  }

  public function testInstalmentsQuestionForOneInstalment(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->keepPending($planID, 1);
    $this->setDueDates($planID, ['2099-01-01']);

    $question = $this->getContent($planID)->getInstalmentsQuestion();

    $this->assertSame('What would you like to do with the unpaid instalment?', $question['label']);
    $this->assertSame(sprintf('1 on this plan (%s).', CRM_Utils_Money::format(10)), $question['count_line']);
    $this->assertSame(['cancel' => 'Cancel it', 'leave' => 'Leave it open'], $question['options']);
  }

  public function testNoInstalmentsQuestionWithoutPendingInstalments(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->keepPending($planID, 0);

    $this->assertNull($this->getContent($planID)->getInstalmentsQuestion());
  }

  public function testNoInstalmentsQuestionForADonation(): void {
    $donationID = $this->createRecurringContribution($this->createContact());
    $this->createContribution($this->createContact(), $donationID, 'Pending');

    $this->assertNull($this->getContent($donationID)->getInstalmentsQuestion());
  }

  /**
   * @dataProvider provideLeaveNotes
   */
  public function testLeaveNoteOnAnOldPeriod(string $provider, int $unpaid, string $expected): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->keepPending($oldPlanID, $unpaid);
    $this->useMandate($provider, [$oldPlanID, $newPlanID]);

    $this->assertSame($expected, $this->getContent($oldPlanID)->getInstalmentsQuestion()['leave_note']);
  }

  public function provideLeaveNotes(): array {
    return [
      'GoCardless' => ['gocardless', 2, 'These instalments stay Pending, but GoCardless will no longer collect them, apart from any already submitted.'],
      'GoCardless, one instalment' => ['gocardless', 1, 'This instalment stays Pending, but GoCardless will no longer collect it, unless it was already submitted.'],
      'Manual Direct Debit' => ['manual_direct_debit', 2, 'These instalments stay Pending, but you can no longer add them to a Direct Debit batch. Instalments already in a batch need to be removed manually.'],
      'Manual Direct Debit, one instalment' => ['manual_direct_debit', 1, 'This instalment stays Pending, but you can no longer add it to a Direct Debit batch. If it is already in a batch, it needs to be removed manually.'],
    ];
  }

  public function testNoLeaveNoteOnAnOfflineOldPeriod(): void {
    [$oldPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());

    $this->assertNull($this->getContent($oldPlanID)->getInstalmentsQuestion()['leave_note']);
  }

  /**
   * GoCardless is not contacted for an old period, so its subscription goes on
   * collecting.
   */
  public function testOldPeriodWithASubscription(): void {
    [$oldPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->usage = ['provider' => 'gocardless', 'has_subscription' => TRUE];

    $content = $this->getContent($oldPlanID);

    $this->assertStringContainsString('GoCardless is not contacted', $content->getOpeningMessage()['text']);
    $this->assertNull($content->getInstalmentsQuestion()['leave_note']);
    $this->assertContains('GoCardless not contacted, its subscription stays active', $this->getConfirmLines($content));
    $this->assertSame([], preg_grep('/no longer collected|subscription cancelled/', array_column($content->getConfirmLines(), 'text')));
  }

  public function testPartiallyPaidAndFailedInstalmentsAreNoted(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    [$first, $second] = $this->getPendingIDs($planID, 2);
    $this->setContributionStatus($first, 'Partially paid');
    $this->setContributionStatus($second, 'Failed');

    $content = $this->getContent($planID);
    $this->assertSame('One Partially paid instalment and one Failed instalment will not be changed. They stay for you to deal with.', $content->getNotChangedNotice());
    $this->assertSame([], $content->getNotices(), 'It is shown under the instalments question, not at the top');
  }

  public function testSeveralFailedContributionsOfADonationAreNoted(): void {
    $contactID = $this->createContact();
    $donationID = $this->createRecurringContribution($contactID);
    $this->createContribution($contactID, $donationID, 'Failed');
    $this->createContribution($contactID, $donationID, 'Failed');

    $this->assertSame('2 Failed contributions will not be changed. They stay for you to deal with.', $this->getContent($donationID)->getNotChangedNotice());
  }

  public function testNothingIsNotedWhenEverythingUnpaidIsPending(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $this->assertNull($this->getContent($planID)->getNotChangedNotice());
  }

  public function testConfirmLinesForTheDefaultAnswers(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->keepPending($oldPlanID, 1);
    $this->keepPending($newPlanID, 2);

    $this->assertSame([
      "Plan #{$newPlanID} set to Cancelled, auto-renew off",
      'Nothing sent to a payment provider',
      "Earlier plan #{$oldPlanID} set to Cancelled, auto-renew off",
      'Membership set to Cancelled',
      'Membership end date unchanged',
      '3 unpaid instalments cancelled (' . CRM_Utils_Money::format(30) . ')',
      'Reason recorded: The member is leaving',
      'Activity recorded on Jane Smith',
    ], $this->getConfirmLines($this->getContent($newPlanID)));
  }

  public function testConfirmLinesWhenTheInstalmentsAreLeftOpen(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->keepPending($planID, 2);

    $lines = $this->getConfirmLines($this->getContent($planID), ['instalments' => 'leave']);

    $this->assertContains('2 unpaid instalments left open (' . CRM_Utils_Money::format(20) . ')', $lines);
    $this->assertNotContains('2 unpaid instalments cancelled (' . CRM_Utils_Money::format(20) . ')', $lines);
  }

  public function testConfirmLinesForAnOldPeriodOnGoCardless(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->keepPending($oldPlanID, 1);
    $this->useMandate('gocardless', [$oldPlanID, $newPlanID]);

    $this->assertSame([
      "Plan #{$oldPlanID} set to Cancelled, auto-renew off",
      'GoCardless not contacted, mandate stays active',
      "Plan #{$newPlanID} and the memberships unchanged",
      '1 unpaid instalment left open (' . CRM_Utils_Money::format(10) . '), no longer collected by GoCardless',
      'Activity recorded on Jane Smith',
    ], $this->getConfirmLines($this->getContent($oldPlanID), ['instalments' => 'leave']));
  }

  public function testConfirmLinesForAnOldPeriodOnManualDirectDebit(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->keepPending($oldPlanID, 2);
    $this->useMandate('manual_direct_debit', [$oldPlanID, $newPlanID]);

    $lines = $this->getConfirmLines($this->getContent($oldPlanID), ['instalments' => 'leave']);

    $this->assertContains('Mandate not changed', $lines);
    $this->assertContains('2 unpaid instalments left open (' . CRM_Utils_Money::format(20) . '), can no longer be added to a Direct Debit batch', $lines);
  }

  /**
   * @dataProvider provideMandateLines
   */
  public function testConfirmLineForTheMandate(string $provider, bool $isShared, bool $hasSubscription, string $expected): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $donationID = $this->createRecurringContribution($this->createContact());
    $this->useMandate($provider, $isShared ? [$planID, $donationID] : [$planID]);
    $this->usage['has_subscription'] = $hasSubscription;

    $this->assertSame(str_replace('{other}', $donationID, $expected), $this->getConfirmLines($this->getContent($planID))[1]);
  }

  public function provideMandateLines(): array {
    return [
      'GoCardless' => ['gocardless', FALSE, FALSE, 'GoCardless mandate cancelled'],
      'GoCardless, with a subscription' => ['gocardless', FALSE, TRUE, 'GoCardless mandate cancelled'],
      'GoCardless, shared' => ['gocardless', TRUE, FALSE, 'GoCardless mandate left active, still used by donation #{other}'],
      'GoCardless, shared, with a subscription' => ['gocardless', TRUE, TRUE, 'GoCardless subscription cancelled. Mandate left active, still used by donation #{other}'],
      'Manual Direct Debit' => ['manual_direct_debit', FALSE, FALSE, 'Mandate set to 0C, ready for the next cancellations batch'],
      'Manual Direct Debit, shared' => ['manual_direct_debit', TRUE, FALSE, 'Mandate left active, still used by donation #{other}'],
    ];
  }

  public function testConfirmLinesForARecurringContributionWithAMembership(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $recurID = $this->createRecurringContribution($this->createContact());
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$recurID} WHERE id = {$this->getMembershipIDsOnPlan($planID)[0]}");

    $lines = $this->getConfirmLines($this->getContent($recurID), ['reason' => 'pay_another_way']);

    $this->assertSame("Recurring contribution #{$recurID} set to Cancelled, auto-renew off", $lines[0]);
    $this->assertContains('Membership detached from the recurring contribution, status and dates unchanged', $lines);
  }

  public function testConfirmLinesNameEveryContactOfThePlan(): void {
    [$planID] = $this->createPlanWithInheritedMembership();

    $lines = $this->getConfirmLines($this->getContent($planID));

    $this->assertContains('2 memberships (1 on another contact) set to Cancelled', $lines);
    $this->assertContains('Activity recorded on Acme and Tom Smith', $lines);
  }

  public function testConfirmLinesWhenPayingAnotherWay(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $lines = $this->getConfirmLines($this->getContent($planID), ['reason' => 'pay_another_way']);

    $this->assertContains('Membership detached from the plan, status and dates unchanged', $lines);
    $this->assertContains('Reason recorded: The member will pay another way', $lines);
    $this->assertNotContains('Membership end date unchanged', $lines);
  }

  public function testConfirmLinesForEndDates(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType('Associate Member'), $this->createMembershipType()]);
    $content = $this->getContent($planID);
    $marker = FormContent::DATE_MARKER;

    $this->assertContains('Membership end dates unchanged', $this->getConfirmLines($content));
    $this->assertContains('End date: no date chosen yet', $this->getConfirmLines($content, ['end' => 'empty']));
    $this->assertContains('End date: the date chosen is before a membership start date', $this->getConfirmLines($content, ['end' => 'too_early']));
    $this->assertContains('No end dates changed', $this->getConfirmLines($content, ['end' => 'none']));
    $this->assertContains("End date of 1 membership set to {$marker}. 1 already ended, end date kept", $this->getConfirmLines($content, ['end' => 'changed', 'changed' => 1]));
    $this->assertContains("End date of 2 memberships set to {$marker}", $this->getConfirmLines($content, ['end' => 'changed', 'changed' => 2]));
  }

  public function testConfirmLinesForAnEndedMembership(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType('Associate Member'), $this->createMembershipType()]);
    $cancelledID = $this->getStatusID('CRM_Member_BAO_Membership', 'status_id', 'Cancelled');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET status_id = {$cancelledID} WHERE id = {$this->getMembershipIDsOnPlan($planID)[0]}");

    $lines = $this->getConfirmLines($this->getContent($planID));

    $this->assertContains('Membership set to Cancelled', $lines);
    $this->assertContains('Associate Member membership already Cancelled, will not be changed', $lines);
  }

  public function testConfirmLinesForADonation(): void {
    $contactID = $this->createContact();
    $donationID = $this->createRecurringContribution($contactID);
    $this->createContribution($contactID, $donationID, 'Pending');
    $this->createContribution($contactID, $donationID, 'Failed');

    $this->assertSame([
      "Recurring contribution #{$donationID} set to Cancelled",
      'Nothing sent to a payment provider',
      'Pending contributions cancelled',
      '1 Failed contribution not changed',
      'Activity recorded on Jane Smith',
    ], $this->getConfirmLines($this->getContent($donationID)));
  }

  public function testConfirmLinesWithoutUnpaidInstalments(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    [$first, $second] = $this->getPendingIDs($planID, 2);
    $this->keepPending($planID, 2);
    $this->setContributionStatus($first, 'Partially paid');
    $this->setContributionStatus($second, 'Failed');

    $lines = $this->getConfirmLines($this->getContent($planID));

    $this->assertContains('No unpaid instalments', $lines);
    $this->assertContains('1 Partially paid and 1 Failed instalment not changed', $lines);
  }

  /**
   * Gets the lines that the list shows for some answers.
   *
   * @return string[]
   */
  private function getConfirmLines(FormContent $content, array $answers = []): array {
    $state = $answers + FormContent::DEFAULT_STATE;
    $lines = array_filter($content->getConfirmLines(), fn($line) => FormContent::appliesTo($line['when'], $state));
    if (empty($answers)) {
      $this->assertSame(array_column($lines, 'text'), array_column(array_filter($content->getConfirmLines(), fn($line) => $line['is_default']), 'text'));
    }

    return array_values(array_column($lines, 'text'));
  }

  private function useMandate(string $provider, array $usedBy): void {
    $this->usage = ['provider' => $provider, 'has_mandate' => TRUE, 'used_by' => $usedBy];
  }

  private function getContent(int $recurID): FormContent {
    $classification = Classifier::classify($recurID);

    return new FormContent($classification, new Mandate($classification));
  }

  /**
   * @return int[]
   */
  private function getPendingIDs(int $recurID, int $limit): array {
    return array_slice($this->getContributionIDs($recurID, 'Pending'), 0, $limit);
  }

  /**
   * @return int[]
   */
  private function getContributionIDs(int $recurID, string $status): array {
    return array_map('intval', (array) \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('id')
      ->addWhere('contribution_recur_id', '=', $recurID)
      ->addWhere('contribution_status_id:name', '=', $status)
      ->addOrderBy('id')
      ->execute()
      ->column('id'));
  }

  /**
   * Leaves the first few instalments Pending, and marks the rest paid.
   */
  private function keepPending(int $recurID, int $count): void {
    foreach (array_slice($this->getContributionIDs($recurID, 'Pending'), $count) as $id) {
      $this->setContributionStatus($id, 'Completed');
    }
  }

  private function setContributionStatus(int $contributionID, string $status): void {
    $statusID = $this->getStatusID('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $status);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET contribution_status_id = {$statusID} WHERE id = {$contributionID}");
  }

  /**
   * Gives the first instalments these due dates.
   *
   * @return string[]
   *   The dates as the form shows them.
   */
  private function setDueDates(int $recurID, array $dates): array {
    foreach ($this->getPendingIDs($recurID, count($dates)) as $i => $id) {
      CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET receive_date = '{$dates[$i]}' WHERE id = {$id}");
    }

    return array_map([FormContent::class, 'formatDate'], $dates);
  }

}
