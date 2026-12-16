<?php

/**
 * Keeps track of the membership terms that are still waiting for a payment.
 *
 * Some renewals leave the membership's end date alone until they are paid,
 * such as a pay later renewal. They create a flag, on the contribution or on
 * the payment plan. The first payment completed there adds one term and marks
 * the flag as used. A payment without an unused flag never moves the end date.
 *
 * A used flag is kept, so a payment that is refunded and made again doesn't
 * add a second term.
 *
 * @see CRM_MembershipExtras_Hook_Config_OrderCompletion
 * @see CRM_MembershipExtras_Hook_Pre_MembershipEdit
 */
class CRM_MembershipExtras_Service_MembershipTermFlag {

  public const SOURCE_RENEW_FORM = 'renew_form';
  public const SOURCE_WEBFORM = 'webform';
  public const SOURCE_CONTRIBUTION_PAGE = 'contribution_page';
  public const SOURCE_RELEASE_FILL = 'release_fill';

  private const TABLE = 'membershipextras_term_flag';

  private const CONTRIBUTION_TABLE = 'civicrm_contribution';
  private const PAYMENT_PLAN_TABLE = 'civicrm_contribution_recur';

  /**
   * Creates a flag on a contribution, unless it already has one for the
   * membership.
   *
   * @param int $contributionID
   * @param int $membershipID
   * @param string $source
   *   One of the SOURCE_* constants.
   *
   * @return bool
   *   TRUE if a flag was created.
   */
  public static function createForContribution(int $contributionID, int $membershipID, string $source): bool {
    return self::create(self::CONTRIBUTION_TABLE, $contributionID, $membershipID, $source);
  }

  /**
   * Creates a flag on a payment plan, unless it already has one for the
   * membership.
   *
   * It goes on the plan rather than on an instalment because the first
   * instalment can fail and a later one be paid.
   *
   * @param int $recurringContributionID
   * @param int $membershipID
   * @param string $source
   *   One of the SOURCE_* constants.
   *
   * @return bool
   *   TRUE if a flag was created.
   */
  public static function createForPaymentPlan(int $recurringContributionID, int $membershipID, string $source): bool {
    return self::create(self::PAYMENT_PLAN_TABLE, $recurringContributionID, $membershipID, $source);
  }

  /**
   * Creates a flag.
   *
   * A Pending membership gets none, because its payment activates it with the
   * dates it already has. Neither does a membership without an end date, such
   * as a lifetime one, because there is nothing to extend.
   */
  private static function create(string $entityTable, int $entityID, int $membershipID, string $source): bool {
    if (!self::isInstalled()) {
      return FALSE;
    }

    $membership = CRM_Core_DAO::executeQuery(
      'SELECT m.end_date, ms.name AS status_name
         FROM civicrm_membership m
         JOIN civicrm_membership_status ms ON ms.id = m.status_id
        WHERE m.id = %1',
      [1 => [$membershipID, 'Integer']]
    );
    if (!$membership->fetch() || empty($membership->end_date) || $membership->status_name === 'Pending') {
      return FALSE;
    }

    $isRejoin = in_array($membership->status_name, CRM_MembershipExtras_Service_CancelledMembershipStatus::NAMES, TRUE);

    // The unique key makes a second insert for the same renewal do nothing.
    $result = CRM_Core_DAO::executeQuery(
      'INSERT INTO ' . self::TABLE . ' (entity_table, entity_id, membership_id, is_rejoin, created_date, source)
       VALUES (%1, %2, %3, %4, %5, %6)
       ON DUPLICATE KEY UPDATE id = id',
      [
        1 => [$entityTable, 'String'],
        2 => [$entityID, 'Integer'],
        3 => [$membershipID, 'Integer'],
        4 => [(int) $isRejoin, 'Integer'],
        5 => [CRM_Utils_Time::date('YmdHis'), 'Timestamp'],
        6 => [$source, 'String'],
      ]
    );

    return $result->affectedRows() > 0;
  }

