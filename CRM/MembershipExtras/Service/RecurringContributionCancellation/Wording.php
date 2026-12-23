<?php

use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification as Classification;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier as Classifier;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate as Mandate;

/**
 * Texts that both the cancel form and the activity use.
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_Wording {

  /**
   * Says what happens to the mandate.
   */
  public static function describeMandate(Mandate $mandate): string {
    $isGoCardless = $mandate->getProvider() === 'gocardless';

    switch ($mandate->getOutcome()) {
      case Mandate::OUTCOME_CANCELLED:
        return $isGoCardless ? ts('GoCardless mandate cancelled') : ts('Mandate set to 0C, ready for the next cancellations batch');

      case Mandate::OUTCOME_KEPT:
        $users = [1 => self::listRecurringContributions($mandate->getSharedWith())];
        if ($isGoCardless && $mandate->hasSubscription()) {
          return ts('GoCardless subscription cancelled. Mandate left active, still used by %1', $users);
        }

        return $isGoCardless ? ts('GoCardless mandate left active, still used by %1', $users) : ts('Mandate left active, still used by %1', $users);

      case Mandate::OUTCOME_NOT_TOUCHED:
        if ($mandate->hasSubscription()) {
          return ts('GoCardless not contacted, its subscription stays active');
        }

        return $isGoCardless ? ts('GoCardless not contacted, mandate stays active') : ts('Mandate not changed');

      default:
        // Older records can have a subscription and no stored mandate.
        return $mandate->hasSubscription() ? ts('GoCardless subscription cancelled') : ts('Nothing sent to a payment provider');
    }
  }

  /**
   * Names the earlier periods that GoCardless goes on collecting.
   *
   * @return string[]
   */
  public static function describeEarlierSubscriptions(Mandate $mandate): array {
    return array_map(
      fn($planID) => ts('GoCardless not contacted for plan #%1, its subscription stays active', [1 => $planID]),
      $mandate->getEarlierPlanIDsStillCollected()
    );
  }

  /**
   * Names recurring contributions, for example "plan #1301 and donation #2044".
   *
   * @param int[] $recurIDs
   */
  public static function listRecurringContributions(array $recurIDs): string {
    return self::joinWithAnd(array_map([self::class, 'nameRecurringContribution'], $recurIDs));
  }

  private static function nameRecurringContribution(int $recurID): string {
    switch (Classifier::classify($recurID)->getType()) {
      case Classification::OTHER:
        return ts('donation #%1', [1 => $recurID]);

      case Classification::WITH_MEMBERSHIP:
        return ts('recurring contribution #%1', [1 => $recurID]);

      default:
        return ts('plan #%1', [1 => $recurID]);
    }
  }

  /**
   * @param string[] $items
   */
  public static function joinWithAnd(array $items): string {
    $last = array_pop($items);

    return $items ? ts('%1 and %2', [1 => implode(', ', $items), 2 => $last]) : (string) $last;
  }

}
