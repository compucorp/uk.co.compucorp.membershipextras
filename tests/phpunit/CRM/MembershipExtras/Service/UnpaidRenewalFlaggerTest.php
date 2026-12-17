<?php

use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;
use CRM_MembershipExtras_Service_UnpaidRenewalFlagger as UnpaidRenewalFlagger;

/**
 * Which unpaid records get a flag when the extension is upgraded.
 *
 * The end dates come from the membership log here, because a headless site has
 * no change log.
 *
 * @group headless
 */
class CRM_MembershipExtras_Service_UnpaidRenewalFlaggerTest extends CRM_MembershipExtras_Hook_Pre_MembershipPaymentTestHelper {

  private const PAGE_SOURCE = 'Online Contribution: Renew your membership';

  /**
   * @var int
   */
  private $contributionPageID;

  public function setUp(): void {
    $this->contributionPageID = (int) civicrm_api3('ContributionPage', 'create', [
      'title' => 'Renew your membership',
      'financial_type_id' => 'Member Dues',
      'is_active' => 1,
    ])['id'];
  }

  public function testUnpaidWebformRenewalGetsFlag(): void {
    $membership = $this->createLoggedMembership('+20 days', [['-11 months', '+20 days']]);
    $contributionID = $this->createUnpaidContribution([$membership], ['receive_date' => $this->date('-10 days'), 'contribution_page_id' => $this->contributionPageID]);

    $this->assertDecision(UnpaidRenewalFlagger::FLAG, $membership);
    (new UnpaidRenewalFlagger())->run();

    $flag = $this->getFlag($membership['id']);
    $this->assertEquals('civicrm_contribution', $flag['entity_table']);
    $this->assertEquals($contributionID, $flag['entity_id']);
    $this->assertEquals('release_fill', $flag['source']);

    $this->pay($contributionID);
    $this->assertOneTermAdded($membership);
  }

  public function testUnpaidRenewFormRenewalGetsFlag(): void {
    $membership = $this->createLoggedMembership('-5 days', [['-1 year', '-5 days']]);
    $this->createUnpaidContribution([$membership], [
      'receive_date' => $this->date('-10 days'),
      'source' => 'Full Membership: Offline membership renewal (by staff@example.org)',
    ]);

    $this->assertDecision(UnpaidRenewalFlagger::FLAG, $membership);
  }

  /**
   * One flag on the plan, not one for each unpaid instalment.
   */
  public function testUnpaidWebformPlanGetsOneFlagOnPlan(): void {
    [$plan, $membership] = $this->createLoggedPlan('+20 days', [['-11 months', '+20 days']]);
    $this->setOnPlan($plan['id'], "contribution_page_id = {$this->contributionPageID}");

    (new UnpaidRenewalFlagger())->run();

    $flag = $this->getFlag($membership['id']);
    $this->assertEquals('civicrm_contribution_recur', $flag['entity_table']);
    $this->assertEquals($plan['id'], $flag['entity_id']);

    $this->pay($plan['contribution_ids'][1]);
    $this->pay($plan['contribution_ids'][0]);
    $this->assertOneTermAdded($membership);
  }

  /**
   * Running the step again changes nothing, also not for a flag that is used.
   */
  public function testRunningTwiceChangesNothing(): void {
    $membership = $this->createLoggedMembership('+20 days', [['-11 months', '+20 days']]);
    $contributionID = $this->createUnpaidContribution([$membership], ['receive_date' => $this->date('-10 days'), 'contribution_page_id' => $this->contributionPageID]);
    (new UnpaidRenewalFlagger())->run();
    $flag = $this->getFlag($membership['id']);
    (new UnpaidRenewalFlagger())->run();
    $this->assertEquals($flag, $this->getFlag($membership['id']));

    $this->pay($contributionID);
    (new UnpaidRenewalFlagger())->run();

    $this->assertNotEmpty($this->getFlag($membership['id'])['applied_date']);
  }

