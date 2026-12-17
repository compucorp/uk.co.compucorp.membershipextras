<?php

/**
 * The membership statuses that mean the membership was ended on purpose.
 */
class CRM_MembershipExtras_Service_CancelledMembershipStatus {

  public const NAMES = ['Cancelled', 'Deceased'];

  /**
   * Gets the IDs of the statuses.
   *
   * @return int[]
   *   Never empty, so it is safe in a NOT IN condition.
   */
  public static function getIDs(): array {
    $statusIDs = &Civi::$statics[__CLASS__]['ids'];
    if (empty($statusIDs)) {
      $statusIDs = \Civi\Api4\MembershipStatus::get(FALSE)
        ->addSelect('id')
        ->addWhere('name', 'IN', self::NAMES)
        ->execute()
        ->column('id');
    }

    return $statusIDs ?: [0];
  }

}
