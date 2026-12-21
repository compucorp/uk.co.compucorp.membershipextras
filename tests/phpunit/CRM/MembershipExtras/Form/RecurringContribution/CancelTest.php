<?php

use Civi\Test\FormWrapper;

/**
 * @group headless
 */
class CRM_MembershipExtras_Form_RecurringContribution_CancelTest extends BaseHeadlessTest implements \Civi\Test\HookInterface {

  use Civi\Test\FormTrait;
  use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationTestTrait;

  /**
   * @var array
   */
  private $originalGlobals;

  /**
   * What the payment provider answers when asked to cancel.
   *
   * @var bool|null
   */
  private $isProcessed;

  public function setUp(): void {
    parent::setUp();
    $this->originalGlobals = [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? NULL];
    CRM_Core_Session::singleton()->getStatus(TRUE);
  }

  public function hook_membershipextras_preRecurContributionCancellation($recurContribution, $isPaymentPlan, &$isProcessed) {
    $isProcessed = $this->isProcessed;
  }

  public function tearDown(): void {
    [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD']] = $this->originalGlobals;
    parent::tearDown();
  }

  /**
   * @dataProvider provideInactiveStatuses
   */
  public function testInactiveRecordIsRefused(string $status): void {
    $recurID = $this->createRecurringContribution($this->createContact());
    $this->setPlanStatus($recurID, $status);

    $this->expectException(CRM_Core_Exception_PrematureExitException::class);
    $this->openForm($recurID);
  }

  public function provideInactiveStatuses(): array {
    return [['Cancelled'], ['Completed'], ['Failed']];
  }

  public function testRecordWithoutAStatusCanBeCancelled(): void {
    $recurID = $this->createRecurringContribution($this->createContact());
    $this->setPlanStatus($recurID, NULL);

    $this->assertInstanceOf(FormWrapper::class, $this->openForm($recurID));
  }

  public function testSubmittingCancelsThePlan(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];

    $this->openForm($planID, ['cancel_memberships' => 1, 'cancel_pending_installments' => 1], FormWrapper::SUBMITTED);

    $this->assertSame('Cancelled', $this->getRecurStatus($planID));
    $this->assertSame('Cancelled', $this->getMembershipStatus($membershipID));
    $this->assertSame(['Cancelled' => 12], $this->countContributions($planID));
    $this->assertSame('success', $this->getLastStatus()['type']);
  }

  public function testNothingChangesWhenTheProviderRefuses(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $this->usePaymentProvider($planID);
    $this->isProcessed = FALSE;

    $this->openForm($planID, ['cancel_memberships' => 1, 'cancel_pending_installments' => 1], FormWrapper::SUBMITTED);

    $this->assertSame('In Progress', $this->getRecurStatus($planID));
    $this->assertNotSame('Cancelled', $this->getMembershipStatus($membershipID));
    $this->assertSame(['Pending' => 12], $this->countContributions($planID));
    $status = $this->getLastStatus();
    $this->assertSame('error', $status['type']);
    $this->assertStringStartsWith('Nothing was changed', $status['text']);
  }

  private function openForm(int $recurID, array $values = [], int $state = FormWrapper::BUILT): FormWrapper {
    $contactID = (int) CRM_Core_DAO::getFieldValue('CRM_Contribute_DAO_ContributionRecur', $recurID, 'contact_id');

    return $this->getTestForm('CRM_MembershipExtras_Form_RecurringContribution_Cancel', $values, [
      'crid' => $recurID,
      'cid' => $contactID,
      // The form posts this, so that the status isn't worked out again.
      'force_cancellation' => 1,
    ])->processForm($state);
  }

  private function usePaymentProvider(int $recurID): void {
    $processorID = (int) civicrm_api3('PaymentProcessor', 'create', [
      'name' => 'Not Manual',
      'payment_processor_type_id' => 'Dummy',
      'class_name' => 'Payment_Dummy',
      'financial_account_id' => $this->getFinancialAccountID('Deposit Bank Account'),
      'is_recur' => 1,
      'domain_id' => 1,
    ])['id'];
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET payment_processor_id = {$processorID} WHERE id = {$recurID}");
  }

  private function getRecurStatus(int $recurID): string {
    return \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('id', '=', $recurID)
      ->execute()
      ->single()['contribution_status_id:name'];
  }

  private function getMembershipStatus(int $membershipID): string {
    return \Civi\Api4\Membership::get(FALSE)
      ->addSelect('status_id:name')
      ->addWhere('id', '=', $membershipID)
      ->execute()
      ->single()['status_id:name'];
  }

  private function countContributions(int $recurID): array {
    return array_count_values((array) \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('contribution_recur_id', '=', $recurID)
      ->execute()
      ->column('contribution_status_id:name'));
  }

  private function getLastStatus(): array {
    $statuses = CRM_Core_Session::singleton()->getStatus(TRUE);

    return end($statuses);
  }

}