  /**
   * The renewal job moved the end date when it made the contribution. Pay
   * Online replaced the source of one instalment.
   */
  public function testPlanFromRenewalJobGetsNoFlag(): void {
    foreach (['Offline Autorenewal: 2026-11-01 02:00:00', 'Payment Scheme Autorenewal: 2026-11-01 02:00:00'] as $source) {
      [$plan, $membership] = $this->createLoggedPlan('+20 days', [['-11 months', '+20 days']]);
      $this->setOnPlan($plan['id'], "source = '$source', contribution_page_id = {$this->contributionPageID}");
      CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET source = 'Paid later via page ID: 1. My invoices' WHERE id = {$plan['contribution_ids'][0]}");

      $this->assertDecision(UnpaidRenewalFlagger::NO_FLAG, $membership, 'renewal job');
    }
  }

  public function testUnpaidSignUpGetsNoFlag(): void {
    $membership = $this->createLoggedMembership('+11 months', [['-10 days', '+11 months']]);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET join_date = '{$this->date('-10 days')}' WHERE id = {$membership['id']}");
    $this->createUnpaidContribution([$membership], ['receive_date' => $this->date('-10 days'), 'contribution_page_id' => $this->contributionPageID]);

    $this->assertDecision(UnpaidRenewalFlagger::NO_FLAG, $membership, 'sign-up');
  }

  /**
   * A change log that starts later and a join date from years ago don't show a
   * sign-up or a re-join, but its dates do.
   */
  public function testFullTermFromSetUpGetsNoFlag(): void {
    $membership = $this->createLoggedMembership('+1 year -11 days', [['-10 days', '+1 year -11 days']]);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET join_date = '2019-03-01' WHERE id = {$membership['id']}");
    $this->createUnpaidContribution([$membership], ['receive_date' => $this->date('-10 days'), 'contribution_page_id' => $this->contributionPageID]);

    $this->assertDecision(UnpaidRenewalFlagger::NO_FLAG, $membership, 'full term');
  }

  /**
   * Renew with a plan gave the year when the form was saved.
   */
  public function testRenewalThatGotItsTermGetsNoFlag(): void {
    $membership = $this->createLoggedMembership('+1 year +20 days', [['-11 months', '+20 days'], ['-10 days', '+1 year +20 days']]);
    $this->createUnpaidContribution([$membership], ['receive_date' => $this->date('-10 days'), 'contribution_page_id' => $this->contributionPageID]);

    $this->assertDecision(UnpaidRenewalFlagger::NO_FLAG, $membership, 'term was given');
  }

  /**
   * In summer a plan's creation date is an hour ahead of the logs, so the new
   * end date looks like the old one. Comparing with a full day before prevents
   * a wrong flag.
   */
  public function testTermGivenJustBeforePlanWasCreatedGetsNoFlag(): void {
    [$plan, $membership] = $this->createLoggedPlan('+1 year +20 days', [['-11 months', '+20 days'], ['-10 days -1 hour', '+1 year +20 days']]);
    $this->setOnPlan($plan['id'], "contribution_page_id = {$this->contributionPageID}");

    $this->assertDecision(UnpaidRenewalFlagger::NO_FLAG, $membership, 'term was given');
  }

  public function testPlanWithPaidInstalmentGetsNoFlag(): void {
    [$plan, $membership] = $this->createLoggedPlan('+20 days', [['-11 months', '+20 days']]);
    $this->setOnPlan($plan['id'], "contribution_page_id = {$this->contributionPageID}");
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET contribution_status_id = 1 WHERE id = {$plan['contribution_ids'][0]}");

    $this->assertDecision(UnpaidRenewalFlagger::NO_FLAG, $membership, 'already paid');
  }

