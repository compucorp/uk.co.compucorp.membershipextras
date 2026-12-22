<?php

use CRM_MembershipExtras_Job_OfflineAutoRenewal_MultipleInstalmentPlan as MultipleInstalmentRenewalJob;
use CRM_MembershipExtras_Job_OfflineAutoRenewal_SingleInstalmentPlan as SingleInstalmentRenewalJob;
use CRM_MembershipExtras_Test_Fabricator_Contact as ContactFabricator;

/**
 * The renewal job, and memberships that are inherited from the one on the plan.
 *
 * @group headless
 */
class CRM_MembershipExtras_Job_OfflineAutoRenewal_InheritedMembershipRenewalTest extends CRM_MembershipExtras_Hook_Config_CancelledMembershipTestHelper {

  /**
   * APIv3 returns 25 rows when no limit is given.
   */
  private const MORE_THAN_API_DEFAULT_LIMIT = 27;

  /**
   * @var int
   */
  private $relationshipTypeID;

  public function setUp(): void {
    parent::setUp();
    Civi::settings()->set('membershipextras_paymentplan_days_to_renew_in_advance', 0);
    Civi::settings()->set('membershipextras_paymentplan_update_start_date_renewal', 0);
    // The job's queue locks a table, which commits everything before it. So the
    // plans of earlier tests can still be there.
    CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution_recur SET auto_renew = 0');

    $name = 'Part of ' . uniqid();
    $this->relationshipTypeID = (int) civicrm_api3('RelationshipType', 'create', [
      'name_a_b' => $name,
      'name_b_a' => "$name (reverse)",
    ])['id'];
  }

  public function getPlanTypes(): array {
    return [
      'several instalments' => ['Monthly', MultipleInstalmentRenewalJob::class],
      'one instalment' => ['Yearly', SingleInstalmentRenewalJob::class],
    ];
  }

  /**
   * @dataProvider getPlanTypes
   */
  public function testAllInheritedMembershipsAreRenewed(string $frequency, string $jobClass): void {
    $organisationID = $this->createOrganisation();
    for ($i = 0; $i < self::MORE_THAN_API_DEFAULT_LIMIT; $i++) {
      $this->createContactPartOf($organisationID);
    }
    $main = $this->createDueMembership($frequency, $organisationID);
    $inherited = $this->getInheritedMemberships($main['id']);
    $this->assertCount(self::MORE_THAN_API_DEFAULT_LIMIT, $inherited);

    $this->runJob($jobClass);

    $this->assertRenewedTogether($main, $inherited);
  }

  /**
   * E.g. a trust has the membership, its schools inherit it, and the teachers
   * inherit it from their school.
   *
   * @dataProvider getPlanTypes
   */
  public function testMembershipsInheritedFromInheritedOnesAreRenewed(string $frequency, string $jobClass): void {
    [$main, $second, $third, $fourth] = $this->createDueMembershipWithThreeInheritedLevels($frequency);

    $this->runJob($jobClass);

    $this->assertRenewedTogether($main, [$second, $third, $fourth]);
  }

  /**
   * @dataProvider getPlanTypes
   */
  public function testCancelledInheritedMembershipIsNotRenewed(string $frequency, string $jobClass): void {
    $organisationID = $this->createOrganisation();
    $this->createContactPartOf($organisationID);
    $this->createContactPartOf($this->createContactPartOf($organisationID));
    $main = $this->createDueMembership($frequency, $organisationID);
    [$live, $cancelled] = $this->getInheritedMemberships($main['id']);
    [$inheritedFromCancelled] = $this->getInheritedMemberships($cancelled['id']);
    $this->endMembership($cancelled['id']);
    $before = [$this->getMembershipRecords($cancelled['id']), $this->getMembershipRecords($inheritedFromCancelled['id'])];

    $this->runJob($jobClass);

    $this->assertRenewedTogether($main, [$live]);
    $this->assertEquals('Cancelled', $this->getMembership($cancelled['id'])['status_id:name']);
    $this->assertEquals($before, [$this->getMembershipRecords($cancelled['id']), $this->getMembershipRecords($inheritedFromCancelled['id'])]);
  }

