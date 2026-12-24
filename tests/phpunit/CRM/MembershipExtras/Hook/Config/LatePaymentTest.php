<?php

use CRM_MembershipExtras_Hook_Config_OrderCompletion as OrderCompletion;
use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;

/**
 * A payment that arrives after the plan, the membership or the event
 * registration was cancelled.
 *
 * The payment is recorded and nothing else changes. The payments are made
 * through the real APIs, so core's own order completion runs too.
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_Config_LatePaymentTest extends CRM_MembershipExtras_Hook_Config_CancelledMembershipTestHelper {

  /**
   * OrderCompletion switches this core service off, by its name, so that a late
   * payment changes nothing. Look there if this fails after a CiviCRM upgrade.
   */
  public function testCoreStillHasTheServiceThatRenewsMemberships(): void {
    $name = 'civi_membership_order_complete';

    $this->assertTrue(Civi::container()->has($name), "CiviCRM has no service called $name any more");
    $this->assertTrue(method_exists(Civi::service($name), 'setActive'), "$name can't be switched off any more");
  }

  /**
   * The case of LCCSPRT-141.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testCancelledPlanAndMembershipStayAsTheyAre(string $route): void {
    $plan = $this->createPaymentPlan('-1 year -5 days', [$this->createMembershipType()['id']]);
    $membershipID = $plan['membership_ids'][0];
    $this->endMembership($membershipID);
    $this->setPlanStatus($plan['id'], 'Cancelled');
    $before = $this->getMembershipRecords($membershipID);

    $this->payLate($plan['contribution_ids'][0], $route);

    $this->assertPaymentRecorded($plan['contribution_ids'][0]);
    $this->assertEquals($before, $this->getMembershipRecords($membershipID));
    $this->assertEquals('Cancelled', $this->getPlanStatus($plan['id']));
    $this->assertCount(1, $this->getLatePaymentActivities($plan['contribution_ids'][0]));
  }

  /**
   * The cancel form also cancels the unpaid instalments, if staff ask it to.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testCancelledInstalmentIsPaid(string $route): void {
    $plan = $this->createPaymentPlan('-1 year -5 days', [$this->createMembershipType()['id']]);
    $membershipID = $plan['membership_ids'][0];
    $this->endMembership($membershipID);
    foreach ($plan['contribution_ids'] as $contributionID) {
      civicrm_api3('Contribution', 'create', ['id' => $contributionID, 'contribution_status_id' => 'Cancelled', 'cancel_date' => date('YmdHis')]);
    }
    $this->setPlanStatus($plan['id'], 'Cancelled');
    $before = $this->getMembershipRecords($membershipID);

    $this->payLate($plan['contribution_ids'][0], $route);

    $this->assertEquals('Completed', $this->getContribution($plan['contribution_ids'][0])['contribution_status']);
    $payments = civicrm_api3('Payment', 'get', ['contribution_id' => $plan['contribution_ids'][0], 'options' => ['sort' => 'id']])['values'];
    $this->assertEquals(10.0, (float) end($payments)['total_amount']);
    $this->assertEquals($before, $this->getMembershipRecords($membershipID));
    $this->assertEquals('Cancelled', $this->getPlanStatus($plan['id']));
    $this->assertEquals('Cancelled', $this->getContribution($plan['contribution_ids'][1])['contribution_status'], 'The other instalments stay cancelled');
    $activities = $this->getLatePaymentActivities($plan['contribution_ids'][0]);
    $this->assertCount(1, $activities);
    $this->assertStringContainsString('10.00', $activities[0]['details']);
  }

  /**
   * Staff can cancel the plan and keep the membership until it ends.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testMembershipKeptOnCancelledPlanIsNotTouched(string $route): void {
    $plan = $this->createPaymentPlan('-1 year -5 days', [$this->createMembershipType()['id']]);
    $membershipID = $plan['membership_ids'][0];
    // The nightly job didn't move it to Grace yet.
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET status_id = (SELECT id FROM civicrm_membership_status WHERE name = 'Current') WHERE id = $membershipID");
    $this->setPlanStatus($plan['id'], 'Cancelled');
    $before = $this->getMembershipRecords($membershipID);

    $this->payLate($plan['contribution_ids'][0], $route);

    $this->assertPaymentRecorded($plan['contribution_ids'][0]);
    $this->assertEquals($before, $this->getMembershipRecords($membershipID));
    $this->assertCount(1, $this->getLatePaymentActivities($plan['contribution_ids'][0]));
  }

  /**
   * A plan that was cancelled before anything was paid can have a Pending
   * membership. Its payment would normally activate it.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testPendingMembershipOnCancelledPlanStaysPending(string $route): void {
    $plan = $this->createPaymentPlan('-10 days', [$this->createMembershipType()['id']]);
    $membershipID = $plan['membership_ids'][0];
    civicrm_api3('Membership', 'create', ['id' => $membershipID, 'status_id' => 'Pending', 'skipStatusCal' => 1, 'skipLineItem' => 1]);
    $this->setPlanStatus($plan['id'], 'Cancelled');
    $before = $this->getMembershipRecords($membershipID);

    $this->payLate($plan['contribution_ids'][0], $route);

    $this->assertEquals($before, $this->getMembershipRecords($membershipID));
    $this->assertEquals('Pending', $this->getMembership($membershipID)['status_id:name']);
  }

  /**
   * @dataProvider getEndedMemberships
   */
  public function testEndedMembershipOnLivePlanStaysAsItIs(string $route, string $status, array $params): void {
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    $membershipID = $plan['membership_ids'][0];
    $this->endMembership($membershipID, $status, $params);
    $before = $this->getMembershipRecords($membershipID);

    $this->payLate($plan['contribution_ids'][0], $route);

    $this->assertPaymentRecorded($plan['contribution_ids'][0]);
    $this->assertEquals($before, $this->getMembershipRecords($membershipID));
    $this->assertEquals('In Progress', $this->getPlanStatus($plan['id']), 'The plan carries on');
    $this->assertCount(1, $this->getLatePaymentActivities($plan['contribution_ids'][0]));
  }

  public function getEndedMemberships(): array {
    $cases = [];
    foreach (array_keys($this->getPaymentRoutes()) as $route) {
      $cases["$route, Cancelled by hand"] = [$route, 'Cancelled', ['is_override' => 1]];
      $cases["$route, Cancelled by hand until a date"] = [$route, 'Cancelled', ['is_override' => 2, 'status_override_end_date' => '2027-03-31']];
      $cases["$route, Cancelled without override"] = [$route, 'Cancelled', ['is_override' => 0]];
      $cases["$route, Deceased"] = [$route, 'Deceased', ['is_override' => 1]];
    }

    return $cases;
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testMembershipOfDeceasedContactStaysDeceased(string $route): void {
    $membership = $this->createMembership('+2 months');
    $contributionID = $this->createUnpaidContribution([$membership]);
    MembershipTermFlag::createForContribution($contributionID, $membership['id'], MembershipTermFlag::SOURCE_WEBFORM);
    civicrm_api3('Contact', 'create', ['id' => $membership['contact_id'], 'contact_type' => 'Individual', 'is_deceased' => 1]);
    $this->endMembership($membership['id'], 'Deceased');
    $before = $this->getMembershipRecords($membership['id']);

    $this->payLate($contributionID, $route);

    $this->assertPaymentRecorded($contributionID);
    $this->assertEquals($before, $this->getMembershipRecords($membership['id']));
    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * A one-off contribution has no plan that could be cancelled.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testCancelledMembershipWithoutPlanStaysCancelled(string $route): void {
    $membership = $this->createMembership('-5 days');
    $contributionID = $this->createUnpaidContribution([$membership]);
    $this->endMembership($membership['id']);
    $before = $this->getMembershipRecords($membership['id']);

    $this->payLate($contributionID, $route);

    $this->assertPaymentRecorded($contributionID);
    $this->assertEquals($before, $this->getMembershipRecords($membership['id']));
    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * Core has to run for the live one, so it also saves the cancelled one. That
   * must not change anything.
   *
   * @dataProvider getTwoMemberships
   */
  public function testOnlyCancelledMembershipIsLeftAlone(string $route, bool $isCancelledFirst): void {
    $first = $this->createMembership('+1 month');
    $second = $this->createMembership('+1 month', ['contact_id' => $first['contact_id']]);
    [$cancelled, $live] = $isCancelledFirst ? [$first, $second] : [$second, $first];
    $contributionID = $this->createUnpaidContribution([$first, $second]);
    foreach ([$cancelled, $live] as $membership) {
      MembershipTermFlag::createForContribution($contributionID, $membership['id'], MembershipTermFlag::SOURCE_WEBFORM);
    }
    $this->endMembership($cancelled['id'], 'Cancelled', ['is_override' => 2, 'status_override_end_date' => '2027-03-31']);
    $before = $this->getMembershipRecords($cancelled['id']);

    $this->payLate($contributionID, $route);

    $this->assertPaymentRecorded($contributionID);
    $after = $this->getMembershipRecords($cancelled['id']);
    $this->assertEquals($before['membership'], $after['membership']);
    $lastLog = end($after['log']);
    $lastLogBefore = end($before['log']);
    foreach (['status_id', 'start_date', 'end_date'] as $field) {
      $this->assertEquals($lastLogBefore[$field], $lastLog[$field], "Log $field");
    }
    $this->assertEquals($before['activities'], $after['activities']);
    $this->assertEquals('0', $this->getFlagUse($cancelled['id']), 'The flag of the cancelled membership stays unused');

    $this->assertOneTermAdded($live);
    $this->assertEquals('Current', $this->getMembership($live['id'])['status_id:name']);
    $this->assertEquals('1', $this->getFlagUse($live['id']));
    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * CiviRules compares a membership before and after each save. A rule such as
   * "the status changed to Cancelled" must not run.
   *
   * @dataProvider getTwoMemberships
   */
  public function testOtherExtensionsSeeNoStatusChangeOfCancelledMembership(string $route, bool $isCancelledFirst): void {
    $first = $this->createMembership('+1 month');
    $second = $this->createMembership('+1 month', ['contact_id' => $first['contact_id']]);
    $cancelled = $isCancelledFirst ? $first : $second;
    $contributionID = $this->createUnpaidContribution([$first, $second]);
    $this->endMembership($cancelled['id']);
    $seen = [];
    $watch = function ($event) use (&$seen, $cancelled) {
      [$op, $objectName, $id] = $event->getHookValues();
      if ($op === 'edit' && $objectName === 'Membership' && (int) $id === (int) $cancelled['id']) {
        $seen[] = $this->getMembership((int) $id)['status_id:name'];
      }
    };
    Civi::dispatcher()->addListener('hook_civicrm_pre', $watch, 100);
    Civi::dispatcher()->addListener('hook_civicrm_post', $watch, -100);
    try {
      $this->payLate($contributionID, $route);
    }
    finally {
      Civi::dispatcher()->removeListener('hook_civicrm_pre', $watch);
      Civi::dispatcher()->removeListener('hook_civicrm_post', $watch);
    }

    $this->assertEquals(['Cancelled'], array_values(array_unique($seen)));
  }

  public function getTwoMemberships(): array {
    return [
      'Payment.create, cancelled one first' => ['Payment.create', TRUE],
      'Payment.create, live one first' => ['Payment.create', FALSE],
      'Contribution.completetransaction, cancelled one first' => ['Contribution.completetransaction', TRUE],
      'Contribution.completetransaction, live one first' => ['Contribution.completetransaction', FALSE],
    ];
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testInstalmentOfLivePlanForTwoMemberships(string $route): void {
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id'], $this->createMembershipType()['id']]);
    [$live, $cancelled] = array_map([$this, 'getMembership'], $plan['membership_ids']);
    $this->endMembership($cancelled['id']);
    $before = $this->getMembershipRecords($cancelled['id']);

    $this->payLate($plan['contribution_ids'][0], $route);

    $this->assertEquals($before['membership'], $this->getMembershipRecords($cancelled['id'])['membership']);
    $this->assertDatesNotMoved($live);
    $this->assertEquals('New', $this->getMembership($live['id'])['status_id:name']);
    $this->assertCount(1, $this->getLatePaymentActivities($plan['contribution_ids'][0]));
  }

  /**
   * An organisation's cancelled membership doesn't come back for its staff
   * either.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testInheritedMembershipOfCancelledMembershipStaysCancelled(string $route): void {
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
    $contributionID = $this->createUnpaidContribution([$owner]);
    $this->endMembership($owner['id']);
    $inheritedID = (int) CRM_Core_DAO::singleValueQuery('SELECT id FROM civicrm_membership WHERE owner_membership_id = ' . $owner['id']);
    $this->assertEquals('Cancelled', $this->getMembership($inheritedID)['status_id:name']);
    $before = [$this->getMembershipRecords($owner['id']), $this->getMembershipRecords($inheritedID)];

    $this->payLate($contributionID, $route);

    $this->assertEquals($before, [$this->getMembershipRecords($owner['id']), $this->getMembershipRecords($inheritedID)]);
  }

  /**
   * Batch entry and the Renew form keep the new dates on the line item since
   * CiviCRM 6.20. A batch renewal can stay unpaid for long, and the membership
   * can be cancelled in the meantime.
   */
  public function testDatesKeptByFormDoNotReviveMembershipCancelledSince(): void {
    if (!class_exists('\Civi\Api4\OrderCompletionMetadata')) {
      $this->markTestSkipped('Only CiviCRM 6.20 and later keep the dates on the line item.');
    }
    $membership = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$membership]);
    $lineItemID = \Civi\Api4\LineItem::get(FALSE)
      ->addWhere('contribution_id', '=', $contributionID)
      ->execute()
      ->single()['id'];
    \Civi\Api4\OrderCompletionMetadata::create(FALSE)
      ->addValue('contribution_id', $contributionID)
      ->addValue('line_item_id', $lineItemID)
      ->addValue('metadata', ['entity' => ['end_date' => date('Y-m-d', strtotime($membership['end_date'] . ' +1 year'))]])
      ->execute();
    $this->endMembership($membership['id']);
    $before = $this->getMembershipRecords($membership['id']);

    $this->payLate($contributionID);

    $this->assertPaymentRecorded($contributionID);
    $this->assertEquals($before, $this->getMembershipRecords($membership['id']));
    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testCancelledRegistrationStaysCancelled(string $route): void {
    $contributionID = $this->createEventContribution();
    $participantID = $this->createRegistration($contributionID);
    $activities = $this->countRegistrationActivities($participantID);

    $this->payLate($contributionID, $route);

    $this->assertPaymentRecorded($contributionID);
    $this->assertEquals('Cancelled', $this->getRegistrationStatus($participantID));
    $this->assertEquals($activities, $this->countRegistrationActivities($participantID));
    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testUnpaidRegistrationIsConfirmedByPayment(string $route): void {
    $contributionID = $this->createEventContribution();
    $paid = $this->createRegistration($contributionID, 'Pending from pay later');
    $cancelled = $this->createRegistration($contributionID);

    $this->payLate($contributionID, $route);

    $this->assertEquals('Registered', $this->getRegistrationStatus($paid));
    $this->assertEquals('Cancelled', $this->getRegistrationStatus($cancelled));
    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * Staff can still let someone back in by hand in the same request.
   */
  public function testRegistrationCanBeChangedAfterPayment(): void {
    $contributionID = $this->createEventContribution();
    $participantID = $this->createRegistration($contributionID);
    $this->payLate($contributionID);

    civicrm_api3('Participant', 'create', ['id' => $participantID, 'status_id' => 'Registered']);

    $this->assertEquals('Registered', $this->getRegistrationStatus($participantID));
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testActivityShowsWhatWasPaid(string $route): void {
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    $this->setPlanStatus($plan['id'], 'Cancelled');
    $contribution = $this->getContribution($plan['contribution_ids'][1]);

    $this->payLate($plan['contribution_ids'][1], $route);

    $activities = $this->getLatePaymentActivities($plan['contribution_ids'][1]);
    $this->assertCount(1, $activities);
    $this->assertEquals('Payment received on cancelled plan', $activities[0]['subject']);
    $this->assertEquals('Completed', $activities[0]['status_id:name']);
    $this->assertEquals([$contribution['contact_id']], (array) $activities[0]['source_contact_id']);
    $this->assertEquals([$contribution['contact_id']], $activities[0]['target_contact_id']);
    $this->assertStringContainsString('10.00', $activities[0]['details']);
    $this->assertStringContainsString('20 November 2026', $activities[0]['details']);
    $this->assertStringContainsString('contribution ' . $contribution['id'], $activities[0]['details']);
    $this->assertStringContainsString(CRM_Utils_Date::customFormat($contribution['receive_date'], '%d %B %Y'), $activities[0]['details']);
    $this->assertStringContainsString('Payment plan: ' . $plan['id'], $activities[0]['details']);
  }

  /**
   * A part payment doesn't complete the order.
   */
  public function testPartPaymentAddsNoActivityUntilContributionIsFullyPaid(): void {
    $membership = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$membership]);
    $this->endMembership($membership['id']);
    $before = $this->getMembershipRecords($membership['id']);

    $this->payLate($contributionID, 'Payment.create', 50);
    $this->assertEquals('Partially paid', $this->getContribution($contributionID)['contribution_status']);
    $this->assertCount(0, $this->getLatePaymentActivities($contributionID));

    $this->payLate($contributionID, 'Payment.create', 70);
    $this->assertPaymentRecorded($contributionID);
    $activities = $this->getLatePaymentActivities($contributionID);
    $this->assertCount(1, $activities);
    $this->assertStringContainsString('70.00', $activities[0]['details'], 'The amount of the payment that came in');
    $this->assertEquals($before, $this->getMembershipRecords($membership['id']));
  }

  public function testPaymentIsRecordedWhenActivityFails(): void {
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    $this->endMembership($plan['membership_ids'][0]);
    $before = $this->getMembershipRecords($plan['membership_ids'][0]);
    $typeID = CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'payment_received_on_cancelled_plan');
    $fail = function ($event) use ($typeID) {
      if ($event->entity === 'Activity' && $event->action === 'create' && ($event->params['activity_type_id'] ?? NULL) == $typeID) {
        throw new \RuntimeException('Another extension fails');
      }
    };
    Civi::dispatcher()->addListener('hook_civicrm_pre', $fail);

    try {
      $log = $this->getCiviLogOf(fn() => $this->payLate($plan['contribution_ids'][0], 'Payment.create'));
    }
    finally {
      Civi::dispatcher()->removeListener('hook_civicrm_pre', $fail);
    }

    $this->assertPaymentRecorded($plan['contribution_ids'][0]);
    $this->assertEquals($before, $this->getMembershipRecords($plan['membership_ids'][0]));
    $this->assertStringContainsString('its activity could not be added: Another extension fails', $log);
  }

  /**
   * A failed API call marks the transaction to be rolled back, also when the
   * extension that made the call catches the error. That must not undo the
   * payment.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testPaymentIsNotUndoneByApiCallThatFailsOnActivity(string $route): void {
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    $this->endMembership($plan['membership_ids'][0]);
    $typeID = CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', self::ACTIVITY_TYPE);
    $calls = 0;
    $callApi = function ($event) use ($typeID, &$calls) {
      if ($event->entity === 'Activity' && $event->action === 'create' && $event->object->activity_type_id == $typeID) {
        $calls++;
        try {
          civicrm_api3('EntityTag', 'create', ['entity_table' => 'civicrm_activity', 'entity_id' => $event->id, 'tag_id' => 'no such tag']);
        }
        catch (CRM_Core_Exception $e) {
          // As an extension does that doesn't want to get in the way.
        }
      }
    };
    Civi::dispatcher()->addListener('hook_civicrm_post', $callApi);
    // The transaction around a test is always rolled back, so this needs one of
    // its own.
    $transaction = new CRM_Core_Transaction(TRUE);

    try {
      $log = $this->getCiviLogOf(fn() => $this->payLate($plan['contribution_ids'][0], $route));
      $isPaymentKept = CRM_Core_Transaction::willCommit();
    }
    finally {
      $transaction->commit();
      Civi::dispatcher()->removeListener('hook_civicrm_post', $callApi);
    }

    $this->assertEquals(1, $calls);
    $this->assertTrue($isPaymentKept, 'The payment is not going to be rolled back');
    $this->assertPaymentRecorded($plan['contribution_ids'][0]);
    $this->assertCount(0, $this->getLatePaymentActivities($plan['contribution_ids'][0]));
    $this->assertStringContainsString('its activity could not be added', $log);
  }

  /**
   * Finance Extras records a credit note as a payment, with this call. No money
   * came in, so there is nothing for staff to refund.
   */
  public function testCreditNoteAddsNoActivity(): void {
    civicrm_api3('OptionValue', 'create', ['option_group_id' => 'payment_instrument', 'name' => 'credit_note', 'label' => 'Credit Note']);
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    $this->endMembership($plan['membership_ids'][0]);
    $this->setPlanStatus($plan['id'], 'Cancelled');
    $before = $this->getMembershipRecords($plan['membership_ids'][0]);
    [$creditedID, $paidID] = $plan['contribution_ids'];

    foreach ([[$creditedID, 10, 'credit_note'], [$paidID, 4, 'credit_note'], [$paidID, 6, 'EFT']] as [$contributionID, $amount, $paymentMethod]) {
      CRM_Financial_BAO_Payment::create([
        'contribution_id' => $contributionID,
        'total_amount' => $amount,
        'trxn_date' => date('YmdHis'),
        'payment_instrument_id' => CRM_Core_PseudoConstant::getKey('CRM_Financial_DAO_FinancialTrxn', 'payment_instrument_id', $paymentMethod),
        'is_send_contribution_notification' => FALSE,
      ]);
    }

    $this->assertPaymentRecorded($creditedID);
    $this->assertPaymentRecorded($paidID);
    $this->assertEquals($before, $this->getMembershipRecords($plan['membership_ids'][0]));
    $this->assertCount(0, $this->getLatePaymentActivities($creditedID));
    $activities = $this->getLatePaymentActivities($paidID);
    $this->assertCount(1, $activities, 'Money came in for the rest of this one');
    $this->assertStringContainsString('6.00', $activities[0]['details']);
  }

  public function testActivityOfPaymentInTestModeIsInTestMode(): void {
    $membership = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$membership], ['is_test' => 1]);
    $this->endMembership($membership['id']);

    $this->payLate($contributionID, 'Contribution.completetransaction');

    $activities = CRM_Core_DAO::executeQuery(
      "SELECT is_test FROM civicrm_activity WHERE source_record_id = %1 AND subject = 'Payment received on cancelled plan'",
      [1 => [$contributionID, 'Integer']]
    )->fetchAll();
    $this->assertEquals([['is_test' => 1]], $activities);
  }

  public function testContributionHasOneActivityWhenItIsPaidAgainAfterRefund(): void {
    $membership = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$membership]);
    $this->endMembership($membership['id']);

    $this->payLate($contributionID);
    $this->payLate($contributionID, 'Payment.create', -self::FEE);
    $this->assertEquals('Refunded', $this->getContribution($contributionID)['contribution_status']);
    $this->payLate($contributionID);

    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
    $this->assertEquals('Cancelled', $this->getMembership($membership['id'])['status_id:name']);
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testPaymentWithNothingCancelledAddsNoActivity(string $route): void {
    $plan = $this->createPaymentPlan('-10 days', [$this->createMembershipType()['id']]);
    $renewed = $this->createMembership('+1 month');
    $renewalID = $this->createUnpaidContribution([$renewed]);
    MembershipTermFlag::createForContribution($renewalID, $renewed['id'], MembershipTermFlag::SOURCE_WEBFORM);

    $this->payLate($plan['contribution_ids'][0], $route);
    $this->payLate($renewalID, $route);

    $this->assertOneTermAdded($renewed);
    $this->assertCount(0, $this->getLatePaymentActivities($plan['contribution_ids'][0]));
    $this->assertCount(0, $this->getLatePaymentActivities($renewalID));
  }

  /**
   * A member who renews after the cancellation is live again when the renewal
   * is paid.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testRenewalSetUpAfterCancellationBringsMembershipBack(string $route): void {
    $before = $this->createMembership('+1 month');
    $this->endMembership($before['id']);
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);

    $this->payLate($contributionID, $route);

    $this->assertOneTermAdded($before);
    $after = $this->getMembership($before['id']);
    $this->assertEquals('Current', $after['status_id:name']);
    $this->assertEmpty($after['is_override']);
    $this->assertEquals('1', $this->getFlagUse($before['id']));
    $this->assertCount(0, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * Staff cancel the membership of a new member who never paid, but leave the
   * plan live. The member then joins again on a webform.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testRejoinAfterUnpaidSignUpBringsMembershipBack(string $route): void {
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    $this->endMembership($before['id']);
    $contributionID = $this->createUnpaidContribution([$before]);
    $this->assertTrue(MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM));

    $this->payLate($contributionID, $route);

    $this->assertNotEquals('Cancelled', $this->getMembership($before['id'])['status_id:name']);
    $this->assertOneTermAdded($before);
    $this->assertCount(0, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testCancelledLifetimeMembershipComesBackWithoutEndDate(string $route): void {
    $membership = $this->createLifetimeMembership();
    $this->endMembership($membership['id']);
    $renewalID = $this->createUnpaidContribution([$membership]);
    $this->assertTrue(MembershipTermFlag::createForContribution($renewalID, $membership['id'], MembershipTermFlag::SOURCE_WEBFORM));

    $this->withoutWarningForMissingEndDate(fn() => $this->payLate($renewalID, $route));

    $after = $this->getMembership($membership['id']);
    $this->assertEquals('Current', $after['status_id:name']);
    $this->assertNull($after['end_date']);
    $this->assertEquals('1', $this->getFlagUse($membership['id']));
    $this->assertCount(0, $this->getLatePaymentActivities($renewalID));
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testCancelledLifetimeMembershipIsLeftAloneNextToLiveOne(string $route): void {
    $cancelled = $this->createLifetimeMembership();
    $live = $this->createMembership('+1 month', ['contact_id' => $cancelled['contact_id']]);
    $contributionID = $this->createUnpaidContribution([$cancelled, $live]);
    MembershipTermFlag::createForContribution($contributionID, $live['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $this->endMembership($cancelled['id']);
    $before = $this->getMembershipRecords($cancelled['id'])['membership'];

    $this->withoutWarningForMissingEndDate(fn() => $this->payLate($contributionID, $route));

    $this->assertEquals($before, $this->getMembershipRecords($cancelled['id'])['membership']);
    $this->assertOneTermAdded($live);
    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testRenewalSetUpBeforeCancellationDoesNotBringMembershipBack(string $route): void {
    $membership = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$membership]);
    MembershipTermFlag::createForContribution($contributionID, $membership['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $this->endMembership($membership['id']);
    $before = $this->getMembershipRecords($membership['id']);

    $this->payLate($contributionID, $route);

    $this->assertEquals($before, $this->getMembershipRecords($membership['id']));
    $this->assertEquals('0', $this->getFlagUse($membership['id']));
    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * An old renewal that was never paid must not hide the new one.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testOldFlagDoesNotHideRenewalSetUpAfterCancellation(string $route): void {
    $plan = $this->createPaymentPlan('-1 year +20 days', [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    MembershipTermFlag::createForContribution($plan['contribution_ids'][0], $before['id'], MembershipTermFlag::SOURCE_RELEASE_FILL);
    $this->endMembership($before['id']);
    MembershipTermFlag::createForPaymentPlan($plan['id'], $before['id'], MembershipTermFlag::SOURCE_WEBFORM);

    $this->payLate($plan['contribution_ids'][0], $route);

    $this->assertOneTermAdded($before);
    $this->assertEquals('Current', $this->getMembership($before['id'])['status_id:name']);
    $used = CRM_Core_DAO::singleValueQuery('SELECT GROUP_CONCAT(entity_table) FROM membershipextras_term_flag WHERE applied_date IS NOT NULL AND membership_id = ' . $before['id']);
    $this->assertEquals('civicrm_contribution_recur', $used);
  }

  /**
   * Only a person can make a cancelled plan live again.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testRenewalOnPlanThatWasCancelledAfterwardsDoesNotBringMembershipBack(string $route): void {
    $plan = $this->createPaymentPlan('-1 year +20 days', [$this->createMembershipType()['id']]);
    $this->endMembership($plan['membership_ids'][0]);
    MembershipTermFlag::createForPaymentPlan($plan['id'], $plan['membership_ids'][0], MembershipTermFlag::SOURCE_WEBFORM);
    $this->setPlanStatus($plan['id'], 'Cancelled');
    $before = $this->getMembershipRecords($plan['membership_ids'][0]);

    $this->payLate($plan['contribution_ids'][0], $route);

    $this->assertEquals($before, $this->getMembershipRecords($plan['membership_ids'][0]));
    $this->assertEquals('0', $this->getFlagUse($plan['membership_ids'][0]));
  }

  /**
   * GoCardless records many payments in one run.
   */
  public function testNextPaymentInSameRunIsNotAffected(): void {
    $cancelled = $this->createMembership('+1 month');
    $cancelledID = $this->createUnpaidContribution([$cancelled]);
    $this->endMembership($cancelled['id']);
    $renewed = $this->createMembership('+1 month');
    $renewedID = $this->createUnpaidContribution([$renewed]);
    MembershipTermFlag::createForContribution($renewedID, $renewed['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $pending = $this->createMembership('+1 year -11 days', ['status_id' => 'Pending', 'skipStatusCal' => 1]);
    $pendingID = $this->createUnpaidContribution([$pending]);

    $this->payLate($cancelledID);
    $this->assertTrue(Civi::service('civi_membership_order_complete')->isActive());
    $this->payLate($renewedID);
    $this->payLate($pendingID, 'Contribution.completetransaction');

    $this->assertEquals('Cancelled', $this->getMembership($cancelled['id'])['status_id:name']);
    $this->assertOneTermAdded($renewed);
    $this->assertEquals('New', $this->getMembership($pending['id'])['status_id:name']);
  }

  /**
   * @dataProvider getFailingPayments
   */
  public function testPaymentAfterFailedLatePaymentIsNotAffected(callable $pay): void {
    $cancelled = $this->createMembership('+1 month');
    $cancelledID = $this->createUnpaidContribution([$cancelled]);
    $this->endMembership($cancelled['id']);
    $renewed = $this->createMembership('+1 month');
    $renewedID = $this->createUnpaidContribution([$renewed]);
    MembershipTermFlag::createForContribution($renewedID, $renewed['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $failPayment = function () {
      throw new CRM_Core_Exception('The order fails after it started');
    };
    Civi::dispatcher()->addListener('civi.order.complete', $failPayment, 50);
    try {
      $pay($this, $cancelledID);
      $this->fail('The payment should have failed');
    }
    catch (CRM_Core_Exception $e) {
      $this->assertStringContainsString('The order fails', $e->getMessage());
    }
    finally {
      Civi::dispatcher()->removeListener('civi.order.complete', $failPayment);
    }

    $this->payLate($renewedID);

    $this->assertOneTermAdded($renewed);
    $this->assertTrue(Civi::service('civi_membership_order_complete')->isActive());
  }

  public function getFailingPayments(): array {
    return [
      'through an API' => [fn($test, $id) => $test->payLate($id)],
      'straight through core' => [fn($test, $id) => CRM_Contribute_BAO_Contribution::completeOrder(['trxn_date' => self::CHARGE_DATE, 'is_email_receipt' => 0], NULL, $id)],
    ];
  }

  /**
   * Completing one order can complete another one inside it.
   */
  public function testOrderCompletedInsideLatePaymentIsDecidedByItself(): void {
    $cancelled = $this->createMembership('+1 month');
    $cancelledID = $this->createUnpaidContribution([$cancelled]);
    $this->endMembership($cancelled['id']);
    $before = $this->getMembershipRecords($cancelled['id'])['membership'];
    $renewed = $this->createMembership('+1 month');
    $renewedID = $this->createUnpaidContribution([$renewed]);
    MembershipTermFlag::createForContribution($renewedID, $renewed['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $payInside = function ($event) use ($cancelledID, $renewedID) {
      if ((int) $event->contributionID === $cancelledID) {
        $this->payLate($renewedID);
      }
    };
    Civi::dispatcher()->addListener('civi.order.complete', $payInside, 50);
    try {
      $this->payLate($cancelledID);
    }
    finally {
      Civi::dispatcher()->removeListener('civi.order.complete', $payInside);
    }

    $this->assertEquals($before, $this->getMembershipRecords($cancelled['id'])['membership']);
    $this->assertOneTermAdded($renewed);
    $this->assertCount(1, $this->getLatePaymentActivities($cancelledID));
    $this->assertCount(0, $this->getLatePaymentActivities($renewedID));
    $this->assertNull(OrderCompletion::getCompletingContributionID());
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testRecurringDonationIsRecordedAsBefore(string $route): void {
    foreach (['In Progress', 'Cancelled'] as $status) {
      [$recurringContributionID, $contributionID] = $this->createRecurringDonation(2);
      $this->setPlanStatus($recurringContributionID, $status);

      $this->payLate($contributionID, $route);

      $this->assertPaymentRecorded($contributionID);
      $this->assertEquals($status, $this->getPlanStatus($recurringContributionID));
      $this->assertCount($status === 'Cancelled' ? 1 : 0, $this->getLatePaymentActivities($contributionID), $status);
    }

    [$recurringContributionID, $contributionID] = $this->createRecurringDonation(1);
    $this->setPlanStatus($recurringContributionID, 'In Progress');
    $this->payLate($contributionID, $route);
    $this->assertEquals('Completed', $this->getPlanStatus($recurringContributionID), 'The last donation still completes it');
    $this->assertCount(0, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * The receipt doesn't depend on the plan being cancelled.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testReceiptIsSentAsForAnyOtherPayment(string $route): void {
    $receipts = 0;
    $capture = function ($event) use (&$receipts) {
      if ($event->context === 'messageTemplate') {
        $receipts++;
        $event->params['abortMailSend'] = TRUE;
      }
    };
    Civi::dispatcher()->addListener('hook_civicrm_alterMailParams', $capture);
    try {
      foreach ([[FALSE, TRUE, 1], [TRUE, TRUE, 1], [FALSE, FALSE, 0], [TRUE, FALSE, 0]] as [$isCancelled, $sendReceipt, $expected]) {
        $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
        civicrm_api3('Email', 'create', ['contact_id' => $this->getMembership($plan['membership_ids'][0])['contact_id'], 'email' => uniqid() . '@example.org']);
        if ($isCancelled) {
          $this->endMembership($plan['membership_ids'][0]);
          $this->setPlanStatus($plan['id'], 'Cancelled');
        }
        $receipts = 0;

        $this->payLate($plan['contribution_ids'][0], $route, NULL, $sendReceipt);

        $this->assertEquals($expected, $receipts, json_encode(['cancelled' => $isCancelled, 'receipt asked for' => $sendReceipt]));
      }
    }
    finally {
      Civi::dispatcher()->removeListener('hook_civicrm_alterMailParams', $capture);
    }
  }

  private function createLifetimeMembership(): array {
    $type = $this->createMembershipType(['duration_unit' => 'lifetime']);
    $membership = $this->createMembership('+1 month', ['membership_type_id' => $type['id'], 'end_date' => NULL]);
    $this->assertNull($membership['end_date']);

    return $membership;
  }

  /**
   * Core reads the end date of a membership that has none, and PHP warns about
   * that. PHPUnit would turn the warning into an exception, and core then stops
   * before it saves the membership.
   */
  private function withoutWarningForMissingEndDate(callable $action): void {
    set_error_handler(fn($number, $message) => $message === 'Undefined array key "end_date"', E_WARNING);
    try {
      $action();
    }
    finally {
      restore_error_handler();
    }
  }

  private function createEventContribution(): int {
    return (int) CRM_MembershipExtras_Test_Fabricator_Contribution::fabricate([
      'contact_id' => CRM_MembershipExtras_Test_Fabricator_Contact::fabricate()['id'],
      'financial_type_id' => 'Event Fee',
      'payment_instrument_id' => 'EFT',
      'total_amount' => 45,
      'receive_date' => date('Y-m-d'),
      'contribution_status_id' => 'Pending',
      'is_pay_later' => 1,
    ])['id'];
  }

  /**
   * @return int[]
   *   The recurring contribution and its unpaid contribution.
   */
  private function createRecurringDonation(int $installments): array {
    $contactID = CRM_MembershipExtras_Test_Fabricator_Contact::fabricate()['id'];
    $recurringContributionID = (int) civicrm_api3('ContributionRecur', 'create', [
      'contact_id' => $contactID,
      'amount' => 10,
      'frequency_interval' => 1,
      'frequency_unit' => 'month',
      'installments' => $installments,
      'financial_type_id' => 'Donation',
      'payment_processor_id' => 'Offline Recurring Contribution',
      'contribution_status_id' => 'Pending',
    ])['id'];
    $contributionID = (int) CRM_MembershipExtras_Test_Fabricator_Contribution::fabricate([
      'contact_id' => $contactID,
      'financial_type_id' => 'Donation',
      'payment_instrument_id' => 'EFT',
      'total_amount' => 10,
      'receive_date' => date('Y-m-d'),
      'contribution_status_id' => 'Pending',
      'contribution_recur_id' => $recurringContributionID,
      'is_pay_later' => 1,
    ])['id'];

    return [$recurringContributionID, $contributionID];
  }

  private function countRegistrationActivities(int $participantID): int {
    return \Civi\Api4\Activity::get(FALSE)
      ->selectRowCount()
      ->addWhere('source_record_id', '=', $participantID)
      ->addWhere('activity_type_id:name', '=', 'Event Registration')
      ->execute()
      ->count();
  }

  /**
   * @return string|null
   *   1 if the membership's flag is used, 0 if it isn't.
   */
  private function getFlagUse(int $membershipID): ?string {
    return CRM_Core_DAO::singleValueQuery('SELECT applied_date IS NOT NULL FROM membershipextras_term_flag WHERE membership_id = %1', [1 => [$membershipID, 'Integer']]);
  }

}
