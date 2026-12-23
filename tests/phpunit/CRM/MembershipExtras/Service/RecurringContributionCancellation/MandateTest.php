<?php

use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationException as CancellationException;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier as Classifier;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate as Mandate;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Wording as Wording;

/**
 * @group headless
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_MandateTest extends BaseHeadlessTest implements \Civi\Test\HookInterface {

  use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationTestTrait;

  /**
   * What the extension of the payment processor answers.
   *
   * @var array
   */
  private $usage = [];

  /**
   * @var bool|null
   */
  private $isProcessed;

  /**
   * What the cancel hook was called with.
   *
   * @var array[]
   */
  private $cancelCalls = [];

  /**
   * What it answers for one recurring contribution, keyed by its ID.
   *
   * @var array[]
   */
  private $usageOf = [];

  public function hook_membershipextras_recurContributionMandateUsage($recurContribution, &$usage) {
    $usage = ($this->usageOf[$recurContribution['id']] ?? $this->usage) + $usage;
  }

  public function hook_membershipextras_preRecurContributionCancellation($recurContribution, $isPaymentPlan, &$isProcessed) {
    $this->cancelCalls[] = $recurContribution;
    if ($this->isProcessed !== NULL) {
      $isProcessed = $this->isProcessed;
    }
  }

  public function testWithoutAMandate() {
    $mandate = $this->getMandate($this->createPlan($this->createContact(), [$this->createMembershipType()]));

    $this->assertSame(Mandate::OUTCOME_NONE, $mandate->getOutcome());
    $mandate->cancel();
    $this->assertFalse($mandate->isStoppedByProvider());
  }

  public function testMandateThatNothingElseUsesIsCancelled() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->usage = ['has_mandate' => TRUE, 'used_by' => [$oldPlanID, $newPlanID]];
    $this->isProcessed = TRUE;

    $mandate = $this->getMandate($newPlanID);
    $mandate->cancel();

    $this->assertSame(Mandate::OUTCOME_CANCELLED, $mandate->getOutcome(), 'An earlier period that is cancelled too does not count');
    $this->assertFalse($this->cancelCalls[0]['is_mandate_shared']);
    $this->assertSame([$oldPlanID], $this->cancelCalls[0]['also_cancelling']);
  }

  /**
   * @dataProvider provideStatusesOfTheOtherUser
   */
  public function testSharedMandate(?string $status, bool $isShared) {
    $contactID = $this->createContact();
    $planID = $this->createPlan($contactID, [$this->createMembershipType()]);
    $donationID = $this->createRecurringContribution($contactID);
    $this->setPlanStatus($donationID, $status);
    $this->usage = ['has_mandate' => TRUE, 'used_by' => [$planID, $donationID]];
    $this->isProcessed = TRUE;

    $mandate = $this->getMandate($planID);
    $mandate->cancel();

    $this->assertSame($isShared ? Mandate::OUTCOME_KEPT : Mandate::OUTCOME_CANCELLED, $mandate->getOutcome());
    $this->assertSame($isShared ? [$donationID] : [], $mandate->getSharedWith());
    $this->assertSame($isShared, $this->cancelCalls[0]['is_mandate_shared']);
  }

  public function provideStatusesOfTheOtherUser(): array {
    return [
      'In Progress' => ['In Progress', TRUE],
      'Pending' => ['Pending', TRUE],
      'no status' => [NULL, TRUE],
      'Cancelled' => ['Cancelled', FALSE],
      'Completed' => ['Completed', FALSE],
      'Failed' => ['Failed', FALSE],
    ];
  }

  public function testProviderIsNotContactedForAnOldPeriod() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->usage = ['has_mandate' => TRUE, 'used_by' => [$oldPlanID, $newPlanID]];

    $mandate = $this->getMandate($oldPlanID);
    $mandate->cancel();

    $this->assertSame(Mandate::OUTCOME_NOT_TOUCHED, $mandate->getOutcome());
    $this->assertSame([], $this->cancelCalls);
  }

  /**
   * GoCardless is not contacted for an old period, so its subscription goes on.
   */
  public function testSubscriptionOfAnOldPeriodIsNotCancelled() {
    [$oldPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->usage = ['provider' => 'gocardless', 'has_subscription' => TRUE];

    $mandate = $this->getMandate($oldPlanID);
    $mandate->cancel();

    $this->assertSame([], $this->cancelCalls);
    $this->assertSame(Mandate::OUTCOME_NOT_TOUCHED, $mandate->getOutcome());
    $this->assertSame('GoCardless not contacted, its subscription stays active', Wording::describeMandate($mandate));
  }

  /**
   * Only the extension of the latest period is asked to stop collecting.
   *
   * @dataProvider provideMandatesOfTheLatestPeriod
   */
  public function testEarlierPeriodThatIsStillCollected(bool $isSameMandate, bool $isShared, bool $isStillCollected) {
    $contactID = $this->createContact();
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($contactID, $this->createMembershipType());
    $usedBy = array_merge([$newPlanID], $isSameMandate ? [$oldPlanID] : [], $isShared ? [$this->createRecurringContribution($contactID)] : []);
    $this->usage = ['provider' => 'gocardless', 'has_mandate' => TRUE, 'used_by' => $usedBy];
    $this->usageOf[$oldPlanID] = ['provider' => 'gocardless', 'has_mandate' => TRUE, 'has_subscription' => TRUE, 'used_by' => $isSameMandate ? $usedBy : [$oldPlanID]];

    $mandate = $this->getMandate($newPlanID);

    $this->assertSame($isStillCollected ? [$oldPlanID] : [], $mandate->getEarlierPlanIDsStillCollected());
    $this->assertSame(
      $isStillCollected ? ["GoCardless not contacted for plan #{$oldPlanID}, its subscription stays active"] : [],
      Wording::describeEarlierSubscriptions($mandate)
    );
  }

  public function provideMandatesOfTheLatestPeriod(): array {
    return [
      'the same mandate, cancelled' => [TRUE, FALSE, FALSE],
      'the same mandate, kept' => [TRUE, TRUE, TRUE],
      'another mandate' => [FALSE, FALSE, TRUE],
    ];
  }

  /**
   * The member paid by GoCardless before, and pays another way since the plan
   * was renewed.
   */
  public function testSubmittedInstalmentsOfAnEarlierPeriodWithAnotherProcessor() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->usageOf[$oldPlanID] = ['provider' => 'gocardless', 'has_mandate' => TRUE, 'used_by' => [$oldPlanID], 'submitted' => [$oldPlanID => [11, 12]]];

    $mandate = $this->getMandate($newPlanID);

    $this->assertSame([$oldPlanID => [11, 12]], $mandate->getSubmittedContributionIDs());
    $this->assertSame(Mandate::OUTCOME_NONE, $mandate->getOutcome(), 'The mandate of the earlier period is not one of this plan');
    $this->assertNull($mandate->getProvider());
  }

  public function testNoProcessorNeedsNoAnswer() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET payment_processor_id = NULL WHERE id = {$planID}");

    $this->getMandate($planID)->cancel();

    $this->assertCount(1, $this->cancelCalls);
  }

  /**
   * For example an older version of its extension, which would cancel the
   * mandate even when something else still uses it.
   */
  public function testPaymentProviderThatDoesNotSayWhatUsesTheMandateIsNotAsked() {
    $planID = $this->createPlanWithPaymentProvider();
    $this->isProcessed = TRUE;
    $mandate = $this->getMandate($planID);

    $this->assertFalse($mandate->canBeCancelled());
    try {
      $mandate->cancel();
      $this->fail('It should not be cancelled');
    }
    catch (CancellationException $e) {
      $this->assertFalse($e->isStoppedByProvider());
    }
    $this->assertSame([], $this->cancelCalls);
  }

  public function testPaymentProviderThatDoesNotAnswerIsAFailure() {
    $planID = $this->createPlanWithPaymentProvider();
    $this->usage = ['provider' => 'gocardless'];

    $this->expectException(CancellationException::class);
    $this->getMandate($planID)->cancel();
  }

  public function testPaymentProviderThatRefusesIsAFailure() {
    $planID = $this->createPlanWithPaymentProvider();
    $this->usage = ['provider' => 'gocardless'];
    $this->isProcessed = FALSE;

    $this->expectException(CancellationException::class);
    $this->getMandate($planID)->cancel();
  }

  public function testKnowsWhenTheProviderStoppedCollecting() {
    $planID = $this->createPlanWithPaymentProvider();
    $this->usage = ['provider' => 'gocardless', 'has_mandate' => TRUE, 'used_by' => [$planID]];
    $this->isProcessed = TRUE;

    $mandate = $this->getMandate($planID);
    $this->assertFalse($mandate->isStoppedByProvider());
    $mandate->cancel();
    $this->assertTrue($mandate->isStoppedByProvider());
  }

  /**
   * Otherwise a later failure would tell staff that the provider has stopped
   * collecting.
   *
   * @dataProvider provideWhatThereIsToStop
   */
  public function testProviderHasOnlyStoppedWhatThereWas(array $usage, bool $isShared, bool $isStopped) {
    $planID = $this->createPlanWithPaymentProvider();
    $donationID = $this->createRecurringContribution($this->createContact());
    $this->usage = $usage + ['provider' => 'gocardless', 'used_by' => $isShared ? [$planID, $donationID] : [$planID]];
    $this->isProcessed = TRUE;

    $mandate = $this->getMandate($planID);
    $mandate->cancel();

    $this->assertSame($isStopped, $mandate->isStoppedByProvider());
  }

  public function provideWhatThereIsToStop(): array {
    return [
      'no mandate' => [['has_mandate' => FALSE], FALSE, FALSE],
      'subscription without a stored mandate' => [['has_mandate' => FALSE, 'has_subscription' => TRUE], FALSE, TRUE],
      'mandate that is kept' => [['has_mandate' => TRUE], TRUE, FALSE],
      'subscription on a mandate that is kept' => [['has_mandate' => TRUE, 'has_subscription' => TRUE], TRUE, TRUE],
    ];
  }

  private function createPlanWithPaymentProvider(): int {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET payment_processor_id = {$this->createPaymentProvider()} WHERE id = {$planID}");

    return $planID;
  }

  private function getMandate(int $recurID): Mandate {
    return new Mandate(Classifier::classify($recurID));
  }

}
