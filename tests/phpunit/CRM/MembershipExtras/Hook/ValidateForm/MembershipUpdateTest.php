<?php

use CRM_MembershipExtras_Test_Entity_PaymentPlanMembershipOrder as PaymentPlanMembershipOrder;
use CRM_MembershipExtras_Test_Fabricator_Contact as ContactFabricator;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Fabricator_PaymentPlanOrder as PaymentPlanOrderFabricator;

/**
 * Class CRM_MembershipExtras_Hook_ValidateForm_MembershipUpdateTest
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_ValidateForm_MembershipUpdateTest extends BaseHeadlessTest {

  /**
   * @var array
   */
  private $membershipType;

  /**
   * @var array
   */
  private $otherMembershipType;

  public function setUp(): void {
    $this->membershipType = $this->createMembershipType('Full Member');
    $this->otherMembershipType = $this->createMembershipType('Student Member');
  }

  public function testMembershipTypeCanBeChangedAfterThePlanWasCancelled() {
    $errors = $this->validateTypeChange($this->createMembershipOnPlan('Cancelled'), $this->otherMembershipType['id']);

    $this->assertSame([], $errors);
  }

  /**
   * @dataProvider getPlanStatusesThatBlockTheChange
   */
  public function testMembershipTypeCannotBeChangedWhileThePlanIsNotCancelled(?string $status) {
    $errors = $this->validateTypeChange($this->createMembershipOnPlan($status), $this->otherMembershipType['id']);

    $this->assertStringContainsString('part of an ongoing payment plan', $errors['membership_type_id']);
  }

  public function getPlanStatusesThatBlockTheChange(): array {
    return [['Pending'], ['In Progress'], ['Overdue'], ['Completed'], ['Failed'], 'no status' => [NULL]];
  }

  public function testMembershipTypeCanBeChangedAfterARenewedPlanWasCancelled() {
    $contactID = $this->createContact();
    $membershipID = $this->createMembershipOnPlan('Completed', $contactID);
    $this->assertSame($membershipID, $this->createMembershipOnPlan('Cancelled', $contactID));

    $errors = $this->validateTypeChange($membershipID, $this->otherMembershipType['id']);

    $this->assertSame([], $errors);
  }

  /**
   * The member was on a plan that was cancelled, and is now on one that was
   * created before it. The last contribution is still from the cancelled plan.
   */
  public function testMembershipTypeCannotBeChangedWhenThePlanItIsOnNowIsInProgress() {
    $contactID = $this->createContact();
    $membershipID = $this->createMembershipOnPlan('In Progress', $contactID);
    $currentPlanID = $this->getPlanID($membershipID);
    $this->createMembershipOnPlan('Cancelled', $contactID);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$currentPlanID} WHERE id = {$membershipID}");

    $errors = $this->validateTypeChange($membershipID, $this->otherMembershipType['id']);

    $this->assertStringContainsString('part of an ongoing payment plan', $errors['membership_type_id']);
  }

  public function testMembershipTypeCanBeChangedAfterARecurringContributionWithoutPlanLinesWasCancelled() {
    $membershipID = $this->createMembershipOnPlan('Cancelled');
    CRM_Core_DAO::executeQuery('DELETE FROM membershipextras_subscription_line');

    $errors = $this->validateTypeChange($membershipID, $this->otherMembershipType['id']);

    $this->assertSame([], $errors);
  }

  public function testOtherChangesAreAllowedWhileThePlanIsInProgress() {
    $errors = $this->validateTypeChange($this->createMembershipOnPlan('In Progress'), $this->membershipType['id']);

    $this->assertSame([], $errors);
  }

  private function validateTypeChange(int $membershipID, int $membershipTypeID): array {
    $form = new CRM_Member_Form_Membership();
    $form->_id = $membershipID;
    $fields = ['membership_type_id' => [1, $membershipTypeID]];
    $errors = [];
    (new CRM_MembershipExtras_Hook_ValidateForm_MembershipUpdate($form, $fields, $errors))->validate();

    return $errors;
  }

  private function createContact(): int {
    return (int) ContactFabricator::fabricate()['id'];
  }

  /**
   * Creates a payment plan for a membership.
   *
   * A contact who already has the membership keeps it, and the new plan pays
   * for it from now on, as when a plan is renewed.
   */
  private function createMembershipOnPlan(?string $planStatus, ?int $contactID = NULL): int {
    $priceFieldValue = civicrm_api3('PriceFieldValue', 'get', [
      'sequential' => 1,
      'membership_type_id' => $this->membershipType['id'],
      'options' => ['limit' => 1],
    ])['values'][0];
    $order = new PaymentPlanMembershipOrder();
    $order->contactId = $contactID ?? $this->createContact();
    $order->paymentPlanFrequency = 'Monthly';
    $order->lineItems[] = [
      'entity_table' => 'civicrm_membership',
      'price_field_id' => $priceFieldValue['price_field_id'],
      'price_field_value_id' => $priceFieldValue['id'],
      'label' => $this->membershipType['name'],
      'qty' => 1,
      'unit_price' => $priceFieldValue['amount'],
      'line_total' => $priceFieldValue['amount'],
      'financial_type_id' => 'Member Dues',
    ];
    $planID = (int) PaymentPlanOrderFabricator::fabricate($order)['id'];
    $membershipID = (int) civicrm_api3('Membership', 'getvalue', ['return' => 'id', 'contact_id' => $order->contactId]);

    // With SQL, because the extension works the status out again when a plan is
    // saved. A cancellation also detaches the membership from the plan.
    $statusID = $planStatus === NULL ? 'NULL' : (int) CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $planStatus);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET contribution_status_id = {$statusID} WHERE id = {$planID}");
    if ($planStatus === 'Cancelled') {
      CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = NULL WHERE id = {$membershipID}");
    }

    return $membershipID;
  }

  private function getPlanID(int $membershipID): int {
    return (int) civicrm_api3('Membership', 'getvalue', ['return' => 'contribution_recur_id', 'id' => $membershipID]);
  }

  private function createMembershipType(string $name): array {
    return MembershipTypeFabricator::fabricate([
      'name' => $name,
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ]);
  }

}
