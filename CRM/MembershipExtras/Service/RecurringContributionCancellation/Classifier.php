<?php

use CRM_MembershipExtras_BAO_ContributionRecurLineItem as ContributionRecurLineItem;
use CRM_MembershipExtras_Helper_LatestPaymentPlan as LatestPaymentPlan;
use CRM_MembershipExtras_Helper_RecurringContributionHelper as RecurringContributionHelper;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification as Classification;

/**
 * Works out what kind of recurring contribution is being cancelled.
 *
 * The cancel form only offers what applies to that kind, and the cancellation
 * only touches the records that are found here.
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier {

  public static function classify(int $recurID): Classification {
    $isLatest = LatestPaymentPlan::isLatest($recurID);
    if ($isLatest === NULL) {
      return self::classifyWithoutPlan($recurID);
    }

    $membershipIDs = self::getMembershipIDsOnPlan($recurID);
    $relatedPlans = self::getOtherPlansOfMemberships($recurID, $membershipIDs);
    $newerPlanIDs = self::getNewerThan($recurID, $relatedPlans);

    // The flag alone isn't enough. It can be off on a plan that nothing has
    // replaced, for example on imported data or when the newer plan was
    // deleted. Such a plan is the only one the memberships have.
    if (!$isLatest && !empty($newerPlanIDs)) {
      return new Classification($recurID, Classification::PLAN_OLD, [], [], max($newerPlanIDs));
    }

    $earlierPlanIDs = array_filter(array_keys($relatedPlans), fn($planID) => $planID < $recurID && !$relatedPlans[$planID]);

    return new Classification(
      $recurID,
      Classification::PLAN_LATEST,
      self::addInheritedMemberships(array_merge($membershipIDs, self::getOtherMembershipIDsStillPaidFor($recurID, $membershipIDs))),
      RecurringContributionHelper::filterActive($earlierPlanIDs)
    );
  }

  private static function classifyWithoutPlan(int $recurID): Classification {
    $membershipIDs = self::getMembershipIDsWhere('contribution_recur_id', [$recurID]);
    if (empty($membershipIDs)) {
      return new Classification($recurID, Classification::OTHER);
    }

    return new Classification($recurID, Classification::WITH_MEMBERSHIP, self::addInheritedMemberships($membershipIDs));
  }

  /**
   * Gets the memberships on the lines of a plan.
   *
   * A line that was removed no longer counts, and neither does one that wasn't
   * renewed, or a membership that was deleted.
   *
   * @return int[]
   */
  private static function getMembershipIDsOnPlan(int $recurID): array {
    return self::getIDs(
      "SELECT m.id
         FROM membershipextras_subscription_line sl
         JOIN civicrm_line_item li ON li.id = sl.line_item_id AND li.entity_table = 'civicrm_membership'
         JOIN civicrm_membership m ON m.id = li.entity_id
        WHERE sl.contribution_recur_id = %1 AND " . ContributionRecurLineItem::getLatestPeriodCondition('sl'),
      [1 => [$recurID, 'Integer']]
    );
  }

  /**
   * Gets the memberships that a plan didn't renew, but has paid for until today
   * or later.
   *
   * An annual plan can be renewed some days before its period ends. Until then
   * it still pays for all of the old period. A membership that is on a newer
   * plan by now is left to that plan.
   *
   * @return int[]
   */
  private static function getOtherMembershipIDsStillPaidFor(int $recurID, array $renewedMembershipIDs): array {
    $membershipIDs = self::getIDs(
      "SELECT m.id
         FROM membershipextras_subscription_line sl
         JOIN civicrm_line_item li ON li.id = sl.line_item_id AND li.entity_table = 'civicrm_membership'
         JOIN civicrm_membership m ON m.id = li.entity_id
        WHERE sl.contribution_recur_id = %1 AND sl.is_removed = 0 AND sl.end_date >= %2",
      [
        1 => [$recurID, 'Integer'],
        2 => [CRM_Utils_Time::date('Ymd'), 'Date'],
      ]
    );

    return array_values(array_filter(
      array_diff($membershipIDs, $renewedMembershipIDs),
      fn($membershipID) => empty(self::getNewerThan($recurID, self::getOtherPlansOfMemberships($recurID, [$membershipID])))
    ));
  }

  /**
   * @param int $recurID
   * @param array $plans
   *   Keyed by recurring contribution ID.
   *
   * @return int[]
   */
  private static function getNewerThan(int $recurID, array $plans): array {
    return array_filter(array_keys($plans), fn($planID) => $planID > $recurID);
  }

  /**
   * Gets the other payment plans with a line for one of the memberships.
   *
   * @return bool[]
   *   Whether the plan is marked as the latest one, keyed by its ID.
   */
  private static function getOtherPlansOfMemberships(int $recurID, array $membershipIDs): array {
    if (empty($membershipIDs)) {
      return [];
    }

    $recurIDs = self::getIDs(
      "SELECT sl.contribution_recur_id AS id
         FROM membershipextras_subscription_line sl
         JOIN civicrm_line_item li ON li.id = sl.line_item_id AND li.entity_table = 'civicrm_membership'
        WHERE li.entity_id IN (%1) AND sl.contribution_recur_id <> %2 AND " . ContributionRecurLineItem::getLatestPeriodCondition('sl'),
      [
        1 => [implode(',', $membershipIDs), 'CommaSeparatedIntegers'],
        2 => [$recurID, 'Integer'],
      ]
    );

    return LatestPaymentPlan::getFlags($recurIDs);
  }

  /**
   * Adds the memberships that other contacts inherit from these, at every
   * level.
   *
   * @return int[]
   */
  private static function addInheritedMemberships(array $membershipIDs): array {
    $ownerIDs = $membershipIDs;
    while (!empty($ownerIDs)) {
      // Skip the ones found before, or memberships that own each other because
      // of wrong data would keep this going forever.
      $ownerIDs = array_values(array_diff(self::getMembershipIDsWhere('owner_membership_id', $ownerIDs), $membershipIDs));
      $membershipIDs = array_merge($membershipIDs, $ownerIDs);
    }

    return $membershipIDs;
  }

  /**
   * Gets memberships by one of their fields, test ones too.
   *
   * @return int[]
   */
  private static function getMembershipIDsWhere(string $field, array $values): array {
    return \Civi\Api4\Membership::get(FALSE)
      ->addSelect('id')
      ->addWhere($field, 'IN', $values)
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->addOrderBy('id')
      ->execute()
      ->column('id');
  }

  /**
   * @return int[]
   */
  private static function getIDs(string $query, array $params): array {
    $ids = array_column(CRM_Core_DAO::executeQuery($query, $params)->fetchAll(), 'id');
    $ids = array_unique(array_map('intval', $ids));
    sort($ids);

    return $ids;
  }

}
