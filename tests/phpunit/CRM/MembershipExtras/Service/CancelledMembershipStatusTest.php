<?php

use CRM_MembershipExtras_Service_CancelledMembershipStatus as CancelledMembershipStatus;
use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;

/**
 * The statuses that count as cancelled, and what a status that a client added
 * does.
 *
 * @group headless
 */
class CRM_MembershipExtras_Service_CancelledMembershipStatusTest extends CRM_MembershipExtras_Hook_Config_CancelledMembershipTestHelper {

  public function testInstallChoosesCancelledAndDeceased(): void {
    $this->assertEquals(
      $this->getStatusIDs('Cancelled', 'Deceased'),
      Civi::settings()->get('membershipextras_paymentplan_cancelled_statuses')
    );
    $this->assertEquals($this->getStatusIDs('Cancelled', 'Deceased'), CancelledMembershipStatus::getIDs());
  }

  /**
   * The settings form saves strings.
   */
  public function testChosenStatusesAreUsed(): void {
    $statusIDs = $this->getStatusIDs('Cancelled', 'Grace');
    Civi::settings()->set(CancelledMembershipStatus::SETTING, array_map('strval', $statusIDs));

    $this->assertSame($statusIDs, CancelledMembershipStatus::getIDs());
    $this->assertTrue(CancelledMembershipStatus::includes($this->getStatusIDs('Grace')[0]));
    $this->assertFalse(CancelledMembershipStatus::includes($this->getStatusIDs('Deceased')[0]));
  }

  /**
   * @dataProvider getEmptyValues
   */
  public function testEmptySettingFallsBackAndLogsWarningOnce($value): void {
    Civi::settings()->set(CancelledMembershipStatus::SETTING, $value);
    $log = $this->markLog();

    $this->assertEquals($this->getStatusIDs('Cancelled', 'Deceased'), CancelledMembershipStatus::getIDs());
    CancelledMembershipStatus::getIDs();

    $this->assertEquals(1, substr_count($this->getLogSince($log), 'so Cancelled and Deceased are used'));
  }

  public function getEmptyValues(): array {
    return ['never saved' => [NULL], 'nothing selected' => [[]], 'empty option selected' => [['']], 'empty text' => ['']];
  }

  public function testSavingTheDefaultKeepsTheChoiceOfStaff(): void {
    $statusIDs = $this->getStatusIDs('Cancelled', 'Grace');
    Civi::settings()->set(CancelledMembershipStatus::SETTING, $statusIDs);

    CancelledMembershipStatus::saveDefault();

    $this->assertEquals($statusIDs, Civi::settings()->get(CancelledMembershipStatus::SETTING));
  }

  /**
   * DTA has its own status, "Cancelled (D&TA)".
   *
   * @dataProvider getPaymentRoutes
   */
  public function testLatePaymentWithStatusThatClientAdded(string $route): void {
    $statusID = $this->addClientStatus();
    $kept = $this->createMembership('+1 month');
    $contributionID = $this->createUnpaidContribution([$kept]);
    $this->endMembership($kept['id'], 'Cancelled_DTA');
    $before = $this->getMembershipRecords($kept['id']);
    Civi::settings()->set(CancelledMembershipStatus::SETTING, array_merge($this->getStatusIDs('Cancelled', 'Deceased'), [$statusID]));

    $this->payLate($contributionID, $route);

    $this->assertEquals($before, $this->getMembershipRecords($kept['id']));
    $this->assertCount(1, $this->getLatePaymentActivities($contributionID));
  }

  public function testRenewalAfterCancellationWithStatusThatClientAdded(): void {
    $statusID = $this->addClientStatus();
    Civi::settings()->set(CancelledMembershipStatus::SETTING, array_merge($this->getStatusIDs('Cancelled', 'Deceased'), [$statusID]));
    $before = $this->createMembership('+1 month');
    $this->endMembership($before['id'], 'Cancelled_DTA');
    $contributionID = $this->createUnpaidContribution([$before]);
    MembershipTermFlag::createForContribution($contributionID, $before['id'], MembershipTermFlag::SOURCE_WEBFORM);
    $this->assertEquals('1', CRM_Core_DAO::singleValueQuery('SELECT is_rejoin FROM membershipextras_term_flag WHERE membership_id = ' . $before['id']));

    $this->payLate($contributionID);

    $this->assertOneTermAdded($before);
    $this->assertEquals('Current', $this->getMembership($before['id'])['status_id:name']);
  }

  private function getStatusIDs(string ...$names): array {
    $statusIDs = array_map(fn($name) => CRM_Core_PseudoConstant::getKey('CRM_Member_BAO_Membership', 'status_id', $name), $names);
    sort($statusIDs);

    return $statusIDs;
  }

}
