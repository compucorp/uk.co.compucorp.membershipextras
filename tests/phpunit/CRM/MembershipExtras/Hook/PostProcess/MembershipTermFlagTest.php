<?php

/**
 * Renews and signs up memberships on core's own forms, then pays.
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_PostProcess_MembershipTermFlagTest extends CRM_MembershipExtras_Hook_Pre_MembershipPaymentTestHelper {

  use Civi\Test\FormTrait;
  use Civi\Test\ContributionPageTestTrait;

  /**
   * @var array
   */
  private $originalGlobals;

  public function setUp(): void {
    parent::setUp();
    $this->originalGlobals = [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? NULL];
    $loggedInContactID = CRM_MembershipExtras_Test_Fabricator_Contact::fabricate()['id'];
    CRM_Core_Session::singleton()->set('userID', $loggedInContactID);
  }

  public function tearDown(): void {
    [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD']] = $this->originalGlobals;
    CRM_Core_Session::singleton()->set('userID', NULL);
    parent::tearDown();
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testRenewFormPaidLaterAddsOneTermWhenPaid(string $route): void {
    foreach (['+1 month' => 'Current', '-5 days' => 'Grace'] as $endDate => $status) {
      $before = $this->createMembership($endDate);
      $this->assertEquals($status, $before['status_id:name']);

      $this->submitRenewForm($before, 'Pending');

      $this->assertDatesNotMoved($before, 'Not paid yet:');
      $flag = $this->getOnlyFlag($before['id']);
      $this->assertEquals('renew_form', $flag['source']);
      $this->assertEquals('civicrm_contribution', $flag['entity_table']);
      $this->assertEmpty($flag['is_rejoin']);
      $this->assertNull($flag['applied_date']);

      $this->pay($flag['entity_id'], $route);

      $this->assertOneTermAdded($before);
      $this->assertEquals($flag['entity_id'], $this->getOnlyFlag($before['id'])['applied_contribution_id']);
      $this->assertEquals(1, $this->countRenewalActivities($before['id']), 'One renewal activity');
    }
  }

  public function testRenewFormPaidAtOnceGetsNoFlag(): void {
    $before = $this->createMembership('+1 month');

    $this->submitRenewForm($before, 'Completed');

    $this->assertOneTermAdded($before);
    $this->assertCount(0, $this->getFlags($before['id']));
  }

  /**
   * Core works out the status from the dates as soon as the Renew form opens,
   * so the membership isn't Cancelled any more when it is saved. The renewal is
   * a new term that the member pays for.
   */
  public function testRenewFormForCancelledMembershipAddsOneTermWhenPaid(): void {
    $before = $this->createMembership('+1 month', ['status_id' => 'Cancelled', 'skipStatusCal' => 1]);
    $this->assertEquals('Cancelled', $before['status_id:name']);

    $this->submitRenewForm($before, 'Pending');

    $this->assertDatesNotMoved($before, 'Not paid yet:');
    $this->pay($this->getOnlyFlag($before['id'])['entity_id']);

    $this->assertOneTermAdded($before);
    $this->assertEquals('Current', $this->getMembership($before['id'])['status_id:name']);
  }

  /**
   * @dataProvider getPaymentRoutes
   */
  public function testContributionPageRenewalPaidLaterAddsOneTermWhenPaid(string $route): void {
    $before = $this->createMembership('+1 month');
    $this->createContributionPage($before['membership_type_id']);

    $this->submitContributionPage($before['contact_id'], $before['membership_type_id'], 0);

    $this->assertDatesNotMoved($before, 'Not paid yet:');
    $flag = $this->getOnlyFlag($before['id']);
    $this->assertEquals('contribution_page', $flag['source']);

    $this->pay($flag['entity_id'], $route);

    $this->assertOneTermAdded($before);
    $this->assertEquals($flag['entity_id'], $this->getOnlyFlag($before['id'])['applied_contribution_id']);
  }

  /**
   * Core completes the card payment inside the form, after its first call of the
   * postProcess hook and before the second one.
   */
  public function testContributionPageRenewalByCardAddsOneTerm(): void {
    $before = $this->createMembership('+1 month');
    $this->createContributionPage($before['membership_type_id']);

    $this->submitContributionPage($before['contact_id'], $before['membership_type_id'], $this->ids['PaymentProcessor']['dummy']);

    $this->assertOneTermAdded($before);
    $flag = $this->getOnlyFlag($before['id']);
    $this->assertEquals($flag['entity_id'], $flag['applied_contribution_id']);
    $this->assertEquals('Completed', $this->getContribution($flag['entity_id'])['contribution_status']);
  }

  /**
   * A page can take a donation and the membership as two payments. Core skips
   * its first call of the postProcess hook when the donation is nothing.
   *
   * @dataProvider getSeparatePayments
   */
  public function testSeparateMembershipPaymentAddsOneTermWhenPaid(bool $isCard, ?int $donation): void {
    $before = $this->createMembership('+1 month');
    $this->createContributionPage($before['membership_type_id']);
    $this->addSeparateDonation(10, 0);

    $this->submitContributionPage($before['contact_id'], $before['membership_type_id'], $isCard ? $this->ids['PaymentProcessor']['dummy'] : 0, $donation);

    $flag = $this->getOnlyFlag($before['id']);
    if (!$isCard) {
      $this->assertDatesNotMoved($before, 'Not paid yet:');
      $this->pay($flag['entity_id']);
    }
    $this->assertEquals(self::FEE, $this->getContribution($flag['entity_id'])['total_amount']);
    $this->assertEquals('Completed', $this->getContribution($flag['entity_id'])['contribution_status']);
    $this->assertOneTermAdded($before);
    $this->assertEquals($flag['entity_id'], $this->getOnlyFlag($before['id'])['applied_contribution_id']);
  }

  public function getSeparatePayments(): array {
    return [
      'card, donation of 10' => [TRUE, 10],
      'card, donation of nothing' => [TRUE, 0],
      'card, no donation chosen' => [TRUE, NULL],
      'pay later, donation of 10' => [FALSE, 10],
      'pay later, donation of nothing' => [FALSE, 0],
    ];
  }

  /**
   * A webform also sets a contribution page on its contribution, but it makes
   * its own flags. Here it gave the term itself, or it is a sign-up.
   */
  public function testWebformContributionGetsNoFlagFromItsContributionPage(): void {
    $type = $this->createMembershipType();
    $this->createContributionPage($type['id']);
    foreach ([self::FEE, 0] as $amount) {
      $before = $this->createMembership('+1 month', ['membership_type_id' => $type['id']]);
      $contributionID = $this->createUnpaidContribution([$before], [
        'contribution_page_id' => $this->getContributionPageID(),
        'total_amount' => $amount,
      ]);

      $this->pay($contributionID, 'Contribution.completetransaction');

      $this->assertDatesNotMoved($before, "Amount $amount:");
      $this->assertCount(0, $this->getFlags($before['id']));
    }
  }

  public function testFreeContributionPageRenewalAddsOneTerm(): void {
    $type = $this->createMembershipType(['minimum_fee' => 0]);
    $before = $this->createMembership('+1 month', ['membership_type_id' => $type['id']]);
    $this->createContributionPage($type['id']);

    $this->submitContributionPage($before['contact_id'], $type['id'], 0);

    $this->assertOneTermAdded($before);
    $flag = $this->getOnlyFlag($before['id']);
    $this->assertEquals('contribution_page', $flag['source']);
    $this->assertNotEmpty($flag['applied_date']);
  }

  /**
   * A new member gets the term from the sign-up itself, so a flag would give a
   * second one when the payment is refunded and made again.
   */
  public function testContributionPageSignUpGetsNoFlag(): void {
    $freeType = $this->createMembershipType(['minimum_fee' => 0]);
    $paidType = $this->createMembershipType();
    $this->createContributionPage($paidType['id'], $freeType['id']);
    $card = $this->ids['PaymentProcessor']['dummy'];

    foreach ([[$paidType['id'], 0], [$paidType['id'], $card], [$freeType['id'], 0]] as [$typeID, $processorID]) {
      $contactID = CRM_MembershipExtras_Test_Fabricator_Contact::fabricate()['id'];

      $this->submitContributionPage($contactID, $typeID, $processorID);

      $membership = \Civi\Api4\Membership::get(FALSE)
        ->addSelect('id', 'status_id:name', 'end_date')
        ->addWhere('contact_id', '=', $contactID)
        ->execute()
        ->single();
      $this->assertCount(0, $this->getFlags($membership['id']), "Type $typeID, processor $processorID");
      if ($typeID === $freeType['id'] || $processorID) {
        $this->assertEquals('New', $membership['status_id:name']);
        $this->assertEquals(date('Y-m-d', strtotime('+1 year -1 day')), $membership['end_date']);
      }
      else {
        $this->assertEquals('Pending', $membership['status_id:name']);
      }
    }
  }

  /**
   * Pay Online pays an existing invoice on a contribution page. It isn't a new
   * renewal.
   */
  public function testPayOnlineCreatesNoFlag(): void {
    $plan = $this->createPaymentPlan('-10 days', [$this->createMembershipType()['id']]);
    $before = $this->getMembership($plan['membership_ids'][0]);
    $form = new CRM_Contribute_Form_Contribution_Confirm();
    $form->_ccid = $plan['contribution_ids'][0];
    $form->_values = ['contribution_id' => $plan['contribution_ids'][0]];
    $form->_params = ['createdMembershipIDs' => [$before['id']]];

    CRM_Utils_Hook::postProcess('CRM_Contribute_Form_Contribution_Confirm', $form);

    $this->assertCount(0, $this->getFlags($before['id']));
  }

  private function submitRenewForm(array $membership, string $contributionStatus, array $params = []): void {
    $values = array_merge([
      'contact_id' => $membership['contact_id'],
      'membership_type_id' => [CRM_Core_BAO_Domain::getDomain()->contact_id, $membership['membership_type_id']],
      'renewal_date' => date('Y-m-d'),
      'num_terms' => 1,
      'record_contribution' => 1,
      'financial_type_id' => CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'financial_type_id', 'Member Dues'),
      'total_amount' => self::FEE,
      'receive_date' => date('Y-m-d'),
      'payment_instrument_id' => CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'payment_instrument_id', 'EFT'),
      'contribution_status_id' => CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $contributionStatus),
      'contribution_type_toggle' => 'contribution',
    ], $params);
    $_REQUEST = array_merge($_REQUEST, $values);
    $wrapper = $this->getTestForm('CRM_Member_Form_MembershipRenewal', $values, [
      'action' => 'renew',
      'cid' => $membership['contact_id'],
      'id' => $membership['id'],
    ])->processForm();
    $this->getWrappedForm($wrapper)->postProcessHook();
  }

  private function createContributionPage(int ...$membershipTypeIDs): void {
    $this->contributionPageCreatePaid(['financial_type_id:name' => 'Member Dues', 'is_email_receipt' => FALSE], [], 'Membership');
    $this->createTestEntity('PriceField', [
      'price_set_id' => $this->ids['PriceSet']['Membership'],
      'label' => 'Membership',
      'html_type' => 'Radio',
      'name' => 'membership_amount',
    ], 'membership_amount');
    foreach ($membershipTypeIDs as $membershipTypeID) {
      $this->createTestEntity('PriceFieldValue', [
        'name' => "type_$membershipTypeID",
        'label' => "Type $membershipTypeID",
        'amount' => \CRM_Member_BAO_MembershipType::getMembershipType($membershipTypeID)['minimum_fee'],
        'financial_type_id:name' => 'Member Dues',
        'membership_type_id' => $membershipTypeID,
        'price_field_id' => $this->ids['PriceField']['membership_amount'],
      ], "type_$membershipTypeID");
    }
    $this->createTestEntity('MembershipBlock', [
      'entity_id' => $this->getContributionPageID(),
      'entity_table' => 'civicrm_contribution_page',
      'is_required' => TRUE,
      'is_active' => TRUE,
      'is_separate_payment' => FALSE,
      'membership_types' => array_fill_keys($membershipTypeIDs, 1),
    ]);
  }

  /**
   * Makes the membership a separate payment, next to a donation.
   */
  private function addSeparateDonation(int ...$amounts): void {
    CRM_Core_DAO::executeQuery('UPDATE civicrm_membership_block SET is_separate_payment = 1 WHERE entity_id = ' . $this->getContributionPageID());
    CRM_Core_DAO::executeQuery('UPDATE civicrm_price_set SET is_quick_config = 1 WHERE id = ' . $this->ids['PriceSet']['Membership']);
    $this->createTestEntity('PriceField', [
      'price_set_id' => $this->ids['PriceSet']['Membership'],
      'label' => 'Contribution Amount',
      'html_type' => 'Radio',
      'name' => 'contribution_amount',
    ], 'contribution_amount');
    foreach ($amounts as $amount) {
      $this->createTestEntity('PriceFieldValue', [
        'name' => "donation_$amount",
        'label' => "Donation $amount",
        'amount' => $amount,
        'financial_type_id:name' => 'Donation',
        'price_field_id' => $this->ids['PriceField']['contribution_amount'],
      ], "donation_$amount");
    }
  }

  /**
   * Submits a contribution page as a logged in member.
   *
   * @param int $contactID
   * @param int $membershipTypeID
   * @param int $paymentProcessorID
   *   0 for pay later.
   * @param int|null $donation
   *   One of the amounts given to addSeparateDonation().
   */
  private function submitContributionPage(int $contactID, int $membershipTypeID, int $paymentProcessorID, ?int $donation = NULL): void {
    CRM_Core_Session::singleton()->set('userID', $contactID);
    $values = [
      'id' => $this->getContributionPageID(),
      'price_' . $this->ids['PriceField']['membership_amount'] => $this->ids['PriceFieldValue']["type_$membershipTypeID"],
      'payment_processor_id' => $paymentProcessorID,
      'email-5' => "member$contactID@example.org",
    ];
    if ($donation !== NULL) {
      $values['price_' . $this->ids['PriceField']['contribution_amount']] = $this->ids['PriceFieldValue']["donation_$donation"];
    }
    if ($paymentProcessorID) {
      $values += [
        'credit_card_number' => '4111111111111111',
        'cvv2' => '123',
        'credit_card_exp_date' => ['M' => 12, 'Y' => date('Y', strtotime('+2 years'))],
        'credit_card_type' => 'Visa',
      ];
    }
    $wrapper = $this->getTestForm('CRM_Contribute_Form_Contribution_Main', $values, ['id' => $this->getContributionPageID()])
      ->addSubsequentForm('CRM_Contribute_Form_Contribution_Confirm')
      ->processForm();
    $subsequentForms = (new ReflectionProperty($wrapper, 'subsequentForms'))->getValue($wrapper);
    $subsequentForms['Confirm']->postProcessHook();
  }

  /**
   * The wrapper runs the form but not the hook that comes after it.
   */
  private function getWrappedForm($wrapper): CRM_Core_Form {
    $property = new ReflectionProperty($wrapper, 'form');
    $property->setAccessible(TRUE);

    return $property->getValue($wrapper);
  }

  private function getFlags(int $membershipID): array {
    return (array) \Civi\Api4\MembershipTermFlag::get(FALSE)
      ->addWhere('membership_id', '=', $membershipID)
      ->execute();
  }

  private function getOnlyFlag(int $membershipID): array {
    $flags = $this->getFlags($membershipID);
    $this->assertCount(1, $flags, 'The renewal has one flag');

    return $flags[0];
  }

}
