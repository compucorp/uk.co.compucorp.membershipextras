<?php

use CRM_MembershipExtras_Test_Fabricator_Contact as ContactFabricator;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Fabricator_Membership as MembershipFabricator;
use CRM_MembershipExtras_Test_Fabricator_Contribution as ContributionFabricator;

/**
 * Class CRM_MembershipExtras_Hook_Post_MembershipPaymentTest
 *
 * @group headless
 */
class CRM_MembershipExtras_Hook_Post_MembershipPaymentTest extends BaseHeadlessTest {

  /**
   * Ovject for the membership payment.
   *
   * @var \CRM_Member_DAO_MembershipPayment
   */
  private $membershipPayment;

  /**
   * Sets up common data for all the tests.
   *
   * @throws \CiviCRM_API3_Exception
   */
  public function setUp(): void {
    $contact = ContactFabricator::fabricate();
    $membershipType = MembershipTypeFabricator::fabricate([
      'name' => 'Test Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 120,
    ]);
    $membership = MembershipFabricator::fabricate([
      'contact_id' => $contact['id'],
      'membership_type_id' => $membershipType['id'],
      'join_date' => date('YmdHis'),
      'start_date' => date('YmdHis'),
    ]);

    $financialType = $this->getMembershipDuesFinancialType();
    $contribution = ContributionFabricator::fabricate([
      'contact_id' => $contact['id'],
      'financial_type_id' => $financialType['id'],
      'total_amount' => 120,
    ]);

    $membershipPayment = new CRM_Member_DAO_MembershipPayment();
    $membershipPayment->contribution_id = $contribution['id'];
    $membershipPayment->membership_id = $membership['id'];
    $membershipPayment->save();

    $this->membershipPayment = $membershipPayment;
  }

  public function testPostDeleteHookDoesntTriggerExceptionsWhenContributionsHaveAlreadyBeenDeleted() {
    civicrm_api3('Contribution', 'delete', [
      'id' => $this->membershipPayment->contribution_id,
    ]);

    $membershipPaymentPostHook = new CRM_MembershipExtras_Hook_Post_MembershipPayment(
      'delete',
      $this->membershipPayment->id,
      $this->membershipPayment
    );
    $membershipPaymentPostHook->postProcess();

    $this->assertTrue(TRUE);
  }

  public function testRecalculateMembershipStatusUpdatesRelatedMembershipStatuses() {
    $primaryMembershipId = $this->membershipPayment->membership_id;
    $primaryMembership = civicrm_api3('Membership', 'getsingle', [
      'id' => $primaryMembershipId,
    ]);

    $relatedContact = ContactFabricator::fabricate();
    $expectedStatus = civicrm_api3('MembershipStatus', 'calc', [
      'membership_id' => $primaryMembershipId,
    ])['id'];

    $unmatchedStatusId = $this->getNonMatchingStatusId($expectedStatus);
    $relatedMembership = MembershipFabricator::fabricate([
      'contact_id' => $relatedContact['id'],
      'membership_type_id' => $primaryMembership['membership_type_id'],
      'join_date' => $primaryMembership['join_date'],
      'start_date' => $primaryMembership['start_date'],
      'owner_membership_id' => $primaryMembershipId,
      'status_id' => $unmatchedStatusId,
    ]);

    $membershipPaymentPostHook = new CRM_MembershipExtras_Hook_Post_MembershipPayment(
      'create',
      $this->membershipPayment->id,
      $this->membershipPayment
    );
    $membershipPaymentPostHook->recalculateMembershipStatus();

    $updatedRelatedMembership = civicrm_api3('Membership', 'getsingle', [
      'id' => $relatedMembership['id'],
      'return' => ['status_id'],
    ]);

    $this->assertSame($expectedStatus, $updatedRelatedMembership['status_id']);
  }

  /**
   * A member who cancelled can come back with a new payment plan. The contacts
   * that inherited the membership come back too.
   */
  public function testInheritedMembershipComesBackWithCancelledMembership() {
    $membershipID = $this->membershipPayment->membership_id;
    $inheritedMembership = MembershipFabricator::fabricate([
      'contact_id' => ContactFabricator::fabricate()['id'],
      'membership_type_id' => civicrm_api3('Membership', 'getsingle', ['id' => $membershipID])['membership_type_id'],
      'join_date' => date('YmdHis'),
      'start_date' => date('YmdHis'),
      'owner_membership_id' => $membershipID,
    ]);
    $cancelledStatusID = CRM_Core_PseudoConstant::getKey('CRM_Member_BAO_Membership', 'status_id', 'Cancelled');
    foreach ([$membershipID, $inheritedMembership['id']] as $id) {
      CRM_Core_DAO::setFieldValue('CRM_Member_DAO_Membership', $id, 'status_id', $cancelledStatusID);
    }
    $getStatuses = fn() => \Civi\Api4\Membership::get(FALSE)
      ->addSelect('status_id:name')
      ->addWhere('id', 'IN', [$membershipID, $inheritedMembership['id']])
      ->execute()
      ->column('status_id:name');
    $this->assertEquals(['Cancelled', 'Cancelled'], $getStatuses());

    (new CRM_MembershipExtras_Hook_Post_MembershipPayment('create', $this->membershipPayment->id, $this->membershipPayment))->recalculateMembershipStatus();

    $this->assertEquals(['New', 'New'], $getStatuses());
  }

  /**
   * Obtains 'Membership Dues' financial type.
   *
   * @return array
   * @throws \CiviCRM_API3_Exception
   */
  private function getMembershipDuesFinancialType() {
    $result = civicrm_api3('FinancialType', 'get', [
      'sequential' => 1,
      'name' => 'Member Dues',
      'options' => ['limit' => 1],
    ]);

    if ($result['count'] > 0) {
      return array_shift($result['values']);
    }

    return [];
  }

  /**
   * Obtains a membership status ID that does not match the provided ID.
   *
   * @param int $excludedStatusId
   *
   * @return int
   * @throws \CiviCRM_API3_Exception
   */
  private function getNonMatchingStatusId($excludedStatusId) {
    $candidateNames = ['Pending', 'New', 'Expired'];
    foreach ($candidateNames as $candidateName) {
      $status = civicrm_api3('MembershipStatus', 'get', [
        'sequential' => 1,
        'name' => $candidateName,
        'options' => ['limit' => 1],
      ]);

      if (!empty($status['values'][0]['id']) && $status['values'][0]['id'] != $excludedStatusId) {
        return (int) $status['values'][0]['id'];
      }
    }

    $status = civicrm_api3('MembershipStatus', 'get', [
      'sequential' => 1,
      'options' => ['limit' => 1],
    ]);

    if (!empty($status['values'][0]['id']) && $status['values'][0]['id'] != $excludedStatusId) {
      return (int) $status['values'][0]['id'];
    }

    return (int) $excludedStatusId;
  }

}
