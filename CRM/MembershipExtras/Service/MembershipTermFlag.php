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
   * as a lifetime one, because there is nothing to extend. If it was cancelled
   * it does get one, because the payment makes it live again.
   */
  private static function create(string $entityTable, int $entityID, int $membershipID, string $source): bool {
    if (!self::isInstalled()) {
      return FALSE;
    }

    $membership = CRM_Core_DAO::executeQuery(
      'SELECT m.end_date, m.status_id, ms.name AS status_name
         FROM civicrm_membership m
         JOIN civicrm_membership_status ms ON ms.id = m.status_id
        WHERE m.id = %1',
      [1 => [$membershipID, 'Integer']]
    );
    if (!$membership->fetch() || $membership->status_name === 'Pending') {
      return FALSE;
    }

    // A cancelled member who comes back pays for a new term, whatever the old
    // plan gave them.
    $isRejoin = CRM_MembershipExtras_Service_CancelledMembershipStatus::includes((int) $membership->status_id);
    if (empty($membership->end_date) && !$isRejoin) {
      return FALSE;
    }

    if ($source === self::SOURCE_WEBFORM && !$isRejoin) {
      $unpaidPlanID = self::getUnpaidPaymentPlanOfCurrentTerm($membershipID, $entityTable === self::PAYMENT_PLAN_TABLE ? $entityID : 0);
      if ($unpaidPlanID) {
        Civi::log()->info("The renewal on {$entityTable} {$entityID} adds no term to membership {$membershipID}, because its current term comes from payment plan {$unpaidPlanID}, which is not paid yet");
        return FALSE;
      }
    }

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
   * Gets the payment plan that gave the membership its current term, if nothing
   * on it is paid yet.
   *
   * Signing up or re-joining with a payment plan gives the term at once. A
   * member who leaves the payment page then and sends the webform again looks
   * like a member who renews, but pays for the term they already have.
   *
   * A plan that gave the term was set up when more than half of that term was
   * still ahead, and most of it still is. Plans of the renewal job don't count:
   * a member whose plan was renewed can still choose to renew on a webform.
   *
   * The plan is found from its instalments alone. It may have no payment plan
   * attributes: a webform only adds them once it finishes, so a card declined on
   * the webform leaves a plan without them. A plan with a flag, on the plan or
   * on one of its instalments, is a renewal still waiting for its term, so it
   * doesn't count either.
   *
   * @param int $membershipID
   * @param int $newPaymentPlanID
   *   The plan of the webform that was just sent, or 0.
   *
   * @return int|null
   */
  private static function getUnpaidPaymentPlanOfCurrentTerm(int $membershipID, int $newPaymentPlanID): ?int {
    $planID = CRM_Core_DAO::singleValueQuery(
      "SELECT cr.id
         FROM civicrm_line_item li
         JOIN civicrm_contribution c ON c.id = li.contribution_id
         JOIN civicrm_contribution_recur cr ON cr.id = c.contribution_recur_id
         JOIN civicrm_membership m ON m.id = li.entity_id
         JOIN civicrm_membership_type mt ON mt.id = m.membership_type_id
    LEFT JOIN " . self::TABLE . " f ON f.entity_table = %3 AND f.entity_id = cr.id AND f.membership_id = m.id
    LEFT JOIN " . self::TABLE . " cf ON cf.entity_table = %7 AND cf.entity_id = c.id AND cf.membership_id = m.id
        WHERE li.entity_table = 'civicrm_membership'
          AND li.entity_id = %1
          AND cr.id <> %2
          AND cr.contribution_status_id <> %4
          AND f.id IS NULL
          AND DATEDIFF(m.end_date, cr.create_date) > mt.duration_interval * CASE mt.duration_unit WHEN 'day' THEN 1 WHEN 'month' THEN 30 ELSE 365 END / 2
          AND DATEDIFF(%6, cr.create_date) < DATEDIFF(m.end_date, %6)
     GROUP BY cr.id
       HAVING SUM(c.contribution_status_id = %5) = 0
          AND COUNT(cf.id) = 0
          AND SUM(COALESCE(c.source, '') LIKE 'Offline Autorenewal%' OR COALESCE(c.source, '') LIKE 'Payment Scheme Autorenewal%') = 0
     ORDER BY cr.id DESC
        LIMIT 1",
      [
        1 => [$membershipID, 'Integer'],
        2 => [$newPaymentPlanID, 'Integer'],
        3 => [self::PAYMENT_PLAN_TABLE, 'String'],
        4 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', 'Cancelled'), 'Integer'],
        5 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', 'Completed'), 'Integer'],
        6 => [CRM_Utils_Time::date('Y-m-d'), 'String'],
        7 => [self::CONTRIBUTION_TABLE, 'String'],
      ]
    );

    return $planID ? (int) $planID : NULL;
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
   * @param bool $isRejoinOnly
   *   Only the flags of renewals that were set up while the membership was
   *   cancelled.
   *
   * @return int[]
   *   Flag IDs, keyed by membership ID. A flag on the contribution comes before
   *   one on its plan.
   */
  public static function lockUnusedFlags(int $contributionID, ?int $recurringContributionID, array $membershipIDs, bool $isRejoinOnly = FALSE): array {
    if (empty($membershipIDs)) {
      return [];
    }
    if (!self::isInstalled()) {
      Civi::log()->error("Contribution {$contributionID} is paid before the Membership Extras upgrade has run, so it adds no term. Check the end date of membership " . implode(', ', $membershipIDs));
      return [];
    }

    $flags = CRM_Core_DAO::executeQuery(
      'SELECT id, membership_id
         FROM ' . self::TABLE . '
        WHERE applied_date IS NULL
          AND membership_id IN (%1)
          AND ((entity_table = %2 AND entity_id = %3) OR (entity_table = %4 AND entity_id = %5))
          AND is_rejoin >= %6
        ORDER BY entity_table = %4, id
          FOR UPDATE',
      [
        1 => [implode(',', array_map('intval', $membershipIDs)), 'CommaSeparatedIntegers'],
        2 => [self::CONTRIBUTION_TABLE, 'String'],
        3 => [$contributionID, 'Integer'],
        4 => [self::PAYMENT_PLAN_TABLE, 'String'],
        5 => [(int) $recurringContributionID, 'Integer'],
        6 => [(int) $isRejoinOnly, 'Integer'],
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
   * Moves the unused flag of a payment plan to the membership that replaces the
   * one it was created for.
   *
   * @param int $recurringContributionID
   * @param int $oldMembershipID
   * @param int $newMembershipID
   */
  public static function moveUnusedFlag(int $recurringContributionID, int $oldMembershipID, int $newMembershipID): void {
    if (!self::isInstalled()) {
      return;
    }

    CRM_Core_DAO::executeQuery(
      'UPDATE ' . self::TABLE . ' SET membership_id = %1
        WHERE entity_table = %2 AND entity_id = %3 AND membership_id = %4 AND applied_date IS NULL',
      [
        1 => [$newMembershipID, 'Integer'],
        2 => [self::PAYMENT_PLAN_TABLE, 'String'],
        3 => [$recurringContributionID, 'Integer'],
        4 => [$oldMembershipID, 'Integer'],
      ]
    );
  }

  /**
   * Picks the payment plans that still wait for the payment of a term.
   *
   * The flag can be on the plan, when the member renewed with a new plan, or on
   * an invoice, when they renewed without one: a pay later webform, or the back
   * office Renew form with a Pending payment. Either way the end date only moves
   * when that payment is made, so renewing the plan as well would give two
   * terms for one. An invoice only counts while it can still be paid, so a
   * cancelled or failed one doesn't hold up the plan for ever.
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
    if (empty($recurringContributionIDs) || !self::isInstalled()) {
      return [];
    }

    $renewingMembershipsOfPlans = '
         JOIN civicrm_membership m ON m.id = f.membership_id
         JOIN civicrm_line_item li ON li.entity_id = m.id AND li.entity_table = %1
         JOIN membershipextras_subscription_line sl ON sl.line_item_id = li.id
        WHERE sl.contribution_recur_id IN (%3)
          AND f.applied_date IS NULL
          AND sl.is_removed = 0
          AND sl.auto_renew = 1
          AND m.status_id NOT IN (%4)';

    $plans = CRM_Core_DAO::executeQuery(
      'SELECT sl.contribution_recur_id
         FROM ' . self::TABLE . ' f' . $renewingMembershipsOfPlans . '
          AND f.entity_table = %2
          AND f.entity_id = sl.contribution_recur_id
       UNION
       SELECT sl.contribution_recur_id
         FROM ' . self::TABLE . ' f
         JOIN civicrm_contribution c ON c.id = f.entity_id' . $renewingMembershipsOfPlans . '
          AND f.entity_table = %5
          AND c.contribution_status_id IN (%6)',
      [
        1 => ['civicrm_membership', 'String'],
        2 => [self::PAYMENT_PLAN_TABLE, 'String'],
        3 => [implode(',', array_map('intval', $recurringContributionIDs)), 'CommaSeparatedIntegers'],
        4 => [implode(',', CRM_MembershipExtras_Service_CancelledMembershipStatus::getIDs()), 'CommaSeparatedIntegers'],
        5 => [self::CONTRIBUTION_TABLE, 'String'],
        6 => [implode(',', self::getUnpaidContributionStatusIDs()), 'CommaSeparatedIntegers'],
      ]
    );

    $planIDs = [];
    while ($plans->fetch()) {
      $planIDs[] = (int) $plans->contribution_recur_id;
    }

    return $planIDs;
  }

  /**
   * Gets the statuses of a contribution that can still be paid.
   *
   * @return int[]
   *
   * @throws \CRM_Core_Exception
   *   When one of these core statuses is missing.
   */
  private static function getUnpaidContributionStatusIDs(): array {
    return array_map(
      function ($name) {
        $id = CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $name);
        if ($id === FALSE || $id === NULL) {
          throw new CRM_Core_Exception("The contribution status '{$name}' is missing.");
        }

        return (int) $id;
      },
      ['Pending', 'Partially paid']
    );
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