  /**
   * Gets the unused flags that a payment on a contribution can use.
   *
   * The rows are locked until the transaction ends, so two payments completed
   * at the same moment can't both use the same flag.
   *
   * @param int $contributionID
   * @param int|null $recurringContributionID
   *   The contribution's payment plan, if it has one.
   * @param int[] $membershipIDs
   *
   * @return int[]
   *   Flag IDs, keyed by membership ID. A flag on the contribution comes before
   *   one on its plan.
   */
  public static function lockUnusedFlags(int $contributionID, ?int $recurringContributionID, array $membershipIDs): array {
    if (empty($membershipIDs) || !self::isInstalled()) {
      return [];
    }

    $flags = CRM_Core_DAO::executeQuery(
      'SELECT id, membership_id
         FROM ' . self::TABLE . '
        WHERE applied_date IS NULL
          AND membership_id IN (%1)
          AND ((entity_table = %2 AND entity_id = %3) OR (entity_table = %4 AND entity_id = %5))
        ORDER BY entity_table = %4, id
          FOR UPDATE',
      [
        1 => [implode(',', array_map('intval', $membershipIDs)), 'CommaSeparatedIntegers'],
        2 => [self::CONTRIBUTION_TABLE, 'String'],
        3 => [$contributionID, 'Integer'],
        4 => [self::PAYMENT_PLAN_TABLE, 'String'],
        5 => [(int) $recurringContributionID, 'Integer'],
      ]
    );

    $flagIDs = [];
    while ($flags->fetch()) {
      $flagIDs[(int) $flags->membership_id] ??= (int) $flags->id;
    }

    return $flagIDs;
  }

  /**
   * Marks a flag as used by a contribution's payment.
   */
  public static function markAsUsed(int $flagID, int $contributionID): void {
    CRM_Core_DAO::executeQuery(
      'UPDATE ' . self::TABLE . ' SET applied_date = %1, applied_contribution_id = %2 WHERE id = %3 AND applied_date IS NULL',
      [
        1 => [CRM_Utils_Time::date('YmdHis'), 'Timestamp'],
        2 => [$contributionID, 'Integer'],
        3 => [$flagID, 'Integer'],
      ]
    );
  }

  /**
   * Picks the payment plans that still wait for the payment of a term.
   *
   * Only memberships that would renew with the plan count. Otherwise a plan for
   * two memberships would never renew again if one of them was cancelled before
   * the first payment.
   *
   * @param int[] $recurringContributionIDs
   *
   * @return int[]
   */
  public static function getPaymentPlansWaitingForPayment(array $recurringContributionIDs): array {
    if (empty($recurringContributionIDs)) {
      return [];
    }

    $plans = CRM_Core_DAO::executeQuery(
      'SELECT DISTINCT f.entity_id
         FROM ' . self::TABLE . ' f
         JOIN civicrm_membership m ON m.id = f.membership_id
         JOIN civicrm_line_item li ON li.entity_id = m.id AND li.entity_table = %1
         JOIN membershipextras_subscription_line sl ON sl.line_item_id = li.id AND sl.contribution_recur_id = f.entity_id
        WHERE f.entity_table = %2
          AND f.entity_id IN (%3)
          AND f.applied_date IS NULL
          AND sl.is_removed = 0
          AND sl.auto_renew = 1
          AND m.status_id NOT IN (%4)',
      [
        1 => ['civicrm_membership', 'String'],
        2 => [self::PAYMENT_PLAN_TABLE, 'String'],
        3 => [implode(',', array_map('intval', $recurringContributionIDs)), 'CommaSeparatedIntegers'],
        4 => [implode(',', CRM_MembershipExtras_Service_CancelledMembershipStatus::getIDs()), 'CommaSeparatedIntegers'],
      ]
    );

    $planIDs = [];
    while ($plans->fetch()) {
      $planIDs[] = (int) $plans->entity_id;
    }

    return $planIDs;
  }

  /**
   * Deletes the flags of a deleted contribution or payment plan.
   *
   * The database can't do this by itself, because entity_id points to two
   * tables.
   *
   * @param string $objectName
   *   As given to hook_civicrm_post().
   * @param int $objectID
   */
  public static function deleteForObject(string $objectName, int $objectID): void {
    $entityTable = [
      'Contribution' => self::CONTRIBUTION_TABLE,
      'ContributionRecur' => self::PAYMENT_PLAN_TABLE,
    ][$objectName] ?? NULL;
    if ($entityTable === NULL || !self::isInstalled()) {
      return;
    }

    CRM_Core_DAO::executeQuery(
      'DELETE FROM ' . self::TABLE . ' WHERE entity_table = %1 AND entity_id = %2',
      [
        1 => [$entityTable, 'String'],
        2 => [$objectID, 'Integer'],
      ]
    );
  }

  /**
   * Does the table exist yet?
   *
   * During a release the new code can run before the upgrade step that creates
   * the table. A payment taken at that moment must still be recorded.
   */
  private static function isInstalled(): bool {
    $cache = &Civi::$statics[__CLASS__]['isInstalled'];
    if (empty($cache)) {
      $cache = CRM_Core_DAO::checkTableExists(self::TABLE);
    }

    return $cache;
  }

}
