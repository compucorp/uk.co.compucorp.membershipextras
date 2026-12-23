<?php

/**
 * @group headless
 */
class CRM_MembershipExtras_Page_EditContributionRecurLineItemsTest extends BaseHeadlessTest {

  use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationTestTrait;

  public function tearDown(): void {
    unset($_REQUEST['crid'], $_GET['crid']);
  }

  /**
   * @dataProvider provideStatuses
   */
  public function testCurrentPeriodOfAPlanWithOneInstalment(?string $status, int $expectedLines) {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()], ['frequency' => 'Yearly']);
    CRM_Core_DAO::executeQuery("UPDATE membershipextras_subscription_line SET end_date = NOW() WHERE contribution_recur_id = {$planID}");
    $this->setPlanStatus($planID, $status);

    $this->assertCount($expectedLines, $this->getCurrentLines($planID));
  }

  public function provideStatuses(): array {
    return [
      'lines of previous years are hidden' => ['In Progress', 0],
      'plan without a status' => [NULL, 0],
      'lines of a cancelled plan are shown' => ['Cancelled', 1],
    ];
  }

  public function testLinesOfEarlierYearsOfACancelledPlanAreHidden() {
    [$planID] = $this->createRenewedAnnualPlan($this->createContact(), $this->createMembershipType(), $this->createMembershipType('Student Member'));
    $linesBefore = $this->getCurrentLines($planID);
    $this->assertCount(1, $linesBefore);
    CRM_Core_DAO::executeQuery("UPDATE membershipextras_subscription_line SET end_date = NOW() WHERE contribution_recur_id = {$planID} AND end_date IS NULL");
    $this->setPlanStatus($planID, 'Cancelled');

    $this->assertSame(array_column($linesBefore, 'id'), array_column($this->getCurrentLines($planID), 'id'));
  }

  private function getCurrentLines(int $planID): array {
    $_REQUEST['crid'] = $_GET['crid'] = $planID;
    $page = new CRM_MembershipExtras_Page_EditContributionRecurLineItems();
    $method = new ReflectionMethod($page, 'getCurrentPeriodLineItems');
    $method->setAccessible(TRUE);

    return $method->invoke($page);
  }

}
