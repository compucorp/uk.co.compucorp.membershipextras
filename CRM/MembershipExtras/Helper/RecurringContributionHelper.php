<?php

class CRM_MembershipExtras_Helper_RecurringContributionHelper {

  /**
   * Checks if recurring contribution links to any membership.
   */
  public static function isRecurringContributionLinkedToMembership($recurringContributionID) {
    $query = 'SELECT count(*) as count FROM civicrm_contribution c
      INNER JOIN civicrm_membership_payment mp ON c.id  = mp.contribution_id
      WHERE c.contribution_recur_id = %1
    ';
    $count = CRM_Core_DAO::singleValueQuery($query, [
      1 => [$recurringContributionID, 'Integer'],
    ]);

    if ($count == 0) {
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Picks the recurring contributions that are still active.
   *
   * Active means what it means to CiviCRM on the Contributions tab: any status
   * other than Cancelled, Completed or Failed. One without a status counts as
   * active, and has to be asked for, because NOT IN leaves it out.
   *
   * @param int[] $recurringContributionIDs
   *
   * @return int[]
   */
  public static function filterActive(array $recurringContributionIDs): array {
    if (empty($recurringContributionIDs)) {
      return [];
    }

    $inactiveStatusIDs = array_map(
      fn($name) => (int) CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $name),
      CRM_Contribute_BAO_ContributionRecur::getInactiveStatuses()
    );
    $rows = CRM_Core_DAO::executeQuery(
      'SELECT id FROM civicrm_contribution_recur
        WHERE id IN (%1) AND (contribution_status_id IS NULL OR contribution_status_id NOT IN (%2))
     ORDER BY id',
      [
        1 => [implode(',', $recurringContributionIDs), 'CommaSeparatedIntegers'],
        2 => [implode(',', $inactiveStatusIDs), 'CommaSeparatedIntegers'],
      ]
    )->fetchAll();

    return array_map('intval', array_column($rows, 'id'));
  }

}
