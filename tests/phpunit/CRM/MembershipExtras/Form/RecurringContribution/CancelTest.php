<?php

use Civi\Test\FormWrapper;

/**
 * @group headless
 */
class CRM_MembershipExtras_Form_RecurringContribution_CancelTest extends BaseHeadlessTest {

  use Civi\Test\FormTrait;
  use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationTestTrait;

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

  private function openForm(int $recurID, array $values = [], int $state = FormWrapper::BUILT): FormWrapper {
    $contactID = (int) CRM_Core_DAO::getFieldValue('CRM_Contribute_DAO_ContributionRecur', $recurID, 'contact_id');

    return $this->getTestForm('CRM_MembershipExtras_Form_RecurringContribution_Cancel', $values, [
      'crid' => $recurID,
      'cid' => $contactID,
    ])->processForm($state);
  }

}
