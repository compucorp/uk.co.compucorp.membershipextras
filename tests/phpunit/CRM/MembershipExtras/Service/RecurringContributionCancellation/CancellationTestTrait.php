<?php

use CRM_MembershipExtras_Helper_LatestPaymentPlan as LatestPaymentPlan;
use CRM_MembershipExtras_Test_Fabricator_Contact as ContactFabricator;
use CRM_MembershipExtras_Test_Fabricator_Contribution as ContributionFabricator;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;
use CRM_MembershipExtras_Test_Fabricator_PaymentPlanOrder as PaymentPlanOrderFabricator;
use CRM_MembershipExtras_Test_Fabricator_RecurringContribution as RecurringContributionFabricator;

/**
 * Sets up the recurring contributions that the cancellation tests cancel.
 */
trait CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationTestTrait {

  private function createContact(string $firstName = 'Jane', string $lastName = 'Smith'): int {
    return (int) ContactFabricator::fabricate(['first_name' => $firstName, 'last_name' => $lastName])['id'];
  }

  private function createMembershipType(string $name = 'Gold Member', array $params = []): array {
    return MembershipTypeFabricator::fabricate($params + [
      'name' => $name,
      'period_type' => 'rolling',
      'minimum_fee' => 120,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ]);
  }

  /**
   * Creates a payment plan with its instalments, all Pending.
   *
   * A contact who already has a membership of the type keeps it, and the new
   * plan pays for it from now on, as when a plan is renewed.
   */
  private function createPlan(int $contactID, array $membershipTypes, array $params = []): int {
    $order = new CRM_MembershipExtras_Test_Entity_PaymentPlanMembershipOrder();
    $order->contactId = $contactID;
    $order->membershipStartDate = $params['start_date'] ?? date('Y-m-01', strtotime('-2 months'));
    $order->paymentPlanFrequency = $params['frequency'] ?? 'Monthly';
    $order->paymentProcessor = $params['processor'] ?? NULL;
    $order->membershipEndDate = $params['end_date'] ?? NULL;
    foreach ($membershipTypes as $membershipType) {
      $priceFieldValue = civicrm_api3('PriceFieldValue', 'get', [
        'sequential' => 1,
        'membership_type_id' => $membershipType['id'],
        'options' => ['limit' => 1],
      ])['values'][0];
      $order->lineItems[] = [
        'entity_table' => 'civicrm_membership',
        'price_field_id' => $priceFieldValue['price_field_id'],
        'price_field_value_id' => $priceFieldValue['id'],
        'label' => $membershipType['name'],
        'qty' => 1,
        'unit_price' => 10,
        'line_total' => 10,
        'financial_type_id' => 'Member Dues',
      ];
    }
    $recurID = (int) PaymentPlanOrderFabricator::fabricate($order)['id'];

    foreach ($this->getMembershipIDsOnPlan($recurID) as $membershipID) {
      CRM_Core_DAO::executeQuery('UPDATE civicrm_membership SET contribution_recur_id = %1 WHERE id = %2', [
        1 => [$recurID, 'Integer'],
        2 => [$membershipID, 'Integer'],
      ]);
    }
    $this->setPlanStatus($recurID, $params['status'] ?? 'In Progress');

    return $recurID;
  }

  /**
   * Creates last year's plan and this year's plan for the same membership,
   * which the renewal has extended.
   *
   * @return int[]
   *   The old plan and the latest one.
   */
  private function createRenewedPlan(int $contactID, array $membershipType, array $oldParams = [], array $newParams = []): array {
    $oldPlanID = $this->createPlan($contactID, [$membershipType], $oldParams + ['start_date' => date('Y-m-01', strtotime('-14 months'))]);
    $newPlanID = $this->createPlan($contactID, [$membershipType], $newParams);
    LatestPaymentPlan::set($oldPlanID, FALSE);
    LatestPaymentPlan::set($newPlanID, TRUE);
    $endDate = date('Y-m-d', strtotime('+9 months'));
    foreach ($this->getMembershipIDsOnPlan($newPlanID) as $membershipID) {
      CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET end_date = '{$endDate}' WHERE id = {$membershipID}");
    }

    return [$oldPlanID, $newPlanID];
  }

