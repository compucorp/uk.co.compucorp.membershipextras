<?php

/**
 * Removing a line on the current period tab of View/Modify Future Instalments.
 *
 * @group headless
 */
class CRM_MembershipExtras_Form_RecurringContribution_RemoveLineItemsTest extends CRM_MembershipExtras_Hook_Config_CancelledMembershipTestHelper {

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

  public function testMembershipIsTakenOffUnpaidInstalments(): void {
    $this->assertRemovedFromUnpaidInstalments(FALSE);
  }

  public function testMembershipWithAnotherTypeIsTakenOffUnpaidInstalments(): void {
    $this->assertRemovedFromUnpaidInstalments(TRUE);
  }

  private function assertRemovedFromUnpaidInstalments(bool $isTypeChanged): void {
    $plan = $this->createPaymentPlan('-2 months', [$this->createMembershipType()['id'], $this->createMembershipType()['id']]);
    $membershipID = $plan['membership_ids'][0];
    if ($isTypeChanged) {
      \Civi\Api4\Membership::update(FALSE)
        ->addWhere('id', '=', $membershipID)
        ->addValue('membership_type_id', $this->createMembershipType()['id'])
        ->execute();
    }
    $before = $this->getUnpaidInstalments($plan['id']);
    $removed = array_sum(array_column($this->getLines($membershipID, array_column($before, 'id')), 'line_total'));
    $this->assertGreaterThan(0, $removed);

    $this->remove($plan['id'], $membershipID);

    $this->assertCount(0, $this->getLines($membershipID, array_column($before, 'id')));
    $after = $this->getUnpaidInstalments($plan['id']);
    $this->assertEquals(
      array_sum(array_column($before, 'total_amount')) - $removed,
      array_sum(array_column($after, 'total_amount'))
    );
  }

  private function getUnpaidInstalments(int $paymentPlanID): array {
    return (array) \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('id', 'total_amount')
      ->addWhere('contribution_recur_id', '=', $paymentPlanID)
      ->addWhere('contribution_status_id:name', '=', 'Pending')
      ->addWhere('receive_date', '>=', date('Y-m-d'))
      ->execute();
  }

  private function getLines(int $membershipID, array $contributionIDs): array {
    return (array) \Civi\Api4\LineItem::get(FALSE)
      ->addSelect('line_total')
      ->addWhere('contribution_id', 'IN', $contributionIDs)
      ->addWhere('entity_table', '=', 'civicrm_membership')
      ->addWhere('entity_id', '=', $membershipID)
      ->execute();
  }

  private function remove(int $paymentPlanID, int $membershipID): void {
    $_REQUEST['contribution_recur_id'] = $paymentPlanID;
    $_REQUEST['line_item_id'] = CRM_Core_DAO::singleValueQuery('
      SELECT plan_line.line_item_id
      FROM membershipextras_subscription_line plan_line
      INNER JOIN civicrm_line_item line ON line.id = plan_line.line_item_id
      WHERE plan_line.contribution_recur_id = %1 AND line.entity_table = "civicrm_membership" AND line.entity_id = %2
    ', [1 => [$paymentPlanID, 'Integer'], 2 => [$membershipID, 'Integer']]);
    $form = new CRM_MembershipExtras_Form_RecurringContribution_RemoveLineItems();
    $form->controller = new CRM_Core_Controller_Simple('CRM_MembershipExtras_Form_RecurringContribution_RemoveLineItems', '');
    $form->preProcess();
    $form->buildForm();
    CRM_Core_Session::singleton()->getStatus(TRUE);
    $form->postProcess();

    $errors = array_filter(CRM_Core_Session::singleton()->getStatus(TRUE) ?: [], fn($message) => $message['type'] === 'error');
    $this->assertEmpty($errors, json_encode($errors));
  }

}
