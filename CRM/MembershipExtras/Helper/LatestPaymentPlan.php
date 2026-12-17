<?php

/**
 * Tells whether a payment plan is the latest one in its series.
 *
 * Every renewal of a monthly or quarterly plan makes a new recurring
 * contribution. The newest one is marked with a custom field, which the
 * renewal jobs use to choose what to renew.
 *
 * The cancel form and its services read that field here and nowhere else, so
 * a new name for it is one change.
 */
class CRM_MembershipExtras_Helper_LatestPaymentPlan {

  public const CUSTOM_GROUP = 'payment_plan_extra_attributes';

  public const CUSTOM_FIELD = 'is_active';

  /**
   * Is this the latest payment plan in its series?
   *
   * @param int $recurID
   *
   * @return bool|null
   *   NULL when the recurring contribution is not a payment plan.
   */
  public static function isLatest(int $recurID): ?bool {
    return self::getFlags([$recurID])[$recurID] ?? NULL;
  }

  /**
   * Gets the flag of each recurring contribution that is a payment plan.
   *
   * @param int[] $recurIDs
   *
   * @return bool[]
   *   Keyed by recurring contribution ID. The ones that are not a payment plan
   *   are left out.
   */
  public static function getFlags(array $recurIDs): array {
    if (empty($recurIDs)) {
      return [];
    }

    [$table, $column] = self::getTableAndColumn();
    $rows = CRM_Core_DAO::executeQuery(
      "SELECT entity_id, `{$column}` AS is_latest FROM `{$table}` WHERE entity_id IN (%1)",
      [1 => [implode(',', $recurIDs), 'CommaSeparatedIntegers']]
    );
    $flags = [];
    while ($rows->fetch()) {
      $flags[(int) $rows->entity_id] = (bool) $rows->is_latest;
    }

    return $flags;
  }

  /**
   * Marks a recurring contribution as the latest one, or as an old one.
   *
   * Only the tests use it. The extension itself sets the flag in
   * CRM_MembershipExtras_Service_MembershipPaymentPlanActivation.
   */
  public static function set(int $recurID, bool $isLatest): void {
    [$table, $column] = self::getTableAndColumn();
    CRM_Core_DAO::executeQuery(
      "INSERT INTO `{$table}` (entity_id, `{$column}`) VALUES (%1, %2) ON DUPLICATE KEY UPDATE `{$column}` = %2",
      [
        1 => [$recurID, 'Integer'],
        2 => [(int) $isLatest, 'Integer'],
      ]
    );
  }

  /**
   * @return string[]
   *   The table and the column that hold the flag.
   */
  private static function getTableAndColumn(): array {
    $field = \Civi\Api4\CustomField::get(FALSE)
      ->addSelect('column_name', 'custom_group_id.table_name')
      ->addWhere('custom_group_id.name', '=', self::CUSTOM_GROUP)
      ->addWhere('name', '=', self::CUSTOM_FIELD)
      ->execute()
      ->single();

    return [$field['custom_group_id.table_name'], $field['column_name']];
  }

}