  /**
   * Creates an annual plan and renews it as the renewal job does, on the same
   * recurring contribution.
   *
   * @param int $contactID
   * @param array $renewingType
   * @param array $endingType
   * @param string $endDate
   *   When the old period ends. The job can renew a plan before that day.
   *
   * @return int[]
   *   The plan, the membership that renewed and the one that didn't.
   */
  private function createRenewedAnnualPlan(int $contactID, array $renewingType, array $endingType, string $endDate = '-1 day'): array {
    $planID = $this->createPlan($contactID, [$renewingType, $endingType], [
      'frequency' => 'Yearly',
      'start_date' => date('Y-m-d', strtotime("{$endDate} +1 day -1 year")),
      'end_date' => date('Y-m-d', strtotime($endDate)),
    ]);
    [$renewingID, $endingID] = $this->getMembershipIDsOnPlan($planID);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET auto_renew = 1, next_sched_contribution_date = CURDATE() WHERE id = {$planID}");
    CRM_Core_DAO::executeQuery(
      "UPDATE membershipextras_subscription_line sl JOIN civicrm_line_item li ON li.id = sl.line_item_id
          SET sl.auto_renew = (li.entity_id = {$renewingID}) WHERE sl.contribution_recur_id = {$planID}"
    );

    // Not through run(): its queue locks tables, which commits the data of the
    // test, and it also renews the plans that other tests left behind.
    $context = new CRM_Queue_TaskContext();
    $context->log = CRM_Core_Error::createDebugLogger();
    $this->assertTrue(CRM_MembershipExtras_Job_OfflineAutoRenewal_SingleInstalmentPlan::processRenewalTask($context, ['contribution_recur_id' => $planID]));

    return [$planID, $renewingID, $endingID];
  }

  /**
   * Creates a recurring contribution that is not a payment plan.
   */
  private function createRecurringContribution(int $contactID, array $params = []): int {
    $recurID = (int) RecurringContributionFabricator::fabricate($params + [
      'contact_id' => $contactID,
      'amount' => 10,
      'frequency_unit' => 'month',
      'frequency_interval' => 1,
      'contribution_status_id' => 'Pending',
      'payment_processor_id' => 'Offline Recurring Contribution',
      'financial_type_id' => 'Donation',
      'start_date' => date('Y-m-01'),
    ])['id'];
    $this->setPlanStatus($recurID, 'In Progress');

    return $recurID;
  }

  private function createContribution(int $contactID, int $recurID, string $status = 'Pending'): int {
    return (int) ContributionFabricator::fabricate([
      'contact_id' => $contactID,
      'contribution_recur_id' => $recurID,
      'total_amount' => 10,
      'financial_type_id' => 'Donation',
      'payment_instrument_id' => 'EFT',
      'receive_date' => date('Y-m-d'),
      'is_pay_later' => 1,
      'contribution_status_id' => $status,
    ])['id'];
  }