  /**
   * A payment used to write an empty end date to the membership log, while the
   * membership kept its own.
   */
  public function testEmptyEndDatesInMembershipLogAreIgnored(): void {
    $membership = $this->createLoggedMembership('+20 days', [['-11 months', '+20 days'], ['-5 days', '+20 days']]);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership_log SET end_date = NULL WHERE membership_id = {$membership['id']} AND modified_date > '{$this->date('-1 month')}'");
    $this->createUnpaidContribution([$membership], ['receive_date' => $this->date('-10 days'), 'contribution_page_id' => $this->contributionPageID]);

    $this->assertDecision(UnpaidRenewalFlagger::FLAG, $membership);
  }

  /**
   * @dataProvider getUnclearCases
   */
  public function testUnclearCaseIsCheckedByHand(string $endDate, array $log, string $source, string $reason): void {
    $membership = $this->createLoggedMembership($endDate, $log);
    $this->createUnpaidContribution([$membership], ['receive_date' => $this->date('-10 days'), 'source' => $source]);

    $this->assertDecision(UnpaidRenewalFlagger::CHECK_BY_HAND, $membership, $reason);
    $log = $this->getCiviLogOf(fn() => (new UnpaidRenewalFlagger())->run());
    $this->assertStringContainsString("membership {$membership['id']}. ", $log, 'Staff can find it in the log');
    $this->assertCount(0, \Civi\Api4\MembershipTermFlag::get(FALSE)->addWhere('membership_id', '=', $membership['id'])->execute());
  }

  public function getUnclearCases(): array {
    $renewForm = 'Offline membership renewal (by staff)';
    return [
      'given and taken back by staff' => ['+20 days', [['-11 months', '+20 days'], ['-9 days', '+1 year +20 days'], ['-5 days', '+20 days']], $renewForm, 'changed'],
      'made shorter by staff' => ['+20 days', [['-11 months', '+6 months'], ['-5 days', '+20 days']], $renewForm, 'changed'],
      'moved by some days' => ['+20 days', [['-11 months', '+5 days'], ['-5 days', '+20 days']], $renewForm, 'changed'],
      'year given by staff months before the form was sent' => ['+1 year +20 days', [['-11 months', '+20 days'], ['-6 months', '+1 year +20 days']], $renewForm, 'More than half of its term'],
      'ended more than a year ago' => ['-14 months', [['-26 months', '-14 months']], $renewForm, 'more than a year ago'],
      'contribution added by hand' => ['+20 days', [['-11 months', '+20 days']], '', 'added by hand'],
      'imported member, the renewal is the first log entry' => ['+20 days', [['-10 days', '+20 days']], $renewForm, 'do not go back'],
      'no log at all' => ['+20 days', [], $renewForm, 'nothing to compare'],
    ];
  }

  /**
   * These are never looked at: a payment on them doesn't add a term in any
   * case.
   */
  public function testMembershipsAndPlansThatAreLeftOut(): void {
    foreach (['Pending', 'Cancelled', 'Deceased'] as $status) {
      $membership = $this->createMembership('+20 days', ['status_id' => $status, 'skipStatusCal' => 1]);
      $this->createUnpaidContribution([$membership], ['contribution_page_id' => $this->contributionPageID]);
      $this->assertNull($this->getDecision($membership['id']), $status);
    }

    [$plan, $membership] = $this->createLoggedPlan('+20 days', [['-11 months', '+20 days']]);
    $cancelled = CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', 'Cancelled');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET contribution_status_id = $cancelled WHERE id = {$plan['id']}");
    $this->assertNull($this->getDecision($membership['id']), 'Cancelled plan');
  }

