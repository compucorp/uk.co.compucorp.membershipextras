<?php

/**
 * Cancels memberships, payment plans and event registrations, and compares what
 * a payment did to them.
 */
abstract class CRM_MembershipExtras_Hook_Config_CancelledMembershipTestHelper extends CRM_MembershipExtras_Hook_Pre_MembershipPaymentTestHelper {

  protected const ACTIVITY_TYPE = 'payment_received_on_cancelled_plan';

  protected const CHARGE_DATE = '2026-11-20 00:00:00';

  /**
   * Records a payment that was charged some time ago.
   */
  protected function payLate(int $contributionID, string $route = 'Payment.create', ?float $amount = NULL, bool $sendReceipt = FALSE): void {
    if ($route === 'Payment.create') {
      civicrm_api3('Payment', 'create', [
        'contribution_id' => $contributionID,
        'total_amount' => $amount ?? $this->getContribution($contributionID)['total_amount'],
        'trxn_date' => self::CHARGE_DATE,
        'trxn_id' => 'PM' . uniqid(),
        'payment_processor_id' => civicrm_api3('PaymentProcessor', 'getvalue', ['name' => 'Offline Recurring Contribution', 'is_test' => 0, 'return' => 'id']),
        'is_send_contribution_notification' => (int) $sendReceipt,
      ]);
      return;
    }

    civicrm_api3('Contribution', 'completetransaction', [
      'id' => $contributionID,
      'trxn_id' => 'PM' . uniqid(),
      'trxn_date' => self::CHARGE_DATE,
      'is_email_receipt' => (int) $sendReceipt,
    ]);
  }

  /**
   * Changes a plan's status the way the cancel form and GoCardless do.
   *
   * The ContributionRecur pre hook works out the status again on every edit
   * through the API, so this uses SQL.
   */
  protected function setPlanStatus(int $paymentPlanID, string $status): void {
    CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution_recur SET contribution_status_id = %1 WHERE id = %2', [
      1 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $status), 'Integer'],
      2 => [$paymentPlanID, 'Integer'],
    ]);
  }

  protected function getPlanStatus(int $paymentPlanID): string {
    return \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('id', '=', $paymentPlanID)
      ->execute()
      ->single()['contribution_status_id:name'];
  }

  /**
   * Ends a membership, as staff do on the membership form.
   */
  protected function endMembership(int $membershipID, string $status = 'Cancelled', array $params = []): void {
    civicrm_api3('Membership', 'create', array_merge([
      'id' => $membershipID,
      'status_id' => $status,
      'is_override' => 1,
      'skipLineItem' => 1,
    ], $params));
    $this->assertEquals($status, $this->getMembership($membershipID)['status_id:name']);
  }

  /**
   * Adds a status like the one that DTA has for its cancelled memberships.
   */
  protected function addClientStatus(): int {
    $existing = \Civi\Api4\MembershipStatus::get(FALSE)->addWhere('name', '=', 'Cancelled_DTA')->execute()->first();

    return (int) ($existing['id'] ?? civicrm_api3('MembershipStatus', 'create', [
      'name' => 'Cancelled_DTA',
      'label' => 'Cancelled (D&TA)',
      'is_current_member' => 0,
      'is_admin' => 1,
      'is_active' => 1,
    ])['id']);
  }

  /**
   * Everything that is stored about a membership: its record, its log and its
   * activities.
   */
  protected function getMembershipRecords(int $membershipID): array {
    $query = fn(string $sql) => CRM_Core_DAO::executeQuery($sql, [1 => [$membershipID, 'Integer']])->fetchAll();

    return [
      'membership' => $query('SELECT * FROM civicrm_membership WHERE id = %1'),
      'log' => $query('SELECT * FROM civicrm_membership_log WHERE membership_id = %1 ORDER BY id'),
      'activities' => $query(
        "SELECT a.id, a.activity_type_id, a.subject, a.status_id
           FROM civicrm_activity a
           JOIN civicrm_option_value v ON v.value = a.activity_type_id
           JOIN civicrm_option_group g ON g.id = v.option_group_id AND g.name = 'activity_type'
          WHERE a.source_record_id = %1 AND v.name LIKE '%Membership%'
       ORDER BY a.id"
      ),
    ];
  }

  /**
   * Creates an event registration that a contribution pays for.
   */
  protected function createRegistration(int $contributionID, string $status = 'Cancelled'): int {
    $event = \Civi\Api4\Event::create(FALSE)
      ->addValue('title', 'Annual conference')
      ->addValue('event_type_id', 1)
      ->addValue('start_date', '2027-06-01 09:00:00')
      ->addValue('is_monetary', TRUE)
      ->addValue('financial_type_id:name', 'Event Fee')
      ->execute()
      ->single();
    $participant = \Civi\Api4\Participant::create(FALSE)
      ->addValue('contact_id', $this->getContribution($contributionID)['contact_id'])
      ->addValue('event_id', $event['id'])
      ->addValue('status_id:name', $status)
      ->addValue('role_id', [1])
      ->execute()
      ->single();
    civicrm_api3('ParticipantPayment', 'create', [
      'participant_id' => $participant['id'],
      'contribution_id' => $contributionID,
    ]);

    return (int) $participant['id'];
  }

  protected function getRegistrationStatus(int $participantID): string {
    return \Civi\Api4\Participant::get(FALSE)
      ->addSelect('status_id:name')
      ->addWhere('id', '=', $participantID)
      ->execute()
      ->single()['status_id:name'];
  }

  protected function assertPaymentRecorded(int $contributionID): void {
    $contribution = $this->getContribution($contributionID);
    $this->assertEquals('Completed', $contribution['contribution_status']);
    $payments = civicrm_api3('Payment', 'get', ['contribution_id' => $contributionID, 'sequential' => 1])['values'];
    $this->assertEquals((float) $contribution['total_amount'], array_sum(array_column($payments, 'total_amount')));
  }

  /**
   * Gets the "Payment received on cancelled plan" activities of a contribution.
   */
  protected function getLatePaymentActivities(int $contributionID): array {
    $typeExists = \Civi\Api4\OptionValue::get(FALSE)
      ->selectRowCount()
      ->addWhere('option_group_id:name', '=', 'activity_type')
      ->addWhere('name', '=', self::ACTIVITY_TYPE)
      ->execute()
      ->count();
    if (!$typeExists) {
      return [];
    }

    return (array) \Civi\Api4\Activity::get(FALSE)
      ->addSelect('*', 'status_id:name', 'source_contact_id', 'target_contact_id')
      ->addWhere('activity_type_id:name', '=', self::ACTIVITY_TYPE)
      ->addWhere('source_record_id', '=', $contributionID)
      ->execute();
  }

  /**
   * Remembers where the CiviCRM log file ends.
   */
  protected function markLog(): array {
    $file = CRM_Core_Error::generateLogFileName('');
    clearstatcache();

    return [$file, file_exists($file) ? filesize($file) : 0];
  }

  protected function getLogSince(array $mark): string {
    clearstatcache();

    return file_exists($mark[0]) ? (string) file_get_contents($mark[0], FALSE, NULL, $mark[1]) : '';
  }

}