  private function setPlanStatus(int $recurID, ?string $status): void {
    $statusID = $status === NULL ? 'NULL' : $this->getStatusID('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $status);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET contribution_status_id = {$statusID} WHERE id = {$recurID}");
  }

  /**
   * Gets a status by its name.
   *
   * One that doesn't exist would be saved as 0, which counts as active.
   */
  private function getStatusID(string $baoName, string $fieldName, string $status): int {
    $statusID = CRM_Core_PseudoConstant::getKey($baoName, $fieldName, $status);
    if (!$statusID) {
      throw new InvalidArgumentException("There is no {$status} status.");
    }

    return (int) $statusID;
  }

  private function removeLines(int $recurID): void {
    CRM_Core_DAO::executeQuery("UPDATE membershipextras_subscription_line SET is_removed = 1 WHERE contribution_recur_id = {$recurID}");
  }

  /**
   * @return int[]
   */
  private function getMembershipIDsOnPlan(int $recurID): array {
    $rows = CRM_Core_DAO::executeQuery(
      "SELECT li.entity_id AS id FROM membershipextras_subscription_line sl
         JOIN civicrm_line_item li ON li.id = sl.line_item_id AND li.entity_table = 'civicrm_membership'
        WHERE sl.contribution_recur_id = {$recurID} ORDER BY li.entity_id"
    )->fetchAll();

    return array_map('intval', array_column($rows, 'id'));
  }

  /**
   * @return int
   *   A payment processor that Membership Extras doesn't collect with itself.
   */
  private function createPaymentProvider(): int {
    return (int) civicrm_api3('PaymentProcessor', 'create', [
      'name' => 'Not Manual',
      'payment_processor_type_id' => 'Dummy',
      'class_name' => 'Payment_Dummy',
      'financial_account_id' => $this->getFinancialAccountID('Deposit Bank Account'),
      'is_recur' => 1,
      'domain_id' => 1,
    ])['id'];
  }

  /**
   * Creates a membership of an organisation that its employee inherits.
   *
   * @return int[]
   *   The plan, the membership, the inherited membership and the employee.
   */
  private function createPlanWithInheritedMembership(array $params = []): array {
    $relationshipTypeID = (int) civicrm_api3('RelationshipType', 'getvalue', ['return' => 'id', 'name_a_b' => 'Employee of']);
    $type = $this->createMembershipType('Corporate Member', [
      'relationship_type_id' => $relationshipTypeID,
      'relationship_direction' => 'b_a',
    ]);
    $organisationID = (int) civicrm_api3('Contact', 'create', ['contact_type' => 'Organization', 'organization_name' => 'Acme'])['id'];
    $employeeID = $this->createContact('Tom');
    civicrm_api3('Relationship', 'create', [
      'contact_id_a' => $employeeID,
      'contact_id_b' => $organisationID,
      'relationship_type_id' => $relationshipTypeID,
      'is_active' => 1,
    ]);
    $planID = $this->createPlan($organisationID, [$type], $params);
    $membershipID = $this->getMembershipIDsOnPlan($planID)[0];
    $inheritedID = (int) CRM_Core_DAO::singleValueQuery("SELECT id FROM civicrm_membership WHERE owner_membership_id = {$membershipID}");
    CRM_Core_DAO::executeQuery("UPDATE civicrm_membership SET contribution_recur_id = {$planID} WHERE id = {$inheritedID}");

    return [$planID, $membershipID, $inheritedID, $employeeID];
  }

  /**
   * Creates a membership that is inherited from an inherited one.
   *
   * It needs its own relationship, or core deletes it when the owner's
   * membership is saved.
   */
  private function createMembershipInheritedFrom(int $ownerMembershipID, int $contactID): int {
    CRM_Core_DAO::executeQuery(
      "INSERT INTO civicrm_relationship (contact_id_a, contact_id_b, relationship_type_id, is_active)
       SELECT %1, m.contact_id, rt.id, 1 FROM civicrm_membership m JOIN civicrm_relationship_type rt ON rt.name_a_b = 'Employee of' WHERE m.id = %2",
      [1 => [$contactID, 'Integer'], 2 => [$ownerMembershipID, 'Integer']]
    );
    CRM_Core_DAO::executeQuery(
      'INSERT INTO civicrm_membership (contact_id, membership_type_id, join_date, start_date, end_date, status_id, contribution_recur_id, owner_membership_id)
       SELECT %1, membership_type_id, join_date, start_date, end_date, status_id, contribution_recur_id, id FROM civicrm_membership WHERE id = %2',
      [1 => [$contactID, 'Integer'], 2 => [$ownerMembershipID, 'Integer']]
    );

    return (int) CRM_Core_DAO::singleValueQuery('SELECT LAST_INSERT_ID()');
  }

}
