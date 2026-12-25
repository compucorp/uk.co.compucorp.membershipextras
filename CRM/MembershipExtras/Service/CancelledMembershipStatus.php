<?php

/**
 * The membership statuses that mean the membership was ended on purpose.
 *
 * Staff choose them on the Payment Plan Settings page, because a site can have
 * its own status for it next to core's Cancelled and Deceased.
 *
 * The statuses are read from the table, not with APIv4: the upgrade steps also
 * run on sites where CiviMember is off, and the MembershipStatus entity doesn't
 * exist there.
 */
class CRM_MembershipExtras_Service_CancelledMembershipStatus {

  public const SETTING = 'membershipextras_paymentplan_cancelled_statuses';

  private const DEFAULT_NAMES = ['Cancelled', 'Deceased'];

  /**
   * The statuses that a membership gets from its dates, or while it waits for
   * its first payment. Nobody ended these memberships, so a payment has to be
   * able to renew or activate them.
   */
  private const NEVER_CANCELLED_NAMES = ['New', 'Current', 'Grace', 'Expired', 'Pending', 'current_renewed', 'future_start'];

  /**
   * Gets the IDs of the statuses.
   *
   * Without a choice, Cancelled and Deceased count. An empty list would make
   * every payment and the renewal job bring cancelled memberships back.
   *
   * @return int[]
   *   Never empty, so it is safe in a NOT IN condition.
   */
  public static function getIDs(): array {
    $statusIDs = array_values(array_filter(array_map('intval', (array) Civi::settings()->get(self::SETTING))));

    return $statusIDs ?: self::getDefaultIDsWithWarning();
  }

  /**
   * Does a membership with this status count as cancelled?
   */
  public static function includes(int $statusID): bool {
    return in_array($statusID, self::getIDs(), TRUE);
  }

  /**
   * Gets the statuses that staff can choose from.
   *
   * @return string[]
   *   Labels, keyed by status ID.
   */
  public static function getOptions(): array {
    return CRM_Utils_SQL_Select::from('civicrm_membership_status')
      ->select('id, label')
      ->where('is_active = 1')
      ->where('name NOT IN (@names)', ['@names' => self::NEVER_CANCELLED_NAMES])
      ->orderBy('weight')
      ->execute()
      ->fetchMap('id', 'label');
  }

  /**
   * Chooses Cancelled and Deceased, unless staff already chose.
   */
  public static function saveDefault(): void {
    if (empty(Civi::settings()->get(self::SETTING))) {
      Civi::settings()->set(self::SETTING, self::getDefaultIDs());
    }
  }

  /**
   * @return int[]
   */
  private static function getDefaultIDs(): array {
    $statuses = CRM_Utils_SQL_Select::from('civicrm_membership_status')
      ->select('id')
      ->where('name IN (@names)', ['@names' => self::DEFAULT_NAMES])
      ->orderBy('id')
      ->execute()
      ->fetchAll();

    return array_map('intval', array_column($statuses, 'id'));
  }

  /**
   * Looks the default statuses up by name, once per request.
   */
  private static function getDefaultIDsWithWarning(): array {
    $statusIDs = &Civi::$statics[__CLASS__]['defaultIDs'];
    if ($statusIDs === NULL) {
      Civi::log()->warning('Membership Extras: no membership statuses are chosen in "Membership statuses that count as cancelled" on the Payment Plan Settings page, so Cancelled and Deceased are used.');
      $statusIDs = self::getDefaultIDs() ?: [0];
    }

    return $statusIDs;
  }

}