  /**
   * A change log that was switched on after the renewal was set up doesn't say
   * when the membership was created, unless it has the creation itself.
   */
  public function testChangeLogThatStartsLaterIsNoProofOfSignUp(): void {
    $longStanding = $this->createLoggedMembership('+20 days', []);
    $signUp = $this->createLoggedMembership('+11 months', []);
    foreach ([$longStanding, $signUp] as $membership) {
      $this->createUnpaidContribution([$membership], ['receive_date' => $this->date('-10 days'), 'contribution_page_id' => $this->contributionPageID]);
    }
    CRM_Core_DAO::executeQuery('CREATE TABLE log_civicrm_membership (id INT, end_date DATE, log_date TIMESTAMP, log_action VARCHAR(20))');
    try {
      foreach ([[$longStanding, 'Initialization', '-3 days'], [$signUp, 'Insert', '-10 days']] as [$membership, $action, $date]) {
        CRM_Core_DAO::executeQuery("INSERT INTO log_civicrm_membership VALUES ({$membership['id']}, '{$membership['end_date']}', '{$this->date($date, 'Y-m-d H:i:s')}', '$action')");
      }

      $this->assertDecision(UnpaidRenewalFlagger::CHECK_BY_HAND, $longStanding, 'do not go back');
      $this->assertDecision(UnpaidRenewalFlagger::NO_FLAG, $signUp, 'sign-up');
    }
    finally {
      CRM_Core_DAO::executeQuery('DROP TABLE log_civicrm_membership');
    }
  }

  /**
   * The change log has the changes of the renewal job, which the membership log
   * doesn't have. It can also give a contribution's real creation date.
   */
  public function testChangeLogIsUsedWhenThereIsOne(): void {
    $givenByJob = $this->createLoggedMembership('+1 year +20 days', [['-11 months', '+20 days']]);
    $givenID = $this->createUnpaidContribution([$givenByJob], ['receive_date' => $this->date('+3 days'), 'contribution_page_id' => $this->contributionPageID]);
    $notGiven = $this->createLoggedMembership('+20 days', [['-11 months', '+20 days']]);
    $notGivenID = $this->createUnpaidContribution([$notGiven], ['receive_date' => $this->date('-2 years'), 'contribution_page_id' => $this->contributionPageID]);
    CRM_Core_DAO::executeQuery('CREATE TABLE log_civicrm_membership (id INT, end_date DATE, log_date TIMESTAMP, log_action VARCHAR(20))');
    CRM_Core_DAO::executeQuery('CREATE TABLE log_civicrm_contribution (id INT, log_date TIMESTAMP, log_action VARCHAR(20))');
    try {
      foreach ([[$givenByJob['id'], '+20 days', '-11 months', 'Initialization'], [$givenByJob['id'], '+1 year +20 days', '-10 days', 'Update'], [$notGiven['id'], '+20 days', '-11 months', 'Initialization']] as [$id, $endDate, $date, $action]) {
        CRM_Core_DAO::executeQuery("INSERT INTO log_civicrm_membership VALUES ($id, '{$this->date($endDate)}', '{$this->date($date, 'Y-m-d H:i:s')}', '$action')");
      }
      foreach ([$givenID, $notGivenID] as $id) {
        CRM_Core_DAO::executeQuery("INSERT INTO log_civicrm_contribution VALUES ($id, '{$this->date('-10 days', 'Y-m-d H:i:s')}', 'Insert')");
      }

      $this->assertDecision(UnpaidRenewalFlagger::NO_FLAG, $givenByJob, 'term was given');
      $this->assertDecision(UnpaidRenewalFlagger::FLAG, $notGiven);
    }
    finally {
      CRM_Core_DAO::executeQuery('DROP TABLE log_civicrm_membership');
      CRM_Core_DAO::executeQuery('DROP TABLE log_civicrm_contribution');
    }
  }

