<?php

use CRM_MembershipExtras_Service_CancelledMembershipStatus as CancelledMembershipStatus;

/**
 * @group headless
 */
class CRM_MembershipExtras_Form_PaymentPlanSettingsTest extends BaseHeadlessTest {

  use Civi\Test\FormTrait;

  /**
   * @var array
   */
  private $originalGlobals;

  public function setUp(): void {
    parent::setUp();
    $this->originalGlobals = [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? NULL];
  }

  public function tearDown(): void {
    [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD']] = $this->originalGlobals;
    parent::tearDown();
  }

  public function testStaffCanChooseCancelledStatuses(): void {
    $resignedID = $this->createStatus('Resigned');
    $cancelledID = CRM_Core_PseudoConstant::getKey('CRM_Member_BAO_Membership', 'status_id', 'Cancelled');

    $this->submit([CancelledMembershipStatus::SETTING => [$resignedID, $cancelledID]]);

    $this->assertEqualsCanonicalizing([$resignedID, $cancelledID], CancelledMembershipStatus::getIDs());
  }

  /**
   * With Expired, for example, a member who pays a renewal after the end date
   * would get nothing for it.
   */
  public function testStatusesFromDatesAreNotOffered(): void {
    $this->createStatus('Resigned');

    $labels = array_values(CancelledMembershipStatus::getOptions());

    $this->assertEqualsCanonicalizing(['Cancelled', 'Deceased', 'Resigned'], $labels);
  }

  /**
   * The browser sends nothing for a list without a selection.
   */
  public function testClearedStatusesAreSavedAsEmpty(): void {
    $daysToRenewInAdvance = 5;

    $this->submit(['membershipextras_paymentplan_days_to_renew_in_advance' => $daysToRenewInAdvance]);

    $this->assertEmpty(Civi::settings()->get(CancelledMembershipStatus::SETTING));
    $this->assertEquals($daysToRenewInAdvance, Civi::settings()->get('membershipextras_paymentplan_days_to_renew_in_advance'));
  }

  private function createStatus(string $name): int {
    return (int) \Civi\Api4\MembershipStatus::create(FALSE)
      ->setValues(['name' => $name, 'label' => $name, 'is_current_member' => FALSE, 'is_admin' => TRUE, 'is_active' => TRUE])
      ->execute()
      ->single()['id'];
  }

  private function submit(array $values): void {
    $processorID = civicrm_api3('PaymentProcessor', 'getvalue', ['name' => 'Offline Recurring Contribution', 'is_test' => 0, 'return' => 'id']);
    $this->getTestForm('CRM_MembershipExtras_Form_PaymentPlanSettings', $values + [
      'membershipextras_paymentplan_default_processor' => $processorID,
    ])->processForm();
  }

}
