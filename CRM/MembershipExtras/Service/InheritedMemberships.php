<?php

use CRM_MembershipExtras_Service_CancelledMembershipStatus as CancelledMembershipStatus;

/**
 * Finds the memberships that contacts inherit through a relationship.
 */
class CRM_MembershipExtras_Service_InheritedMemberships {

  /**
   * Gets the memberships inherited from the given one, at every level.
   *
   * A cancelled one is left out, and so are the ones inherited from it: it was
   * ended on purpose, so it doesn't follow the main membership any more.
   *
   * This uses SQL because APIv3 returns 25 rows by default, and APIv4 can leave
   * out test memberships.
   *
   * @param int $membershipID
   *
   * @return int[]
   */
  public static function getLiveIDs(int $membershipID): array {
    $foundIDs = [];
    $ownerIDs = [$membershipID];

    while (!empty($ownerIDs)) {
      $inheritedIDs = CRM_Core_DAO::executeQuery(
        'SELECT id FROM civicrm_membership WHERE owner_membership_id IN (%1) AND status_id NOT IN (%2)',
        [
          1 => [implode(',', $ownerIDs), 'CommaSeparatedIntegers'],
          2 => [implode(',', CancelledMembershipStatus::getIDs()), 'CommaSeparatedIntegers'],
        ]
      )->fetchMap('id', 'id');

      // Skip the ones found before, or memberships that own each other because
      // of wrong data would keep this going forever.
      $ownerIDs = array_diff(array_map('intval', $inheritedIDs), $foundIDs, [$membershipID]);
      $foundIDs = array_merge($foundIDs, $ownerIDs);
    }

    return $foundIDs;
  }

}