  /**
   * Wrong data must not make the job run forever.
   *
   * @dataProvider getPlanTypes
   */
  public function testMembershipsThatInheritFromEachOtherAreRenewedOnce(string $frequency, string $jobClass): void {
    [$main, $second, $third, $fourth] = $this->createDueMembershipWithThreeInheritedLevels($frequency);
    CRM_Core_DAO::executeQuery('UPDATE civicrm_membership SET owner_membership_id = %1 WHERE id = %2', [
      1 => [$fourth['id'], 'Integer'],
      2 => [$main['id'], 'Integer'],
    ]);

    $this->runJob($jobClass);

    $this->assertRenewedTogether($main, [$second, $third, $fourth]);
  }

  private function createOrganisation(): int {
    return (int) ContactFabricator::fabricateOrganization()['id'];
  }

  /**
   * Creates a contact that inherits the memberships of another one.
   */
  private function createContactPartOf(int $contactID): int {
    $relatedContactID = $this->createOrganisation();
    civicrm_api3('Relationship', 'create', [
      'contact_id_a' => $relatedContactID,
      'contact_id_b' => $contactID,
      'relationship_type_id' => $this->relationshipTypeID,
    ]);

    return $relatedContactID;
  }

  /**
   * Creates a membership that ended yesterday, on an auto-renewing plan. The
   * related contacts inherit it straight away.
   */
  private function createDueMembership(string $frequency, int $contactID): array {
    $type = $this->createMembershipType([
      'relationship_type_id' => $this->relationshipTypeID,
      'relationship_direction' => 'b_a',
    ]);
    $plan = $this->createPaymentPlan('-1 year', [$type['id']], [
      'contactId' => $contactID,
      'paymentPlanFrequency' => $frequency,
    ]);

    return $this->getMembership($plan['membership_ids'][0]);
  }

  /**
   * @return array
   *   The membership on the plan, the one inherited from it, the one inherited
   *   from that, and so on.
   */
  private function createDueMembershipWithThreeInheritedLevels(string $frequency): array {
    $organisationID = $this->createOrganisation();
    $this->createContactPartOf($this->createContactPartOf($this->createContactPartOf($organisationID)));

    $memberships = [$this->createDueMembership($frequency, $organisationID)];
    for ($level = 0; $level < 3; $level++) {
      [$memberships[]] = $this->getInheritedMemberships($memberships[$level]['id']);
    }

    return $memberships;
  }

  /**
   * Gets the memberships inherited directly from the given one, oldest first.
   */
  private function getInheritedMemberships(int $membershipID): array {
    return (array) \Civi\Api4\Membership::get(FALSE)
      ->addSelect('*', 'status_id:name')
      ->addWhere('owner_membership_id', '=', $membershipID)
      ->addOrderBy('id')
      ->execute();
  }

  private function runJob(string $jobClass): void {
    $log = $this->markLog();

    (new $jobClass())->run();

    $this->assertStringNotContainsString('Failed to renew', $this->getLogSince($log));
  }

  /**
   * Checks that the inherited memberships got the same new end date, status and
   * plan as the main one.
   */
  private function assertRenewedTogether(array $main, array $inherited): void {
    $getRenewedFields = fn(array $membership) => array_intersect_key(
      $this->getMembership($membership['id']),
      array_flip(['end_date', 'status_id:name', 'contribution_recur_id'])
    );
    $this->assertEquals([$main['end_date']], array_unique(array_column($inherited, 'end_date')), 'They end together before the renewal');

    $this->assertOneTermAdded($main);
    $this->assertEquals('Current', $this->getMembership($main['id'])['status_id:name']);
    $this->assertEquals(
      array_fill_keys(array_column($inherited, 'id'), $getRenewedFields($main)),
      array_map($getRenewedFields, array_column($inherited, NULL, 'id'))
    );
  }

}