  public function testUpgradeStepCreatesTableAndFlags(): void {
    $membership = $this->createLoggedMembership('+20 days', [['-11 months', '+20 days']]);
    $contributionID = $this->createUnpaidContribution([$membership], ['receive_date' => $this->date('-10 days'), 'contribution_page_id' => $this->contributionPageID]);
    $paidBefore = $this->createUnpaidContribution([$this->createMembership('+1 month')]);
    $newInstall = $this->getTableDefinition();
    CRM_Core_DAO::executeQuery('DROP TABLE membershipextras_term_flag');
    Civi::$statics[MembershipTermFlag::class] = [];
    try {
      // The new code is live before the upgrade has run.
      $log = $this->getCiviLogOf(fn() => $this->pay($paidBefore));
      $this->assertStringContainsString("Contribution $paidBefore is paid before the Membership Extras upgrade", $log);
      $this->assertEquals('Completed', $this->getContribution($paidBefore)['contribution_status']);
      $this->assertEquals([], MembershipTermFlag::getPaymentPlansWaitingForPayment([1]), 'The renewal job still runs');

      // The upgrade creates the table on its own connection, so it waits for
      // the test's transaction.
      CRM_Core_DAO::executeQuery('COMMIT');
      (new CRM_MembershipExtras_Upgrader_Steps_Step0015())->apply();

      $this->assertEquals($newInstall, $this->getTableDefinition(), 'The same table as on a new site');
      $this->assertEquals($contributionID, $this->getFlag($membership['id'])['entity_id']);
      $this->assertEquals('release_fill', $this->getFlag($membership['id'])['source']);
    }
    finally {
      if (!CRM_Core_DAO::checkTableExists('membershipextras_term_flag')) {
        CRM_Core_DAO::executeQuery($newInstall);
      }
    }
  }

  private function getTableDefinition(): string {
    $table = CRM_Core_DAO::executeQuery('SHOW CREATE TABLE membershipextras_term_flag')->fetchAll()[0];

    return preg_replace('/ AUTO_INCREMENT=\d+/', '', $table['Create_Table'] ?? $table['Create Table']);
  }

  private function createLoggedMembership(string $endDate, array $log): array {
    $membership = $this->createMembership($endDate);
    $this->setMembershipLog($membership, $log);

    return $membership;
  }

  /**
   * Creates an unpaid plan that was set up ten days ago.
   */
  private function createLoggedPlan(string $endDate, array $log): array {
    $plan = $this->createPaymentPlan('-10 days', [$this->createMembershipType()['id']]);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET create_date = '{$this->date('-10 days', 'Y-m-d H:i:s')}' WHERE id = {$plan['id']}");
    civicrm_api3('Membership', 'create', ['id' => $plan['membership_ids'][0], 'end_date' => $this->date($endDate)]);
    $membership = $this->getMembership($plan['membership_ids'][0]);
    $this->setMembershipLog($membership, $log);

    return [$plan, $membership];
  }

  /**
   * Replaces the membership log.
   *
   * @param array $membership
   * @param array $log
   *   List of [date of the change, end date].
   */
  private function setMembershipLog(array $membership, array $log): void {
    CRM_Core_DAO::executeQuery("DELETE FROM civicrm_membership_log WHERE membership_id = {$membership['id']}");
    foreach ($log as [$date, $endDate]) {
      CRM_Core_DAO::executeQuery(
        "INSERT INTO civicrm_membership_log (membership_id, status_id, start_date, end_date, modified_date, membership_type_id)
         VALUES ({$membership['id']}, {$membership['status_id']}, '{$membership['start_date']}', '{$this->date($endDate)}', '{$this->date($date, 'Y-m-d H:i:s')}', {$membership['membership_type_id']})"
      );
    }
  }

  private function setOnPlan(int $planID, string $values): void {
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET $values WHERE contribution_recur_id = $planID");
  }

  private function date(string $when, string $format = 'Y-m-d'): string {
    return date($format, strtotime($when));
  }

  private function getFlag(int $membershipID): array {
    return \Civi\Api4\MembershipTermFlag::get(FALSE)->addWhere('membership_id', '=', $membershipID)->execute()->single();
  }

  private function getDecision(int $membershipID): ?array {
    foreach ((new UnpaidRenewalFlagger())->getDecisions() as $decision) {
      if ($decision['membership_id'] === $membershipID) {
        return $decision;
      }
    }

    return NULL;
  }

  private function assertDecision(string $outcome, array $membership, string $reason = ''): void {
    $decision = $this->getDecision($membership['id']);
    $this->assertNotNull($decision);
    $this->assertEquals($outcome, $decision['outcome'], $decision['reason']);
    $this->assertStringContainsString($reason, $decision['reason']);
  }

}
