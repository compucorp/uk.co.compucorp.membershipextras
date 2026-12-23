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

  /**
   * The extension that says what uses the mandate, if any does.
   *
   * @var string|null
   */
  private $provider;

  /**
   * @var bool
   */
  private $isActivityRefused = FALSE;

  public function hook_civicrm_pre($op, $objectName, $id, &$params) {
    if ($this->isActivityRefused && $objectName === 'Activity') {
      throw new CRM_Core_Exception('Not <b>saved</b>.');
    }
  }

  public function setUp(): void {
    parent::setUp();
    $this->originalGlobals = [$_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_METHOD'] ?? NULL];
    CRM_Core_Session::singleton()->getStatus(TRUE);
  }

  public function hook_membershipextras_recurContributionMandateUsage($recurContribution, &$usage) {
    $usage['provider'] = $this->provider;
    $usage['has_subscription'] = $this->provider !== NULL;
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

  public function testRecordOfAProviderThatDoesNotSupportItIsRefused(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->usePaymentProvider($planID);

    $this->expectException(CRM_Core_Exception_PrematureExitException::class);
    $this->openForm($planID);
  }

  public function testSubmittingCancelsThePlan(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];

    $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'pending_instalments' => 'cancel'], FormWrapper::SUBMITTED);

    $this->assertSame('Cancelled', $this->getRecurStatus($planID));
    $this->assertSame('Cancelled', $this->getMembershipStatus($membershipID));
    $this->assertSame(['Cancelled' => 12], $this->countContributions($planID));
    $this->assertSame('success', $this->getLastStatus()['type']);
  }

  public function testNothingChangesWhenTheProviderRefuses(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $this->usePaymentProvider($planID);
    $this->provider = 'gocardless';
    $this->isProcessed = FALSE;

    $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'pending_instalments' => 'cancel'], FormWrapper::SUBMITTED);

    $this->assertSame('In Progress', $this->getRecurStatus($planID));
    $this->assertNotSame('Cancelled', $this->getMembershipStatus($membershipID));
    $this->assertSame(['Pending' => 12], $this->countContributions($planID));
    $status = $this->getLastStatus();
    $this->assertSame('error', $status['type']);
    $this->assertStringStartsWith('Nothing was changed', $status['text']);
  }

  public function testFailureAfterTheProviderHasStoppedCollecting(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->usePaymentProvider($planID);
    $this->provider = 'gocardless';
    $this->isProcessed = TRUE;
    $this->isActivityRefused = TRUE;

    $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'pending_instalments' => 'cancel'], FormWrapper::SUBMITTED);

    $this->assertSame('In Progress', $this->getRecurStatus($planID));
    $status = $this->getLastStatus();
    $this->assertSame('error', $status['type']);
    $this->assertStringStartsWith('The payment provider has stopped collecting, but nothing else was changed', $status['text']);
    $this->assertStringNotContainsString('<b>', $status['text']);
  }

  public function testReasonQuestionDefaultsToLeaving(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $form = $this->getForm($this->openForm($planID));

    $this->assertTrue($form->elementExists('cancel_reason'));
    $this->assertSame('Why do you want to cancel the plan?', $form->getElement('cancel_reason')->getLabel());
    $this->assertSame('member_leaving', $form->setDefaultValues()['cancel_reason']);
  }

  public function testReasonIsRequiredWhenThereAreMemberships(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $errors = $this->openForm($planID, ['cancel_reason' => ''], FormWrapper::VALIDATED)->getValidationOutput();

    $this->assertArrayHasKey('cancel_reason', $errors);
  }

  public function testPayingAnotherWayDetachesTheMemberships(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];

    $this->openForm($planID, ['cancel_reason' => 'pay_another_way'], FormWrapper::SUBMITTED);

    $this->assertNotSame('Cancelled', $this->getMembershipStatus($membershipID));
    $this->assertNull(CRM_Core_DAO::getFieldValue('CRM_Member_DAO_Membership', $membershipID, 'contribution_recur_id'));
  }

  public function testEndDateQuestionDefaultsToKeep(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $form = $this->getForm($this->openForm($planID));

    $this->assertTrue($form->elementExists('end_date_option'));
    $this->assertTrue($form->elementExists('end_date'));
    $this->assertSame('keep', $form->setDefaultValues()['end_date_option']);
  }

  public function testAnotherDateNeedsADate(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $errors = $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'end_date_option' => 'date', 'end_date' => ''], FormWrapper::VALIDATED)->getValidationOutput();

    $this->assertSame(['end_date' => 'Choose a date.'], $errors);
  }

  /**
   * The mandate would be cancelled before saving such a date fails.
   *
   * @dataProvider provideInvalidDates
   */
  public function testAnotherDateHasToBeADate(string $date): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $errors = $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'end_date_option' => 'date', 'end_date' => $date], FormWrapper::VALIDATED)->getValidationOutput();

    $this->assertSame(['end_date' => 'This is not a valid date.'], $errors);
  }

  public function provideInvalidDates(): array {
    return [['soon'], ['2099-02-30'], ['20990101']];
  }

  public function testNamesInAnErrorAreEscaped(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType('Gold & Silver')]);

    $errors = $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'end_date_option' => 'date', 'end_date' => '2000-01-01'], FormWrapper::VALIDATED)->getValidationOutput();

    $this->assertStringContainsString('Gold &amp; Silver', $errors['end_date']);
  }

  public function testEndDateBeforeTheStartDateIsAnError(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET start_date = '2026-06-01' WHERE id = {$membershipID}");

    $errors = $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'end_date_option' => 'date', 'end_date' => '2026-05-31'], FormWrapper::VALIDATED)->getValidationOutput();

    $this->assertStringStartsWith('The end date cannot be before the start date of Gold Member', $errors['end_date']);
  }

  public function testTodayBeforeTheStartDateIsAnError(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET start_date = '{$tomorrow}' WHERE id = {$membershipID}");

    $errors = $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'end_date_option' => 'today'], FormWrapper::VALIDATED)->getValidationOutput();

    $this->assertArrayHasKey('end_date_option', $errors);
  }

  public function testFutureDateIsAllowed(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $future = date('Y-m-d', strtotime('+1 month'));

    $errors = $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'end_date_option' => 'date', 'end_date' => $future], FormWrapper::VALIDATED)->getValidationOutput();

    $this->assertSame([], $errors);
  }

  public function testEndDateIsIgnoredWhenPayingAnotherWay(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $errors = $this->openForm($planID, ['cancel_reason' => 'pay_another_way', 'end_date_option' => 'date', 'end_date' => ''], FormWrapper::VALIDATED)->getValidationOutput();

    $this->assertSame([], $errors);
  }

  public function testSubmittingSetsTheChosenEndDate(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $endDate = (string) CRM_Core_DAO::getFieldValue('CRM_Member_DAO_Membership', $membershipID, 'end_date');
    $newEndDate = date('Y-m-d', strtotime($endDate . ' -1 day'));

    $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'end_date_option' => 'date', 'end_date' => $newEndDate], FormWrapper::SUBMITTED);

    $this->assertSame($newEndDate, CRM_Core_DAO::getFieldValue('CRM_Member_DAO_Membership', $membershipID, 'end_date'));
    $this->assertSame('Cancelled', $this->getMembershipStatus($membershipID));
  }

  public function testInstalmentsQuestionDefaultsToCancel(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $form = $this->getForm($this->openForm($planID));

    $this->assertTrue($form->elementExists('pending_instalments'));
    $this->assertSame('cancel', $form->setDefaultValues()['pending_instalments']);
  }

  public function testLeavingTheInstalmentsOpen(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'pending_instalments' => 'leave'], FormWrapper::SUBMITTED);

    $this->assertSame('Cancelled', $this->getRecurStatus($planID));
    $this->assertSame(['Pending' => 12], $this->countContributions($planID));
  }

  public function testNoInstalmentsQuestionForADonation(): void {
    $this->assertFalse($this->getForm($this->openForm($this->createRecurringContribution($this->createContact())))->elementExists('pending_instalments'));
  }

  /**
   * @dataProvider provideSubmitButtons
   */
  public function testButtons(string $record, string $submitLabel): void {
    $contactID = $this->createContact();
    $recurID = $record === 'plan' ? $this->createPlan($contactID, [$this->createMembershipType()]) : $this->createRecurringContribution($contactID);

    $buttons = $this->getForm($this->openForm($recurID))->getElement('buttons')->getElements();

    $this->assertSame([$submitLabel, 'Close'], array_map(fn($button) => trim(strip_tags($button->toHtml())), $buttons));
  }

  public function provideSubmitButtons(): array {
    return [
      'plan' => ['plan', 'Cancel payment plan'],
      'donation' => ['donation', 'Cancel recurring contribution'],
    ];
  }

  /**
   * @dataProvider provideRecordsWithoutMemberships
   */
  public function testNoReasonQuestionWithoutMemberships(string $record): void {
    $contactID = $this->createContact();
    $recurID = $record === 'donation'
      ? $this->createRecurringContribution($contactID)
      : $this->createRenewedPlan($contactID, $this->createMembershipType())[0];

    $this->assertFalse($this->getForm($this->openForm($recurID))->elementExists('cancel_reason'));
  }

  public function provideRecordsWithoutMemberships(): array {
    return [['donation'], ['old period']];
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

  /**
   * Gets the form itself, which the wrapper keeps to itself.
   */
  private function getForm(FormWrapper $wrapper): CRM_MembershipExtras_Form_RecurringContribution_Cancel {
    $property = new ReflectionProperty(FormWrapper::class, 'form');
    $property->setAccessible(TRUE);

    return $property->getValue($wrapper);
  }

  private function usePaymentProvider(int $recurID): void {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET payment_processor_id = {$this->createPaymentProvider()} WHERE id = {$recurID}");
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
