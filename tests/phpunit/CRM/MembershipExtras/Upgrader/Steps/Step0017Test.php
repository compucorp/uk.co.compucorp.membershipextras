<?php

use CRM_MembershipExtras_Service_RecurringContributionCancellation_Activity as Activity;

/**
 * @group headless
 */
class CRM_MembershipExtras_Upgrader_Steps_Step0017Test extends BaseHeadlessTest {

  public function testExistingSiteGetsTheActivityTypeOnce(): void {
    foreach ($this->getActivityTypes() as $type) {
      CRM_Core_BAO_OptionValue::deleteRecord(['id' => $type['id']]);
    }
    $this->assertCount(0, $this->getActivityTypes());

    (new CRM_MembershipExtras_Upgrader_Steps_Step0017())->apply();
    (new CRM_MembershipExtras_Upgrader_Steps_Step0017())->apply();

    $types = $this->getActivityTypes();
    $this->assertCount(1, $types);
    $this->assertSame('Payment Plan Cancelled', $types[0]['label']);
    $this->assertTrue($types[0]['is_active']);
    $this->assertTrue($types[0]['is_reserved']);
  }

  private function getActivityTypes(): array {
    return (array) \Civi\Api4\OptionValue::get(FALSE)
      ->addWhere('option_group_id:name', '=', 'activity_type')
      ->addWhere('name', '=', Activity::ACTIVITY_TYPE)
      ->execute();
  }

}
