<?php

use CRM_MembershipExtras_Helper_LatestPaymentPlan as LatestPaymentPlan;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification as Classification;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier as Classifier;

/**
 * @group headless
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_ClassifierTest extends BaseHeadlessTest {

  use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationTestTrait;

  public function testLatestPeriodOfAPlan() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $classification = Classifier::classify($planID);

    $this->assertSame(Classification::PLAN_LATEST, $classification->getType());
    $this->assertSame($this->getMembershipIDsOnPlan($planID), $classification->getMembershipIDs());
    $this->assertSame([], $classification->getEarlierOpenPlanIDs());
  }

  public function testOldPeriodOfAPlan() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());

    $classification = Classifier::classify($oldPlanID);

    $this->assertSame(Classification::PLAN_OLD, $classification->getType());
    $this->assertSame($newPlanID, $classification->getCurrentPlanID());
    $this->assertFalse($classification->hasMemberships());
    $this->assertSame([$oldPlanID], $classification->getRecurIDsToCancel());
  }

  public function testOldPeriodWhenTheNewerPlanIsCancelled() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->setPlanStatus($newPlanID, 'Cancelled');

    $this->assertSame(Classification::PLAN_OLD, Classifier::classify($oldPlanID)->getType());
  }

  public function testPlanMarkedOldThatNothingReplacedIsTheLatest() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    LatestPaymentPlan::set($planID, FALSE);

    $this->assertSame(Classification::PLAN_LATEST, Classifier::classify($planID)->getType());
  }

  public function testNewerPlanWithOnlyRemovedLinesDoesNotCount() {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->removeLines($newPlanID);

    $this->assertSame(Classification::PLAN_LATEST, Classifier::classify($oldPlanID)->getType());
  }

  public function testEarlierPeriodsThatAreStillOpen() {
    $contactID = $this->createContact();
    $type = $this->createMembershipType();
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($contactID, $type);

    $this->assertSame([$oldPlanID], Classifier::classify($newPlanID)->getEarlierOpenPlanIDs());
    $this->assertSame([$newPlanID, $oldPlanID], Classifier::classify($newPlanID)->getRecurIDsToCancel());

    $this->setPlanStatus($oldPlanID, NULL);
    $this->assertSame([$oldPlanID], Classifier::classify($newPlanID)->getEarlierOpenPlanIDs(), 'A plan without a status is still open');

    foreach (['Cancelled', 'Completed', 'Failed'] as $status) {
      $this->setPlanStatus($oldPlanID, $status);
      $this->assertSame([], Classifier::classify($newPlanID)->getEarlierOpenPlanIDs(), "A {$status} plan is not open");
    }
  }

  public function testRemovedLineIsNotListed() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->removeLines($planID);

    $this->assertSame([], Classifier::classify($planID)->getMembershipIDs());
  }

  /**
   * An annual plan keeps the lines of its previous years.
   */
  public function testMembershipThatDidNotRenewIsNotListed() {
    [$planID, $renewedID, $endedID] = $this->createRenewedAnnualPlan($this->createContact(), $this->createMembershipType(), $this->createMembershipType('Student Member'));

    $this->assertSame([$renewedID, $renewedID, $endedID], $this->getMembershipIDsOnPlan($planID), 'The job added one line');
    $this->assertSame([$renewedID], Classifier::classify($planID)->getMembershipIDs());
  }

  /**
   * An annual plan can be renewed before its period ends. It still pays for all
   * of that period.
   */
  public function testMembershipThatDidNotRenewIsListedUntilItsPeriodEnds() {
    $contactID = $this->createContact();
    $studentType = $this->createMembershipType('Student Member');
    [$planID, $renewedID, $endingID] = $this->createRenewedAnnualPlan($contactID, $this->createMembershipType(), $studentType, '+10 days');
    $this->assertSame([$renewedID, $endingID], Classifier::classify($planID)->getMembershipIDs());

    $newPlanID = $this->createPlan($contactID, [$studentType]);
    $this->assertSame([$endingID], $this->getMembershipIDsOnPlan($newPlanID));
    LatestPaymentPlan::set($planID, FALSE);
    $this->assertSame(Classification::PLAN_LATEST, Classifier::classify($planID)->getType());
    $this->assertSame([$renewedID], Classifier::classify($planID)->getMembershipIDs(), 'The newer plan pays for it now');
    $this->assertSame([], Classifier::classify($newPlanID)->getEarlierOpenPlanIDs());
  }

  /**
   * Cancelling with an end date of today ends the lines of a period that has not
   * started yet.
   */
  public function testLinesThatEndBeforeTheyStartStillCount() {
    [$planID, $renewedID, $endingID] = $this->createRenewedAnnualPlan($this->createContact(), $this->createMembershipType(), $this->createMembershipType('Student Member'), '+10 days');
    CRM_Core_DAO::executeQuery("UPDATE membershipextras_subscription_line SET end_date = CURDATE() WHERE contribution_recur_id = {$planID} AND end_date IS NULL");
    $lines = CRM_Core_DAO::executeQuery(
      "SELECT li.entity_id FROM membershipextras_subscription_line sl JOIN civicrm_line_item li ON li.id = sl.line_item_id
        WHERE sl.contribution_recur_id = {$planID} AND " . CRM_MembershipExtras_BAO_ContributionRecurLineItem::getLatestPeriodCondition('sl')
    )->fetchAll();

    $this->assertEquals([['entity_id' => $renewedID]], $lines);
    $this->assertSame([$renewedID, $endingID], Classifier::classify($planID)->getMembershipIDs());
  }

  /**
   * A line can be without a start date, as the column allows it.
   */
  public function testEndedLineWithoutAStartDateDoesNotCount() {
    [$planID, $renewedID, $endedID] = $this->createRenewedAnnualPlan($this->createContact(), $this->createMembershipType(), $this->createMembershipType('Student Member'));
    CRM_Core_DAO::executeQuery("UPDATE membershipextras_subscription_line SET start_date = NULL WHERE contribution_recur_id = {$planID} AND end_date IS NOT NULL");

    $this->assertContains($endedID, $this->getMembershipIDsOnPlan($planID));
    $this->assertSame([$renewedID], Classifier::classify($planID)->getMembershipIDs());
  }

  /**
   * The membership that didn't renew is paid for by a new plan now. The two
   * plans have nothing to do with each other.
   */
  public function testAnnualPlanThatNoLongerPaysForTheMembershipIsNotAnEarlierPeriod() {
    $contactID = $this->createContact();
    $studentType = $this->createMembershipType('Student Member');
    [$annualPlanID, $renewedID, $endedID] = $this->createRenewedAnnualPlan($contactID, $this->createMembershipType(), $studentType);
    $newPlanID = $this->createPlan($contactID, [$studentType]);
    $this->assertSame([$endedID], $this->getMembershipIDsOnPlan($newPlanID));
    LatestPaymentPlan::set($annualPlanID, FALSE);

    $this->assertSame([], Classifier::classify($newPlanID)->getEarlierOpenPlanIDs());
    $this->assertSame(Classification::PLAN_LATEST, Classifier::classify($annualPlanID)->getType());
    $this->assertSame([$renewedID], Classifier::classify($annualPlanID)->getMembershipIDs());
  }

  /**
   * Cancelling a plan ends its lines too, so the end date alone says nothing.
   */
  public function testLinesOfACancelledPlanStillCount() {
    [$planID, $renewedID] = $this->createRenewedAnnualPlan($this->createContact(), $this->createMembershipType(), $this->createMembershipType('Student Member'));
    CRM_Core_DAO::executeQuery("UPDATE membershipextras_subscription_line SET end_date = CURDATE() + INTERVAL 1 YEAR WHERE contribution_recur_id = {$planID} AND end_date IS NULL");
    $this->setPlanStatus($planID, 'Cancelled');

    $this->assertSame([$renewedID], Classifier::classify($planID)->getMembershipIDs());
  }

  public function testInheritedMembershipIsListed() {
    [$planID, $membershipID, $inheritedID] = $this->createPlanWithInheritedMembership();

    $this->assertSame([$membershipID, $inheritedID], Classifier::classify($planID)->getMembershipIDs());
  }

  public function testInheritedMembershipsAreListedAtEveryLevel() {
    [$planID, $membershipID, $inheritedID] = $this->createPlanWithInheritedMembership();
    $secondLevelID = $this->createMembershipInheritedFrom($inheritedID, $this->createContact('Amy'));
    $this->assertSame([$membershipID, $inheritedID, $secondLevelID], Classifier::classify($planID)->getMembershipIDs());

    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET owner_membership_id = {$secondLevelID} WHERE id = {$membershipID}");
    $this->assertSame([$membershipID, $inheritedID, $secondLevelID], Classifier::classify($planID)->getMembershipIDs(), 'Memberships that own each other');
  }

  public function testRecurringContributionWithAMembership() {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $recurID = $this->createRecurringContribution($this->createContact());
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$recurID} WHERE id = {$membershipID}");

    $classification = Classifier::classify($recurID);

    $this->assertSame(Classification::WITH_MEMBERSHIP, $classification->getType());
    $this->assertSame([$membershipID], $classification->getMembershipIDs());
  }

  public function testTestMembershipsAreFoundToo() {
    [$planID, $membershipID, $inheritedID] = $this->createPlanWithInheritedMembership();
    $recurID = $this->createRecurringContribution($this->createContact());
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET is_test = 1 WHERE id IN ({$membershipID}, {$inheritedID})");
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$recurID} WHERE id = {$membershipID}");

    $this->assertSame([$membershipID, $inheritedID], Classifier::classify($planID)->getMembershipIDs());
    $this->assertSame([$membershipID, $inheritedID], Classifier::classify($recurID)->getMembershipIDs());
  }

  public function testDonation() {
    $classification = Classifier::classify($this->createRecurringContribution($this->createContact()));

    $this->assertSame(Classification::OTHER, $classification->getType());
    $this->assertFalse($classification->hasMemberships());
    $this->assertFalse($classification->isPaymentPlan());
  }

}
