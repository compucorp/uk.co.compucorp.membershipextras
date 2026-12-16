<?php

/**
 * Adding a membership on the current period tab of View/Modify Future
 * Instalments.
 *
 * @group headless
 */
class CRM_MembershipExtras_Form_RecurringContribution_AddMembershipLineItemTest extends CRM_MembershipExtras_Hook_Config_CancelledMembershipTestHelper {

  /**
   * @var array
   */
  private $originalRequest;

  public function setUp(): void {
    parent::setUp();
    $this->originalRequest = $_REQUEST;
  }

  public function tearDown(): void {
    $_REQUEST = $this->originalRequest;
    parent::tearDown();
  }

  /**
   * The instalments pay for the membership from now on, so it has to be one that
   * they can keep live.
   */
  public function testMembershipIsNewWhenOldOneIsCancelled(): void {
    $type = $this->createMembershipType();
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    $live = $this->getMembership($plan['membership_ids'][0]);
    $cancelled = $this->createMembership('+3 months', ['contact_id' => $live['contact_id'], 'membership_type_id' => $type['id']]);
    $this->endMembership($cancelled['id']);
    $before = $this->getMembershipRecords($cancelled['id']);

    $this->addToCurrentPeriod($plan['id'], $type['id'], $live['end_date']);

    $this->assertEquals($before, $this->getMembershipRecords($cancelled['id']));
    $added = $this->getMembershipsOfType($live['contact_id'], $type['id']);
    $this->assertCount(2, $added);
    $this->assertEquals($live['end_date'], $added[1]['end_date']);
    $this->assertNotEquals('Cancelled', $added[1]['status_id:name']);

    $this->payLate($plan['contribution_ids'][3]);

    $this->assertNotEquals('Cancelled', $this->getMembership($added[1]['id'])['status_id:name']);
    $this->assertCount(0, $this->getLatePaymentActivities($plan['contribution_ids'][3]));
  }

  public function testMembershipThatIsNotCancelledIsUsedAgain(): void {
    $type = $this->createMembershipType();
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id']]);
    $live = $this->getMembership($plan['membership_ids'][0]);
    $expired = $this->createMembership('-3 months', ['contact_id' => $live['contact_id'], 'membership_type_id' => $type['id']]);

    $this->addToCurrentPeriod($plan['id'], $type['id'], $live['end_date']);

    $memberships = $this->getMembershipsOfType($live['contact_id'], $type['id']);
    $this->assertCount(1, $memberships);
    $this->assertEquals($expired['id'], $memberships[0]['id']);
    $this->assertEquals($live['end_date'], $memberships[0]['end_date']);
  }

  private function addToCurrentPeriod(int $paymentPlanID, int $membershipTypeID, string $endDate): void {
    $_REQUEST['contribution_recur_id'] = $paymentPlanID;
    $_REQUEST['line_item'] = [
      'membership_type_id' => $membershipTypeID,
      'amount' => 10,
      'start_date' => date('Y-m-d'),
      'end_date' => $endDate,
      'auto_renew' => 1,
    ];
    $form = new CRM_MembershipExtras_Form_RecurringContribution_AddMembershipLineItem();
    $form->controller = new CRM_Core_Controller_Simple('CRM_MembershipExtras_Form_RecurringContribution_AddMembershipLineItem', '');
    $form->preProcess();
    $form->buildForm();
    CRM_Core_Session::singleton()->getStatus(TRUE);
    $form->postProcess();

    $errors = array_filter(CRM_Core_Session::singleton()->getStatus(TRUE) ?: [], fn($message) => $message['type'] === 'error');
    $this->assertEmpty($errors, json_encode($errors));
  }

  private function getMembershipsOfType(int $contactID, int $membershipTypeID): array {
    return (array) \Civi\Api4\Membership::get(FALSE)
      ->addSelect('*', 'status_id:name')
      ->addWhere('contact_id', '=', $contactID)
      ->addWhere('membership_type_id', '=', $membershipTypeID)
      ->addOrderBy('id')
      ->execute();
  }

}
