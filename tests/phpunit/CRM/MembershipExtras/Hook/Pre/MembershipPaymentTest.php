<?php

use CRM_MembershipExtras_Hook_Config_OrderCompletion as OrderCompletion;
use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;

/**
 * What a completed payment does to a membership.
 *
 * The payments are made through the real APIs, so core's own order completion
 * runs too.
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_Pre_MembershipPaymentTest extends CRM_MembershipExtras_Hook_Pre_MembershipPaymentTestHelper {

  /**
   * A new member on a payment plan has the whole year from the start.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testInstalmentsOfNewPaymentPlanDoNotMoveEndDate(string $route): void {
    $plan = $this->createPaymentPlan('-10 days', [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    $renewalActivities = $this->countRenewalActivities($before['id']);

    foreach ([0, 1, 2] as $instalment) {
      $this->pay($plan['contribution_ids'][$instalment], $route);
      $this->assertDatesNotMoved($before, "After instalment $instalment:");
    }

    $this->assertEquals('New', $this->getMembership($before['id'])['status_id:name']);
    $this->assertEquals($renewalActivities, $this->countRenewalActivities($before['id']), 'No renewal activity');
    $this->assertEquals('Completed', $this->getContribution($plan['contribution_ids'][2])['contribution_status']);
  }

  /**
   * The last instalment of a plan is often paid when the membership ends soon
   * or is in Grace. The status has to follow the dates it has.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testStatusFollowsDatesWhenEndDateDoesNotMove(string $route): void {
    $plan = $this->createPaymentPlan('-1 year -5 days', [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    $this->assertLessThan(date('Y-m-d'), $before['end_date']);

    $this->pay($plan['contribution_ids'][11], $route);

    $this->assertDatesNotMoved($before);
    $this->assertEquals('Grace', $this->getMembership($before['id'])['status_id:name']);
  }

  /**
   * Core writes the membership log from the values that are saved, so they must
   * not be empty.
   */
  public function testMembershipLogKeepsDatesWhenEndDateDoesNotMove(): void {
    $plan = $this->createPaymentPlan('-10 days', [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);

    $this->pay($plan['contribution_ids'][0]);

    $log = \Civi\Api4\MembershipLog::get(FALSE)
      ->addWhere('membership_id', '=', $before['id'])
      ->addOrderBy('id', 'DESC')
      ->execute()
      ->first();
    $this->assertEquals($before['start_date'], $log['start_date']);
    $this->assertEquals($before['end_date'], $log['end_date']);
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testPaymentPlanWithFlagGetsOneTermFromFirstPaymentOnly(string $route): void {
    $plan = $this->createPaymentPlan('-1 year +20 days', [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    MembershipTermFlag::createForPaymentPlan($plan['id'], $before['id'], MembershipTermFlag::SOURCE_WEBFORM);

    // The first instalment failed, so the second one is paid first.
    $this->pay($plan['contribution_ids'][1], $route);

    $this->assertOneTermAdded($before);
    $this->assertFlagUsedBy($plan['contribution_ids'][1]);
    $this->assertEquals('Current', $this->getMembership($before['id'])['status_id:name']);

    $this->pay($plan['contribution_ids'][0], $route);
    $this->pay($plan['contribution_ids'][2], $route);

    $this->assertOneTermAdded($before, 'Later instalments add nothing');
    $this->assertFlagUsedBy($plan['contribution_ids'][1]);
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testContributionWithFlagAddsOneTerm(string $route): void {
    foreach (['+1 month', '-5 days'] as $endDate) {
      $before = $this->createMembership($endDate);
      $contributionID = $this->createUnpaidContribution([$before]);
      MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);

      $this->pay($contributionID, $route);

      $this->assertOneTermAdded($before, "Membership that ends $endDate");
      $this->assertEquals($before['start_date'], $this->getMembership($before['id'])['start_date']);
      $this->assertFlagUsedBy($contributionID);
    }
  }

  /**
   * An old, finished plan used to block the renewal of a membership that is
   * still linked to it (CIVIPLMMSR-849).
   *
   * @dataProvider getPaymentRoutes
   */
  public function testContributionWithFlagAddsOneTermToMembershipLinkedToOldPaymentPlan(string $route): void {
    $plan = $this->createPaymentPlan('-1 year +20 days', [$this->createMembershipType()['id']], ['paymentPlanStatus' => 'Completed']);
    $before = $this->getMembership($plan['membership_ids'][0]);
    $this->assertEquals($plan['id'], $before['contribution_recur_id']);
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);

    $this->pay($contributionID, $route);

    $this->assertOneTermAdded($before);
  }

  /**
   * A membership that expired starts again on the day it is paid.
   */
  public function testContributionWithFlagRenewsExpiredMembershipFromPaymentDate(): void {
    $before = $this->createMembership('-4 months');
    $this->assertEquals('Expired', $before['status_id:name']);
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_RENEW_FORM);

    $this->pay($contributionID);

    $after = $this->getMembership($before['id']);
    $this->assertEquals(date('Y-m-d'), $after['start_date']);
    $this->assertEquals(date('Y-m-d', strtotime('+1 year -1 day')), $after['end_date']);
    $this->assertEquals($before['join_date'], $after['join_date']);
    $this->assertFlagUsedBy($contributionID);
  }

  /**
   * A flag adds a term as long as the membership type (DTASPRT-71).
   */
  public function testTermIsAsLongAsMembershipType(): void {
    $before = $this->createMembership('+1 month', [
      'membership_type_id' => $this->createMembershipType(['duration_interval' => 2])['id'],
    ]);
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);

    $this->pay($contributionID);

    $this->assertOneTermAdded($before, 'A two year type', '+2 years');
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testContributionAddedByHandDoesNotMoveEndDate(string $route): void {
    $before = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$before]);

    $this->pay($contributionID, $route);

    $this->assertDatesNotMoved($before);
    $this->assertEquals('Current', $this->getMembership($before['id'])['status_id:name']);
    $this->assertEquals('Completed', $this->getContribution($contributionID)['contribution_status']);
  }

  public function testPartPaymentAddsNothingUntilContributionIsFullyPaid(): void {
    $before = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_RENEW_FORM);

    $this->pay($contributionID, 'Payment.create', self::FEE / 2);

    $this->assertDatesNotMoved($before, 'Half paid:');
    $this->assertNull($this->getFlag($before['id'])['applied_date']);

    $this->pay($contributionID, 'Payment.create', self::FEE / 2);

    $this->assertOneTermAdded($before, 'Fully paid');
    $this->assertFlagUsedBy($contributionID);
  }

  public function testPaymentAfterRefundDoesNotAddSecondTerm(): void {
    $before = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $this->pay($contributionID);
    $this->assertOneTermAdded($before);

    $this->pay($contributionID, 'Payment.create', -self::FEE);
    $this->assertEquals('Refunded', $this->getContribution($contributionID)['contribution_status']);
    $this->pay($contributionID);

    $this->assertOneTermAdded($before, 'Still one term');
    $this->assertNotEmpty($this->getFlag($before['id'])['applied_date']);
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testFlagIsIgnoredWhenPaymentPlanIsCancelled(string $route): void {
    $plan = $this->createPaymentPlan('-1 year +20 days', [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    MembershipTermFlag::createForPaymentPlan($plan['id'], $before['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $this->setPaymentPlanStatus($plan['id'], 'Cancelled');

    $this->pay($plan['contribution_ids'][0], $route);

    $this->assertDatesNotMoved($before);
    $this->assertNull($this->getFlag($before['id'])['applied_date'], 'The flag stays unused');
  }

  /**
   * One form can renew one membership and create another.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testOnlyMembershipWithFlagGetsTerm(string $route): void {
    $renewed = $this->createMembership('+1 month');
    $created = $this->createMembership('+1 year -1 day', ['contact_id' => $renewed['contact_id']]);
    $contributionID = $this->createUnpaidContribution([$renewed, $created]);
    MembershipTermFlag::createForContribution($contributionID, $renewed['id'], MembershipTermFlag::SOURCE_WEBFORM);

    $this->pay($contributionID, $route);

    $this->assertOneTermAdded($renewed);
    $this->assertDatesNotMoved($created);
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testPendingMembershipIsActivatedWithItsOwnDates(string $route): void {
    $before = $this->createMembership('+1 year -11 days', ['status_id' => 'Pending', 'skipStatusCal' => 1]);
    $this->assertEquals('Pending', $before['status_id:name']);
    $contributionID = $this->createUnpaidContribution([$before]);

    $this->pay($contributionID, $route);

    $this->assertDatesNotMoved($before);
    $this->assertEquals('New', $this->getMembership($before['id'])['status_id:name']);
  }

  public function testPendingMembershipWithoutDatesGetsThemFromPayment(): void {
    $before = $this->createMembership('+1 year', ['status_id' => 'Pending', 'skipStatusCal' => 1]);
    CRM_Core_DAO::executeQuery('UPDATE civicrm_membership SET start_date = NULL, end_date = NULL WHERE id = ' . $before['id']);
    $contributionID = $this->createUnpaidContribution([$before]);

    $this->pay($contributionID);

    $after = $this->getMembership($before['id']);
    $this->assertEquals(date('Y-m-d'), $after['start_date']);
    $this->assertEquals(date('Y-m-d', strtotime('+1 year -1 day')), $after['end_date']);
    $this->assertEquals('Current', $after['status_id:name']);
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testStatusSetByHandStays(string $route): void {
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    $overrideEndDate = date('Y-m-d', strtotime('+3 months'));
    civicrm_api3('Membership', 'create', [
      'id' => $plan['membership_ids'][0],
      'status_id' => 'Grace',
      'is_override' => 2,
      'status_override_end_date' => $overrideEndDate,
    ]);
    $before = $this->getMembership($plan['membership_ids'][0]);

    $this->pay($plan['contribution_ids'][0], $route);

    $this->assertDatesNotMoved($before);
    $after = $this->getMembership($before['id']);
    $this->assertEquals('Grace', $after['status_id:name']);
    $this->assertEquals(2, $after['is_override']);
    $this->assertEquals($overrideEndDate, $after['status_override_end_date']);
  }

  /**
   * A Cancelled status never comes from the dates, so a payment must not work
   * out a new one from them, also when the override isn't set.
   */
  public function testCancelledStatusStaysWhenEndDateDoesNotMove(): void {
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    civicrm_api3('Membership', 'create', ['id' => $plan['membership_ids'][0], 'status_id' => 'Cancelled']);
    $before = $this->getMembership($plan['membership_ids'][0]);
    $this->assertEquals('Cancelled', $before['status_id:name']);
    $this->assertEmpty($before['is_override']);

    $this->pay($plan['contribution_ids'][0]);

    $this->assertDatesNotMoved($before);
    $this->assertEquals('Cancelled', $this->getMembership($before['id'])['status_id:name']);
  }

  /**
   * An inherited membership follows the one it comes from.
   */
  public function testInheritedMembershipFollowsOwner(): void {
    foreach ([TRUE, FALSE] as $hasFlag) {
      [$owner, $inherited] = $this->createInheritedMembership();
      $contributionID = $this->createUnpaidContribution([$owner]);
      if ($hasFlag) {
        MembershipTermFlag::createForContribution($contributionID, $owner['id'], MembershipTermFlag::SOURCE_WEBFORM);
      }

      $this->pay($contributionID);

      if ($hasFlag) {
        $this->assertOneTermAdded($owner);
        $this->assertOneTermAdded($inherited);
      }
      else {
        $this->assertDatesNotMoved($owner);
        $this->assertDatesNotMoved($inherited);
      }
      $this->assertEquals('Current', $this->getMembership($inherited['id'])['status_id:name']);
    }
  }

  /**
   * Switching the membership type in Manage Instalments ends the membership and
   * creates a new one that has its end date already.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testInstalmentAfterMembershipTypeSwitchDoesNotMoveEndDate(string $route): void {
    $newType = $this->createMembershipType(['minimum_fee' => 60]);
    $plan = $this->createPaymentPlan('-2 months -10 days', [$this->createMembershipType()['id']]);
    $lineItemID = (int) CRM_Core_DAO::singleValueQuery('SELECT line_item_id FROM membershipextras_subscription_line WHERE contribution_recur_id = ' . $plan['id']);
    $switchDate = date('Y-m-d', strtotime('-1 day'));
    (new CRM_MembershipExtras_Service_MembershipTypeSwitcher(
      $lineItemID,
      $newType['id'],
      $switchDate,
      CRM_MembershipExtras_Service_MembershipTypeSwitcher::PAYMENT_TYPE_UPDATE_PENDING_INSTALMENTS
    ))->switchType();
    $memberships = \Civi\Api4\Membership::get(FALSE)
      ->addWhere('contact_id', '=', $this->getMembership($plan['membership_ids'][0])['contact_id'])
      ->addOrderBy('id')
      ->execute();
    $this->assertCount(2, $memberships);
    $this->assertEquals($newType['id'], $memberships[1]['membership_type_id']);

    foreach ([3, 4] as $instalment) {
      $this->pay($plan['contribution_ids'][$instalment], $route);
      $this->assertDatesNotMoved($memberships[0], "Old membership, instalment $instalment:");
      $this->assertDatesNotMoved($memberships[1], "New membership, instalment $instalment:");
    }
  }

  /**
   * A renewal that isn't paid yet when the type is switched renews the new
   * membership. The old one has ended and must not come back.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testUnpaidRenewalFollowsMembershipTypeSwitch(string $route): void {
    $newType = $this->createMembershipType(['minimum_fee' => 60]);
    $plan = $this->createPaymentPlan('-10 days', [$this->createMembershipType()['id']]);
    $oldMembershipID = $plan['membership_ids'][0];
    civicrm_api3('Membership', 'create', [
      'id' => $oldMembershipID,
      'start_date' => date('Y-m-d', strtotime('-11 months')),
      'end_date' => date('Y-m-d', strtotime('+20 days')),
    ]);
    MembershipTermFlag::createForPaymentPlan($plan['id'], $oldMembershipID, MembershipTermFlag::SOURCE_WEBFORM);
    $lineItemID = (int) CRM_Core_DAO::singleValueQuery('SELECT line_item_id FROM membershipextras_subscription_line WHERE contribution_recur_id = ' . $plan['id']);

    (new CRM_MembershipExtras_Service_MembershipTypeSwitcher(
      $lineItemID,
      $newType['id'],
      date('Y-m-d', strtotime('-1 day')),
      CRM_MembershipExtras_Service_MembershipTypeSwitcher::PAYMENT_TYPE_UPDATE_PENDING_INSTALMENTS
    ))->switchType();

    $old = $this->getMembership($oldMembershipID);
    $new = \Civi\Api4\Membership::get(FALSE)
      ->addSelect('*', 'status_id:name')
      ->addWhere('contact_id', '=', $old['contact_id'])
      ->addWhere('membership_type_id', '=', $newType['id'])
      ->execute()
      ->single();
    // The first instalment was due before the switch, so it is still for the
    // old membership.
    $this->pay($plan['contribution_ids'][0], $route);
    $this->assertDatesNotMoved($old, 'Old membership, instalment 1:');
    $this->assertDatesNotMoved($new, 'New membership, instalment 1:');

    $this->pay($plan['contribution_ids'][1], $route);
    $this->assertOneTermAdded($new);
    $this->assertFlagUsedBy($plan['contribution_ids'][1]);

    $this->pay($plan['contribution_ids'][2], $route);
    $this->assertOneTermAdded($new, 'The next instalment adds nothing');
    $this->assertDatesNotMoved($old, 'Old membership, instalment 3:');
  }

  /**
   * GoCardless records many payments in one run. One payment's contribution
   * must not decide what the next one does.
   */
  public function testEachPaymentInOneRunIsDecidedByItself(): void {
    $plan = $this->createPaymentPlan('-10 days', [$this->createMembershipType()['id']]);
    $onPlan = $this->getMembership($plan['membership_ids'][0]);
    $renewed = $this->createMembership('+1 month');
    $renewalID = $this->createUnpaidContribution([$renewed]);
    MembershipTermFlag::createForContribution($renewalID, $renewed['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $byHand = $this->createMembership('+2 months');
    $byHandID = $this->createUnpaidContribution([$byHand]);

    $this->pay($plan['contribution_ids'][0]);
    $this->pay($renewalID);
    $this->pay($byHandID);
    $this->pay($plan['contribution_ids'][1], 'Contribution.completetransaction');

    $this->assertDatesNotMoved($onPlan);
    $this->assertOneTermAdded($renewed);
    $this->assertDatesNotMoved($byHand);
    $this->assertNull(OrderCompletion::getCompletingContributionID());
  }

  /**
   * Staff can still change the dates after a payment in the same request.
   */
  public function testMembershipEditAfterPaymentIsLeftAlone(): void {
    $plan = $this->createPaymentPlan('-10 days', [$this->createMembershipType()['id']]);
    $this->pay($plan['contribution_ids'][0]);
    $newEndDate = date('Y-m-d', strtotime('+3 years'));

    civicrm_api3('Membership', 'create', ['id' => $plan['membership_ids'][0], 'end_date' => $newEndDate]);

    $this->assertEquals($newEndDate, $this->getMembership($plan['membership_ids'][0])['end_date']);
  }

  /**
   * CiviCRM can send hook_civicrm_config twice in one run. A payment that
   * doesn't go through the API, such as a credit note or a free contribution
   * page, must not leave its order behind then.
   */
  public function testMembershipEditIsLeftAloneWhenExtensionIsConfiguredTwice(): void {
    $config = CRM_Core_Config::singleton();
    membershipextras_civicrm_config($config);
    $plan = $this->createPaymentPlan('-10 days', [$this->createMembershipType()['id']]);

    CRM_Contribute_BAO_Contribution::completeOrder(['is_email_receipt' => 0], $plan['id'], $plan['contribution_ids'][0]);

    $this->assertNull(OrderCompletion::getCompletingContributionID());
    $newEndDate = date('Y-m-d', strtotime('+3 years'));
    civicrm_api3('Membership', 'create', ['id' => $plan['membership_ids'][0], 'end_date' => $newEndDate]);
    $this->assertEquals($newEndDate, $this->getMembership($plan['membership_ids'][0])['end_date']);
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testFailedPaymentLeavesNothingBehind(string $route): void {
    $before = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $failPayment = function () {
      throw new CRM_Core_Exception('The order fails after it started');
    };
    Civi::dispatcher()->addListener('civi.order.complete', $failPayment, 50);

    try {
      $this->pay($contributionID, $route);
      $this->fail('The payment should have failed');
    }
    catch (CRM_Core_Exception $e) {
      $this->assertStringContainsString('The order fails', $e->getMessage());
    }
    finally {
      Civi::dispatcher()->removeListener('civi.order.complete', $failPayment);
    }

    $this->assertNull(OrderCompletion::getCompletingContributionID());
    $this->assertFalse(OrderCompletion::isRenewingMemberships());
    $this->assertNull($this->getFlag($before['id'])['applied_date']);
  }

  /**
   * A PayPal message, for example, completes the order without an API call. The
   * next job in the same cron run must still be able to renew the membership.
   *
   * @dataProvider getTransactionEnds
   */
  public function testFailedPaymentOutsideApiLeavesNothingBehind(bool $isRolledBack): void {
    $before = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$before]);
    $failPayment = function () {
      throw new CRM_Core_Exception('The order fails after it started');
    };
    Civi::dispatcher()->addListener('civi.order.complete', $failPayment, 50);
    // The order has its own transaction on a site. Here it needs a savepoint,
    // because the test already runs in a transaction.
    $transaction = new CRM_Core_Transaction(TRUE);

    try {
      CRM_Contribute_BAO_Contribution::completeOrder(['is_email_receipt' => 0], NULL, $contributionID);
      $this->fail('The payment should have failed');
    }
    catch (CRM_Core_Exception $e) {
      $this->assertStringContainsString('The order fails', $e->getMessage());
      if ($isRolledBack) {
        $transaction->rollback();
      }
    }
    finally {
      $transaction->commit();
      Civi::dispatcher()->removeListener('civi.order.complete', $failPayment);
    }

    $this->assertNull(OrderCompletion::getCompletingContributionID());
    $this->assertFalse(OrderCompletion::isRenewingMemberships());
    $newEndDate = date('Y-m-d', strtotime($before['end_date'] . ' +1 year'));
    civicrm_api3('Membership', 'create', ['id' => $before['id'], 'end_date' => $newEndDate]);
    $this->assertEquals($newEndDate, $this->getMembership($before['id'])['end_date']);
  }

  public function getTransactionEnds(): array {
    return [
      'committed' => [FALSE],
      'rolled back' => [TRUE],
    ];
  }

  /**
   * A term isn't used up when core could not save the membership.
   */
  public function testFlagStaysUnusedWhenMembershipIsNotSaved(): void {
    $before = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $coreHandler = Civi::service('civi_membership_order_complete');
    $coreHandler->setActive(FALSE);

    try {
      $this->pay($contributionID);
    }
    finally {
      $coreHandler->setActive(TRUE);
    }

    $this->assertDatesNotMoved($before);
    $this->assertNull($this->getFlag($before['id'])['applied_date']);
  }

  /**
   * Finance Extras stops the term when a credit note paid for part of it.
   */
  public function testOtherExtensionCanPreventTerm(): void {
    $before = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $contributionIDs = [];
    $prevent = function ($event) use (&$contributionIDs) {
      $contributionIDs[] = $event->contributionId;
      $event->preventMembershipDateExtension = TRUE;
    };
    Civi::dispatcher()->addListener('hook_membershipextras_preventMembershipDateExtension', $prevent);

    try {
      $this->pay($contributionID);
    }
    finally {
      Civi::dispatcher()->removeListener('hook_membershipextras_preventMembershipDateExtension', $prevent);
    }

    $this->assertContains($contributionID, $contributionIDs);
    $this->assertDatesNotMoved($before);
    $this->assertNull($this->getFlag($before['id'])['applied_date'], 'The flag stays unused');
  }

  public function testLifetimeMembershipIsLeftAlone(): void {
    $type = $this->createMembershipType(['duration_unit' => 'lifetime']);
    $membershipID = (int) civicrm_api3('Membership', 'create', [
      'contact_id' => CRM_MembershipExtras_Test_Fabricator_Contact::fabricate()['id'],
      'membership_type_id' => $type['id'],
      'join_date' => date('Y-m-d', strtotime('-2 years')),
      'start_date' => date('Y-m-d', strtotime('-2 years')),
      'skipLineItem' => 1,
    ])['id'];
    $before = $this->getMembership($membershipID);
    $contributionID = $this->createUnpaidContribution([$before]);
    $this->assertFalse(MembershipTermFlag::createForContribution($contributionID, $membershipID, MembershipTermFlag::SOURCE_WEBFORM));

    $this->pay($contributionID);

    $this->assertDatesNotMoved($before);
    $this->assertNull($this->getMembership($membershipID)['end_date']);
    $this->assertEquals('Current', $this->getMembership($membershipID)['status_id:name']);
  }

  private function getFlag(int $membershipID): array {
    return \Civi\Api4\MembershipTermFlag::get(FALSE)
      ->addWhere('membership_id', '=', $membershipID)
      ->execute()
      ->single();
  }

  private function assertFlagUsedBy(int $contributionID): void {
    $flag = \Civi\Api4\MembershipTermFlag::get(FALSE)
      ->addWhere('applied_contribution_id', '=', $contributionID)
      ->execute()
      ->single();
    $this->assertNotEmpty($flag['applied_date']);
  }

  private function setPaymentPlanStatus(int $paymentPlanID, string $status): void {
    CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution_recur SET contribution_status_id = %1 WHERE id = %2', [
      1 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $status), 'Integer'],
      2 => [$paymentPlanID, 'Integer'],
    ]);
  }

  /**
   * Creates an organisation's membership and the one its employee inherits.
   */
  private function createInheritedMembership(): array {
    $relationshipTypeID = civicrm_api3('RelationshipType', 'getvalue', ['name_a_b' => 'Employee of', 'return' => 'id']);
    $type = $this->createMembershipType(['relationship_type_id' => $relationshipTypeID, 'relationship_direction' => 'b_a']);
    $organisation = civicrm_api3('Contact', 'create', ['contact_type' => 'Organization', 'organization_name' => 'Org ' . uniqid()]);
    $employee = CRM_MembershipExtras_Test_Fabricator_Contact::fabricate();
    civicrm_api3('Relationship', 'create', [
      'contact_id_a' => $employee['id'],
      'contact_id_b' => $organisation['id'],
      'relationship_type_id' => $relationshipTypeID,
    ]);
    $owner = $this->createMembership('+1 month', ['contact_id' => $organisation['id'], 'membership_type_id' => $type['id']]);
    $inheritedID = \Civi\Api4\Membership::get(FALSE)
      ->addWhere('owner_membership_id', '=', $owner['id'])
      ->execute()
      ->single()['id'];

    return [$owner, $this->getMembership($inheritedID)];
  }

}
