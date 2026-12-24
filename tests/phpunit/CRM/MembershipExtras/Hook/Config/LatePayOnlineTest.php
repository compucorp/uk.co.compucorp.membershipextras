<?php

use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;

/**
 * A cancelled member who pays an old invoice by card with Pay Online.
 *
 * Core's page saves the membership with its own values before it takes the
 * payment, which adds a log row and an activity. So only the membership itself
 * can be compared here.
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_Config_LatePayOnlineTest extends CRM_MembershipExtras_Hook_Config_CancelledMembershipTestHelper {

  use Civi\Test\FormTrait;
  use Civi\Test\ContributionPageTestTrait;

  /**
   * @var array
   */
  private $originalGlobals;

  public function setUp(): void {
    parent::setUp();
    $this->originalGlobals = [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? NULL];
    $this->contributionPageCreatePaid(['financial_type_id:name' => 'Member Dues', 'is_email_receipt' => FALSE]);
  }

  public function tearDown(): void {
    [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD']] = $this->originalGlobals;
    CRM_Core_Session::singleton()->set('userID', NULL);
    parent::tearDown();
  }

  public function testCancelledPlanAndMembershipStayAsTheyAre(): void {
    $plan = $this->createPaymentPlan('-1 year -5 days', [$this->createMembershipType()['id']]);
    $membershipID = $plan['membership_ids'][0];
    $this->endMembership($membershipID);
    $this->setPlanStatus($plan['id'], 'Cancelled');
    $before = $this->getMembershipRecords($membershipID)['membership'];

    $this->payOnline($plan['contribution_ids'][0]);

    $this->assertPaymentRecorded($plan['contribution_ids'][0]);
    $this->assertEquals($before, $this->getMembershipRecords($membershipID)['membership']);
    $this->assertEquals('Cancelled', $this->getPlanStatus($plan['id']));
    $this->assertCount(1, $this->getLatePaymentActivities($plan['contribution_ids'][0]));
  }

  public function testCancelledMembershipOnLivePlanStaysAsItIs(): void {
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    $membershipID = $plan['membership_ids'][0];
    $this->endMembership($membershipID);
    $before = $this->getMembershipRecords($membershipID)['membership'];

    $this->payOnline($plan['contribution_ids'][0]);

    $this->assertPaymentRecorded($plan['contribution_ids'][0]);
    $this->assertEquals($before, $this->getMembershipRecords($membershipID)['membership']);
    $this->assertCount(1, $this->getLatePaymentActivities($plan['contribution_ids'][0]));
  }

  public function testCancelledRegistrationStaysCancelled(): void {
    $contributionID = $this->createUnpaidContribution([$this->createMembership('+2 months')]);
    $participantID = $this->createRegistration($contributionID);

    $this->payOnline($contributionID);

    $this->assertPaymentRecorded($contributionID);
    $this->assertEquals('Cancelled', $this->getRegistrationStatus($participantID));
    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * Someone signs up, chooses to pay later and then pays with the link in their
   * invoice.
   */
  public function testPendingMembershipStartsWhenItsInvoiceIsPaid(): void {
    $membership = $this->createMembership('+1 month', ['status_id' => 'Pending', 'skipStatusCal' => 1]);
    $contributionID = $this->createUnpaidContribution([$membership]);

    $this->payOnline($contributionID);

    $this->assertPaymentRecorded($contributionID);
    $this->assertContains($this->getMembership($membership['id'])['status_id:name'], ['New', 'Current']);
    $this->assertCount(0, $this->getLatePaymentActivities($contributionID));
  }

  public function testInvoiceOfLiveMembershipIsPaidAsBefore(): void {
    $before = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);

    $this->payOnline($contributionID);

    $this->assertOneTermAdded($before);
    $this->assertCount(0, $this->getLatePaymentActivities($contributionID));
  }

  /**
   * Pays an existing contribution on a contribution page.
   */
  private function payOnline(int $contributionID): void {
    $contribution = $this->getContribution($contributionID);
    CRM_Core_Session::singleton()->set('userID', $contribution['contact_id']);
    // Core's form warns about values that Pay Online doesn't have, such as the
    // chosen price. PHPUnit would turn that into an exception.
    set_error_handler(fn($number, $message, $file) => str_contains($file, '/CRM/Contribute/Form/'), E_WARNING);
    $wrapper = $this->getTestForm('CRM_Contribute_Form_Contribution_Main', [
      'id' => $this->getContributionPageID(),
      'payment_processor_id' => $this->ids['PaymentProcessor']['dummy'],
      'email-5' => 'member@example.org',
      'credit_card_number' => '4111111111111111',
      'cvv2' => '123',
      'credit_card_exp_date' => ['M' => 12, 'Y' => date('Y', strtotime('+2 years'))],
      'credit_card_type' => 'Visa',
    ], ['id' => $this->getContributionPageID(), 'ccid' => $contributionID])
      ->addSubsequentForm('CRM_Contribute_Form_Contribution_Confirm')
      ->processForm();
    $subsequentForms = (new ReflectionProperty($wrapper, 'subsequentForms'))->getValue($wrapper);
    $subsequentForms['Confirm']->postProcessHook();
    restore_error_handler();
  }

}
