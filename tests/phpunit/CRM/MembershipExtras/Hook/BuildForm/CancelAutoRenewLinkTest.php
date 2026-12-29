<?php

use Civi\Test\FormWrapper;

/**
 * @group headless
 */
class CRM_MembershipExtras_Hook_BuildForm_CancelAutoRenewLinkTest extends BaseHeadlessTest {

  use Civi\Test\FormTrait;
  use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationTestTrait;

  private const EDIT = ['CRM_Member_Form_Membership', 'update'];

  private const RENEW = ['CRM_Member_Form_MembershipRenewal', 'renew'];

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

  /**
   * @dataProvider provideForms
   */
  public function testActivePlanOpensTheCancelForm(array $form): void {
    [$contactID, $membershipID, $planID] = $this->createMembershipOnPlan('In Progress');

    $this->assertLinksTo("civicrm/recurring-contribution/cancel&reset=1&crid={$planID}&cid={$contactID}", $this->getLink($form, $contactID, $membershipID));
  }

  /**
   * @dataProvider provideForms
   */
  public function testPlanPaidInFullOpensItsLines(array $form): void {
    [$contactID, $membershipID, $planID] = $this->createMembershipOnPlan('Completed');

    $this->assertLinksTo("civicrm/recurring-contribution/edit-lineitems&reset=1&crid={$planID}&cid={$contactID}", $this->getLink($form, $contactID, $membershipID));
  }

  public function provideForms(): array {
    return [
      'Edit Membership' => [self::EDIT],
      'Renew Membership' => [self::RENEW],
    ];
  }

  public function testNoLinkWhenAutoRenewIsAlreadyOff(): void {
    [$contactID, $membershipID, $planID] = $this->createMembershipOnPlan('Completed');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET auto_renew = 0 WHERE id = {$planID}");

    $this->assertNull($this->getLink(self::EDIT, $contactID, $membershipID));
  }

  public function testRecurringContributionThatIsNotAPlanOpensTheCancelForm(): void {
    [$contactID, $membershipID] = $this->createMembershipOnPlan('In Progress');
    $recurID = $this->createRecurringContribution($contactID);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$recurID} WHERE id = {$membershipID}");

    $this->assertLinksTo("civicrm/recurring-contribution/cancel&reset=1&crid={$recurID}&cid={$contactID}", $this->getLink(self::EDIT, $contactID, $membershipID));
  }

  /**
   * For example Stripe, which our form can't cancel.
   */
  public function testOtherProcessorsKeepThePageOfCiviCRM(): void {
    [$contactID, $membershipID, $planID] = $this->createMembershipOnPlan('In Progress');
    $this->useUnsupportedProcessor($planID);

    $this->assertLinksTo("civicrm/contribute/unsubscribe&reset=1&mid={$membershipID}", $this->getLink(self::EDIT, $contactID, $membershipID));
  }

  public function testNoLinkForAMembershipThatIsNotOnAPlan(): void {
    [$contactID, $membershipID] = $this->createMembershipOnPlan('In Progress');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = NULL WHERE id = {$membershipID}");

    $this->assertEmpty($this->getLink(self::EDIT, $contactID, $membershipID));
  }

  private function assertLinksTo(string $expected, ?string $link): void {
    $this->assertStringContainsString($expected, str_replace(['&amp;', '?'], '&', (string) $link));
  }

  /**
   * Opens the real form, and gets the address of its "Cancel auto-renew" link.
   */
  private function getLink(array $form, int $contactID, int $membershipID): ?string {
    CRM_Core_Smarty::singleton()->assign('cancelAutoRenew', NULL);

    return $this->getTestForm($form[0], [], ['action' => $form[1], 'id' => $membershipID, 'cid' => $contactID, 'reset' => 1])
      ->processForm(FormWrapper::BUILT)
      ->getTemplateVariables()['cancelAutoRenew'] ?? NULL;
  }

  /**
   * @return int[]
   *   The contact, the membership and the plan.
   */
  private function createMembershipOnPlan(string $status): array {
    $contactID = $this->createContact();
    $planID = $this->createPlan($contactID, [$this->createMembershipType()]);
    $this->setPlanStatus($planID, $status);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET auto_renew = 1 WHERE id = {$planID}");

    return [$contactID, $this->getMembershipIDsOnPlan($planID)[0], $planID];
  }

  private function useUnsupportedProcessor(int $recurID): void {
    $processorID = \Civi\Api4\PaymentProcessor::create(FALSE)
      ->addValue('payment_processor_type_id:name', 'Dummy')
      ->addValue('name', 'other_processor')
      ->addValue('is_test', FALSE)
      ->execute()
      ->single()['id'];
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET payment_processor_id = {$processorID} WHERE id = {$recurID}");
  }

}
