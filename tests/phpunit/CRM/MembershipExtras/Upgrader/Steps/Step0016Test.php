<?php

use CRM_MembershipExtras_Service_CancelledMembershipStatus as CancelledMembershipStatus;

/**
 * @group headless
 */
class CRM_MembershipExtras_Upgrader_Steps_Step0016Test extends CRM_MembershipExtras_Hook_Config_CancelledMembershipTestHelper {

  public function testExistingSiteGetsActivityTypeAndDefaultStatuses(): void {
    $this->deleteActivityTypes();
    Civi::settings()->revert(CancelledMembershipStatus::SETTING);

    (new CRM_MembershipExtras_Upgrader_Steps_Step0016())->apply();

    $types = $this->getActivityTypes();
    $this->assertCount(1, $types);
    $this->assertEquals('Payment received on cancelled plan', $types[0]['label']);
    $this->assertTrue($types[0]['is_active']);
    $this->assertTrue($types[0]['is_reserved']);
    $statusNames = \Civi\Api4\MembershipStatus::get(FALSE)
      ->addWhere('id', 'IN', Civi::settings()->get(CancelledMembershipStatus::SETTING))
      ->addOrderBy('name')
      ->execute()
      ->column('name');
    $this->assertEquals(['Cancelled', 'Deceased'], $statusNames);
  }

  /**
   * GoCardless creates the same activity type.
   */
  public function testActivityTypeOfGoCardlessIsUsed(): void {
    $this->deleteActivityTypes();
    $existingID = \Civi\Api4\OptionValue::create(FALSE)
      ->addValue('option_group_id.name', 'activity_type')
      ->addValue('name', self::ACTIVITY_TYPE)
      ->addValue('label', 'Label from GoCardless')
      ->execute()
      ->single()['id'];

    (new CRM_MembershipExtras_Upgrader_Steps_Step0016())->apply();

    $types = $this->getActivityTypes();
    $this->assertEquals([$existingID], array_column($types, 'id'));
    $this->assertEquals('Label from GoCardless', $types[0]['label']);
  }

  /**
   * During a release the new code runs before this step. A payment taken at
   * that moment still has to be recorded and leave the membership alone.
   *
   * @dataProvider getPaymentRoutes
   */
  public function testLatePaymentBeforeThisStepIsRecorded(string $route): void {
    $this->deleteActivityTypes();
    Civi::settings()->revert(CancelledMembershipStatus::SETTING);
    $membership = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$membership]);
    $this->endMembership($membership['id']);
    $before = $this->getMembershipRecords($membership['id']);
    $log = $this->markLog();

    $this->payLate($contributionID, $route);

    $this->assertPaymentRecorded($contributionID);
    $this->assertEquals($before, $this->getMembershipRecords($membership['id']));
    $this->assertStringContainsString("The payment of contribution $contributionID came in after a cancellation", $this->getLogSince($log));
  }

  private function getActivityTypes(): array {
    return (array) \Civi\Api4\OptionValue::get(FALSE)
      ->addWhere('option_group_id:name', '=', 'activity_type')
      ->addWhere('name', '=', self::ACTIVITY_TYPE)
      ->execute();
  }

  private function deleteActivityTypes(): void {
    foreach ($this->getActivityTypes() as $type) {
      CRM_Core_BAO_OptionValue::deleteRecord(['id' => $type['id']]);
    }
    CRM_Core_PseudoConstant::flush();
    $this->assertCount(0, $this->getActivityTypes());
  }

}
