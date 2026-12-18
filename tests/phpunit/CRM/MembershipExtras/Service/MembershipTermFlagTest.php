<?php

use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;

/**
 * @group headless
 */
class CRM_MembershipExtras_Service_MembershipTermFlagTest extends CRM_MembershipExtras_Hook_Pre_MembershipPaymentTestHelper {

  public function testCreateStoresFlag(): void {
    $membership = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$membership]);

    $this->assertTrue(MembershipTermFlag::createForContribution($contributionID, $membership['id'], MembershipTermFlag::SOURCE_WEBFORM));

    $flag = $this->getFlags($membership['id'])[0];
    $this->assertEquals('civicrm_contribution', $flag['entity_table']);
    $this->assertEquals($contributionID, $flag['entity_id']);
    $this->assertEquals($membership['id'], $flag['membership_id']);
    $this->assertEquals('webform', $flag['source']);
    $this->assertFalse($flag['is_rejoin']);
    $this->assertNull($flag['applied_date']);
    $this->assertNull($flag['applied_contribution_id']);
    $this->assertNotEmpty($flag['created_date']);
  }

  /**
   * A form can be saved twice. A used flag must not come back to life.
   */
  public function testCreateTwiceKeepsFirstFlag(): void {
    $membership = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$membership]);
    MembershipTermFlag::createForContribution($contributionID, $membership['id'], MembershipTermFlag::SOURCE_WEBFORM);
    MembershipTermFlag::markAsUsed($this->getFlags($membership['id'])[0]['id'], $contributionID);
    $used = $this->getFlags($membership['id']);

    $this->assertFalse(MembershipTermFlag::createForContribution($contributionID, $membership['id'], MembershipTermFlag::SOURCE_RENEW_FORM));

    $this->assertEquals($used, $this->getFlags($membership['id']));
  }

  public function testNoFlagForPendingMembership(): void {
    $membership = $this->createMembership('+1 year -1 day', ['status_id' => 'Pending', 'skipStatusCal' => 1]);
    $contributionID = $this->createUnpaidContribution([$membership]);

    $this->assertFalse(MembershipTermFlag::createForContribution($contributionID, $membership['id'], MembershipTermFlag::SOURCE_WEBFORM));
    $this->assertCount(0, $this->getFlags($membership['id']));
  }

  /**
   * A member who re-joins with a plan has the new term at once. Sending the
   * form again, because they left the payment page, isn't a second renewal.
   */
  public function testNoFlagWhenWebformIsSentAgainBeforeFirstPayment(): void {
    [$firstPlan, $membership] = $this->createPlanThatGaveTerm();
    $secondPlan = $this->createPaymentPlan('today', [$membership['membership_type_id']]);
    $contributionID = $this->createUnpaidContribution([$membership]);

    $log = $this->getCiviLogOf(function () use ($secondPlan, $contributionID, $membership) {
      $this->assertFalse(MembershipTermFlag::createForPaymentPlan($secondPlan['id'], $membership['id'], MembershipTermFlag::SOURCE_WEBFORM));
      $this->assertFalse(MembershipTermFlag::createForContribution($contributionID, $membership['id'], MembershipTermFlag::SOURCE_WEBFORM));
    });

    $this->assertStringContainsString("its current term comes from payment plan {$firstPlan['id']}", $log);
    $this->pay($contributionID);
    $this->assertDatesNotMoved($membership);
  }

  /**
   * A card declined on the webform stops it before it adds the plan's payment
   * plan attributes. Paying with another card straight after is still the same
   * term, not a renewal.
   */
  public function testNoFlagWhenWebformIsSentAgainAfterDeclinedCard(): void {
    [$firstPlan, $membership] = $this->createPlanThatGaveTerm();
    CRM_Core_DAO::executeQuery('DELETE FROM civicrm_value_payment_plan_extra_attributes WHERE entity_id = %1', [1 => [$firstPlan['id'], 'Integer']]);
    $secondPlan = $this->createPaymentPlan('today', [$membership['membership_type_id']], ['contactId' => $membership['contact_id']]);
    $this->assertEquals([$membership['id']], $secondPlan['membership_ids']);

    $this->assertFalse(MembershipTermFlag::createForPaymentPlan($secondPlan['id'], $membership['id'], MembershipTermFlag::SOURCE_WEBFORM));
    $this->pay($secondPlan['contribution_ids'][0]);
    $this->assertDatesNotMoved($membership);
  }

  /**
   * @dataProvider getPlansThatDoNotBlockRenewal
   */
  public function testFlagWhenWebformRenewalIsForNewTerm(string $change): void {
    [$firstPlan, $membership] = $this->createPlanThatGaveTerm();
    $id = $firstPlan['id'];
    $statusID = fn($name) => CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $name);
    if ($change === 'paid') {
      $this->pay($firstPlan['contribution_ids'][0]);
    }
    elseif ($change === 'flagged') {
      MembershipTermFlag::createForPaymentPlan($id, $membership['id'], MembershipTermFlag::SOURCE_RENEW_FORM);
    }
    elseif ($change === 'instalment flagged') {
      MembershipTermFlag::createForContribution($firstPlan['contribution_ids'][0], $membership['id'], MembershipTermFlag::SOURCE_CONTRIBUTION_PAGE);
    }
    else {
      CRM_Core_DAO::executeQuery([
        'cancelled' => "UPDATE civicrm_contribution_recur SET contribution_status_id = {$statusID('Cancelled')} WHERE id = $id",
        'renewal job' => "UPDATE civicrm_contribution SET source = 'Offline Autorenewal: 2026-12-01 02:00:00' WHERE contribution_recur_id = $id",
        'months ago' => "UPDATE civicrm_contribution_recur cr JOIN civicrm_membership m ON m.id = {$membership['id']} SET cr.create_date = NOW() - INTERVAL 10 MONTH, m.end_date = CURDATE() + INTERVAL 2 MONTH WHERE cr.id = $id",
        'term not given' => "UPDATE civicrm_membership SET end_date = CURDATE() + INTERVAL 20 DAY WHERE id = {$membership['id']}",
      ][$change]);
    }
    $secondPlan = $this->createPaymentPlan('today', [$membership['membership_type_id']]);

    $this->assertTrue(MembershipTermFlag::createForPaymentPlan($secondPlan['id'], $membership['id'], MembershipTermFlag::SOURCE_WEBFORM));
  }

  public function getPlansThatDoNotBlockRenewal(): array {
    return [
      'an instalment of the first plan is paid' => ['paid'],
      'the first plan is also waiting with a flag' => ['flagged'],
      'the first instalment of the first plan is waiting with a flag' => ['instalment flagged'],
      'the first plan is cancelled' => ['cancelled'],
      'the renewal job made the first plan' => ['renewal job'],
      'most of the term is over' => ['months ago'],
      'the first plan did not give a term' => ['term not given'],
    ];
  }

  private function createPlanThatGaveTerm(): array {
    $plan = $this->createPaymentPlan('today', [$this->createMembershipType()['id']]);

    return [$plan, $this->getMembership($plan['membership_ids'][0])];
  }

  public function testFlagOfCancelledMembershipIsRejoin(): void {
    foreach (['Cancelled', 'Deceased'] as $status) {
      $membership = $this->createMembership('+1 month', ['status_id' => $status, 'is_override' => 1]);
      $contributionID = $this->createUnpaidContribution([$membership]);

      MembershipTermFlag::createForContribution($contributionID, $membership['id'], MembershipTermFlag::SOURCE_WEBFORM);

      $this->assertTrue(\Civi\Api4\MembershipTermFlag::get(FALSE)
        ->addWhere('membership_id', '=', $membership['id'])
        ->execute()
        ->single()['is_rejoin'], $status);
    }
  }

  /**
   * One membership can have a flag on the contribution and on its plan. A
   * payment adds one term, so it uses the closest one.
   */
  public function testFlagOnContributionComesBeforeFlagOnPlan(): void {
    $plan = $this->createPaymentPlan('-1 year +20 days', [$this->createMembershipType()['id']]);
    $membershipID = $plan['membership_ids'][0];
    MembershipTermFlag::createForPaymentPlan($plan['id'], $membershipID, MembershipTermFlag::SOURCE_WEBFORM);
    MembershipTermFlag::createForContribution($plan['contribution_ids'][0], $membershipID, MembershipTermFlag::SOURCE_WEBFORM);
    [$onPlan, $onContribution] = $this->getFlags($membershipID);

    $this->assertEquals(
      [$membershipID => $onContribution['id']],
      MembershipTermFlag::lockUnusedFlags($plan['contribution_ids'][0], $plan['id'], [$membershipID])
    );
    $this->assertEquals(
      [$membershipID => $onPlan['id']],
      MembershipTermFlag::lockUnusedFlags($plan['contribution_ids'][1], $plan['id'], [$membershipID])
    );
    $this->assertEquals([], MembershipTermFlag::lockUnusedFlags($plan['contribution_ids'][1], NULL, [$membershipID]));
  }

  public function testFlagsAreDeletedWithWhatTheyBelongTo(): void {
    $plan = $this->createPaymentPlan('-1 year +20 days', [$this->createMembershipType()['id']]);
    $membership = $this->createMembership('+1 month');
    $other = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$membership]);
    $otherContributionID = $this->createUnpaidContribution([$other]);
    MembershipTermFlag::createForPaymentPlan($plan['id'], $plan['membership_ids'][0], MembershipTermFlag::SOURCE_WEBFORM);
    MembershipTermFlag::createForContribution($contributionID, $membership['id'], MembershipTermFlag::SOURCE_WEBFORM);
    MembershipTermFlag::createForContribution($otherContributionID, $other['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $membershipIDs = [$plan['membership_ids'][0], $membership['id'], $other['id']];
    $this->assertCount(3, $this->getFlags(...$membershipIDs));

    civicrm_api3('Contribution', 'delete', ['id' => $contributionID]);
    $this->assertCount(2, $this->getFlags(...$membershipIDs), 'Deleted with the contribution');

    civicrm_api3('Membership', 'delete', ['id' => $other['id']]);
    $this->assertCount(1, $this->getFlags(...$membershipIDs), 'Deleted with the membership');

    foreach ($plan['contribution_ids'] as $instalmentID) {
      civicrm_api3('Contribution', 'delete', ['id' => $instalmentID]);
    }
    \Civi\Api4\ContributionRecur::delete(FALSE)->addWhere('id', '=', $plan['id'])->execute();
    $this->assertCount(0, $this->getFlags(...$membershipIDs), 'Deleted with the plan');
  }

  private function getFlags(int ...$membershipIDs): array {
    return (array) \Civi\Api4\MembershipTermFlag::get(FALSE)
      ->addWhere('membership_id', 'IN', $membershipIDs)
      ->addOrderBy('id')
      ->execute();
  }

}
