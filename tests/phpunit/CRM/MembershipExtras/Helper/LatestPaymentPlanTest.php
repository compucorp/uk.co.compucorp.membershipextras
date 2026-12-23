<?php

use CRM_MembershipExtras_Helper_LatestPaymentPlan as LatestPaymentPlan;

/**
 * @group headless
 */
class CRM_MembershipExtras_Helper_LatestPaymentPlanTest extends BaseHeadlessTest {

  use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationTestTrait;

  /**
   * Fails as soon as the custom field gets another name.
   */
  public function testFieldExists() {
    $count = \Civi\Api4\CustomField::get(FALSE)
      ->selectRowCount()
      ->addWhere('custom_group_id.name', '=', LatestPaymentPlan::CUSTOM_GROUP)
      ->addWhere('name', '=', LatestPaymentPlan::CUSTOM_FIELD)
      ->execute()
      ->count();

    $this->assertSame(1, $count);
  }

  public function testTellsTheLatestPlanFromAnOldOne() {
    $recurID = $this->createPlan($this->createContact(), [$this->createMembershipType()]);
    $this->assertTrue(LatestPaymentPlan::isLatest($recurID));

    LatestPaymentPlan::set($recurID, FALSE);
    $this->assertFalse(LatestPaymentPlan::isLatest($recurID));
  }

  public function testIsNullForSomethingThatIsNotAPaymentPlan() {
    $this->assertNull(LatestPaymentPlan::isLatest($this->createRecurringContribution($this->createContact())));
  }

}
