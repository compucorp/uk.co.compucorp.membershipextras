<?php

/**
 * Tells staff that a payment came in after the plan, the membership or the
 * event registration was cancelled, so they can refund it or let the member
 * back in.
 */
class CRM_MembershipExtras_Service_LatePaymentActivity {

  public const ACTIVITY_TYPE = 'payment_received_on_cancelled_plan';

  /**
   * Adds the activity to the contact, once per contribution.
   *
   * A problem with the activity is logged and doesn't stop the payment, because
   * the money was really taken and has to be recorded.
   *
   * @param int $contributionID
   * @param string|null $chargeDate
   *   When the money was taken. Today if it isn't known.
   */
  public static function add(int $contributionID, ?string $chargeDate): void {
    try {
      if (self::exists($contributionID)) {
        return;
      }

      self::create($contributionID, $chargeDate ?: CRM_Utils_Time::date('Y-m-d H:i:s'));
    }
    catch (\Throwable $e) {
      // Other extensions also run when an activity is added, e.g. CiviRules, so
      // this can be any error.
      Civi::log()->error("The payment of contribution {$contributionID} came in after a cancellation and is recorded, but its activity could not be added: {$e->getMessage()}");
    }
  }

  private static function exists(int $contributionID): bool {
    return \Civi\Api4\Activity::get(FALSE)
      ->selectRowCount()
      ->addWhere('activity_type_id:name', '=', self::ACTIVITY_TYPE)
      ->addWhere('source_record_id', '=', $contributionID)
      ->execute()
      ->count() > 0;
  }

  private static function create(int $contributionID, string $chargeDate): void {
    $contribution = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('contact_id', 'total_amount', 'receive_date', 'currency', 'contribution_recur_id')
      ->addWhere('id', '=', $contributionID)
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->execute()
      ->single();

    $details = [
      ts('Amount: %1', [1 => CRM_Utils_Money::format(self::getAmount($contributionID, (float) $contribution['total_amount']), $contribution['currency'])]),
      ts('Charge date: %1', [1 => CRM_Utils_Date::customFormat($chargeDate, '%d %B %Y')]),
      ts('Instalment: contribution %1, due %2', [
        1 => $contributionID,
        2 => CRM_Utils_Date::customFormat($contribution['receive_date'], '%d %B %Y'),
      ]),
    ];
    if (!empty($contribution['contribution_recur_id'])) {
      $details[] = ts('Payment plan: %1', [1 => $contribution['contribution_recur_id']]);
    }

    \Civi\Api4\Activity::create(FALSE)
      ->addValue('activity_type_id:name', self::ACTIVITY_TYPE)
      ->addValue('subject', ts('Payment received on cancelled plan'))
      ->addValue('details', implode('<br>', $details))
      ->addValue('status_id:name', 'Completed')
      ->addValue('source_contact_id', $contribution['contact_id'])
      ->addValue('target_contact_id', [$contribution['contact_id']])
      ->addValue('source_record_id', $contributionID)
      ->execute();
  }

  /**
   * Gets the amount of the payment that completes the contribution.
   *
   * Payment.create stores the payment before it completes the contribution.
   * Contribution.completetransaction stores it afterwards, and then it is what
   * was still owed.
   */
  private static function getAmount(int $contributionID, float $contributionTotal): float {
    $balance = CRM_Contribute_BAO_Contribution::getContributionBalance($contributionID, $contributionTotal);
    if ($balance > 0) {
      return $balance;
    }

    return (float) CRM_Core_DAO::singleValueQuery(
      "SELECT ft.total_amount
         FROM civicrm_financial_trxn ft
         JOIN civicrm_entity_financial_trxn eft ON eft.financial_trxn_id = ft.id
        WHERE eft.entity_table = 'civicrm_contribution'
          AND eft.entity_id = %1
          AND ft.is_payment = 1
     ORDER BY ft.id DESC
        LIMIT 1",
      [1 => [$contributionID, 'Integer']]
    );
  }

}
