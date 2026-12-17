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
  public function testCurrentPeriodOfAPlanWithOneInstalment(string $status, int $expectedLines) {
    $planID = $this->createPlan($this->createContact(), [$this->createMembershipType()], ['frequency' => 'Yearly']);
    CRM_Core_DAO::executeQuery("UPDATE membershipextras_subscription_line SET end_date = NOW() WHERE contribution_recur_id = {$planID}");
    $this->setPlanStatus($planID, $status);
    $_REQUEST['crid'] = $_GET['crid'] = $planID;

    $page = new CRM_MembershipExtras_Page_EditContributionRecurLineItems();
    $method = new ReflectionMethod($page, 'getCurrentPeriodLineItems');
    $method->setAccessible(TRUE);

    $this->assertCount($expectedLines, $method->invoke($page));
  }

  public function provideStatuses(): array {
    return [
      'lines of previous years are hidden' => ['In Progress', 0],
      'lines of a cancelled plan are shown' => ['Cancelled', 1],
    ];
  }

}
