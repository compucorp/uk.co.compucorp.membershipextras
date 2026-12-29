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
  private $hasMandate = FALSE;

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
    $usage['has_mandate'] = $this->hasMandate;
    $usage['has_subscription'] = $this->provider === 'gocardless';
  }

  public function hook_membershipextras_preRecurContributionCancellation($recurContribution, $isPaymentPlan, &$isProcessed) {
    $isProcessed = $this->isProcessed;
  }

  /**
   * @dataProvider provideTitles
   */
  public function testTitle(string $record, string $expected): void {
    $contactID = $this->createContact();
    $recurID = $record === 'plan' ? $this->createPlan($contactID, [$this->createMembershipType()]) : $this->createRecurringContribution($contactID);

    $this->openForm($recurID);

    $this->assertSame("{$expected} #{$recurID}", CRM_Utils_System::$title);
  }

  public function provideTitles(): array {
    return [
      'plan' => ['plan', 'Cancel Payment Plan'],
      'donation' => ['donation', 'Cancel Recurring Contribution'],
    ];
  }

  /**
   * @dataProvider providePermissions
   */
  public function testBothPermissionsAreNeeded(array $permissions, bool $isAllowed): void {
    CRM_Core_Menu::store(FALSE);
    $item = CRM_Core_Menu::get('civicrm/recurring-contribution/cancel');
    CRM_Core_Config::singleton()->userPermissionClass->permissions = $permissions;

    $this->assertSame($isAllowed, (bool) CRM_Core_Permission::checkMenuItem($item));
  }

  public function providePermissions(): array {
    return [
      'both' => [['access CiviCRM', 'edit contributions', 'edit memberships'], TRUE],
      'only contributions' => [['access CiviCRM', 'edit contributions'], FALSE],
      'only memberships' => [['access CiviCRM', 'edit memberships'], FALSE],
    ];
  }

  /**
   * The whole page, as staff see it.
   */
  public function testPageShowsEverythingInOrder(): void {
    [$planID, , , $employeeID] = $this->createPlanWithInheritedMembership();
    $statusID = $this->getStatusID('CRM_Contribute_BAO_Contribution', 'contribution_status_id', 'Failed');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET contribution_status_id = {$statusID} WHERE contribution_recur_id = {$planID} ORDER BY id LIMIT 1");
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contact SET display_name = 'Tom <b>& Co</b>' WHERE id = {$employeeID}");

    $page = $this->getPage($this->openForm($planID));

    $previous = 0;
    $texts = [
      'Cancelling this payment plan sets it to Cancelled. Nothing is sent to a payment provider.',
      'Linked memberships',
      'Corporate Member</td>',
      'Corporate Member (Tom &lt;b&gt;&amp; Co&lt;/b&gt;, inherited)</td>',
      'Why do you want to cancel the plan?',
      'The member is leaving',
      'The member will pay another way',
      'When should the memberships end?',
      'Keep the current end dates',
      'What would you like to do with the unpaid instalments?',
      '11 on this plan',
      'One Failed instalment will not be changed. It stays for you to deal with.',
      'On confirm',
      "Plan #{$planID} set to Cancelled, auto-renew off",
      '2 memberships (1 on another contact) set to Cancelled',
      'Activity recorded on Acme and Tom &lt;b&gt;&amp; Co&lt;/b&gt;',
      'Cancel payment plan',
    ];
    foreach ($texts as $text) {
      $position = strpos($page, $text, $previous);
      $this->assertNotFalse($position, "'{$text}' is not on the page, or not in this place");
      $previous = $position;
    }
    $this->assertStringNotContainsString('<b>& Co', $page);
    $this->assertMatchesRegularExpression('~<li [^>]*style="display: none;">Reason recorded: The member will pay another way</li>~', $page);
  }

  public function testPageOfAnOldPeriod(): void {
    [$oldPlanID, $newPlanID] = $this->createRenewedPlan($this->createContact(), $this->createMembershipType());
    $this->provider = 'manual_direct_debit';
    $this->hasMandate = TRUE;

    $page = $this->getPage($this->openForm($oldPlanID));

    $this->assertStringContainsString("The memberships are now paid through plan #{$newPlanID}, which is not affected.", $page);
    $this->assertMatchesRegularExpression('~<div class="help membershipextras-cancel-leave-note">.*These instalments stay Pending, but you can no longer add them to a Direct Debit batch~s', $page);
    foreach (['Linked memberships', 'Why do you want', 'When should the membership', 'messages warning'] as $text) {
      $this->assertStringNotContainsString($text, $page);
    }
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

    $this->assertSame("Recurring contribution #{$recurID} is {$status}, so it cannot be cancelled.", $this->getRefusal($recurID));
  }

  public function testRecordThatDoesNotExistIsRefused(): void {
    $this->assertSame('Recurring contribution #999999 was not found.', $this->getRefusal(999999));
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

    $this->assertStringEndsWith('the extension of its payment processor does not support it.', $this->getRefusal($planID));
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

  /**
   * For example, the job has renewed the plan while the form was open. Then it
   * is an old period, and cancelling it would leave the memberships alone.
   */
  public function testNothingChangesWhenTheMembershipsHaveMovedToANewerPlan(): void {
    $contactID = $this->createContact();
    $type = $this->createMembershipType();
    $planID = $this->createPlan($contactID, [$type]);
    $wrapper = $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'pending_instalments' => 'cancel'], FormWrapper::VALIDATED);
    $this->createPlan($contactID, [$type]);
    CRM_MembershipExtras_Helper_LatestPaymentPlan::set($planID, FALSE);

    $wrapper->postProcess();

    $this->assertSame('In Progress', $this->getRecurStatus($planID));
    $this->assertSame(['Pending' => 12], $this->countContributions($planID));
    $status = $this->getLastStatus();
    $this->assertSame('error', $status['type']);
    $this->assertStringStartsWith("Nothing was changed: the memberships of #{$planID} have changed since you opened the form.", $status['text']);
  }

  /**
   * On a page of its own, the form would be shown again with its button.
   */
  public function testGoesToTheContactAfterCancelling(): void {
    $contactID = $this->createContact();
    $planID = $this->createPlan($contactID, [$this->createMembershipType()]);

    $wrapper = $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'pending_instalments' => 'cancel'], FormWrapper::VALIDATED);
    $wrapper->postProcess();

    $destination = $this->getForm($wrapper)->controller->getDestination();
    $this->assertStringContainsString('civicrm/contact/view', $destination);
    $this->assertStringEndsWith("reset=1&cid={$contactID}&selectedChild=contribute", $destination);
  }

  public function testNothingChangesWhenAColleagueWasFirst(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $wrapper = $this->openForm($planID, ['cancel_reason' => 'member_leaving', 'pending_instalments' => 'cancel'], FormWrapper::VALIDATED);
    $this->setPlanStatus($planID, 'Cancelled');

    $wrapper->postProcess();

    $this->assertSame(['Pending' => 12], $this->countContributions($planID));
    $this->assertSame('Nothing was changed: It is already Cancelled.', $this->getLastStatus()['text']);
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

  public function testUnknownReasonIsAnError(): void {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);

    $errors = $this->openForm($planID, ['cancel_reason' => 'something_else'], FormWrapper::VALIDATED)->getValidationOutput();

    $this->assertSame(['cancel_reason' => 'Choose one of the reasons.'], $errors);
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
    ])->processForm($state);
  }

  /**
   * Opens a form that can't be opened, and gets the message shown instead.
   */
  private function getRefusal(int $recurID): string {
    try {
      $this->openForm($recurID);
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
      return $this->getLastStatus()['text'];
    }

    $this->fail('The form should not open');
  }

  /**
   * Gets the HTML of the form, with runs of white space made one space.
   */
  private function getPage(FormWrapper $wrapper): string {
    $smarty = CRM_Core_Smarty::singleton();
    $smarty->pushScope($wrapper->getTemplateVariables() + ['form' => NULL]);
    $smarty->assign('form', $this->getForm($wrapper)->toSmarty());
    $page = $smarty->fetch('CRM/MembershipExtras/Form/RecurringContribution/Cancel.tpl');
    $smarty->popScope();

    return preg_replace('/\s+/', ' ', $page);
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
