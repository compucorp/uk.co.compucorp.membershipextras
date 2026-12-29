<?php

/**
 * Finds the payment plan that a membership is on.
 */
class CRM_MembershipExtras_Helper_MembershipPaymentPlan {

  /**
   * Is the payment plan that the membership is on, or was last on, cancelled?
   *
   * The plan that the membership points at comes first. A cancellation removes
   * that link, and then the latest plan with a line for the membership counts.
   * A recurring contribution that isn't a payment plan has no such lines, so
   * the last one that paid for the membership is used.
   */
  public static function isCancelled(int $membershipID): bool {
    $statusID = CRM_Core_DAO::singleValueQuery("
      SELECT contribution_status_id
        FROM civicrm_contribution_recur
       WHERE id = COALESCE(
         (SELECT contribution_recur_id FROM civicrm_membership WHERE id = %1),
         (SELECT MAX(sl.contribution_recur_id)
            FROM membershipextras_subscription_line sl
      INNER JOIN civicrm_line_item li ON li.id = sl.line_item_id
           WHERE li.entity_table = 'civicrm_membership' AND li.entity_id = %1),
         (SELECT c.contribution_recur_id
            FROM civicrm_membership_payment mp
      INNER JOIN civicrm_contribution c ON c.id = mp.contribution_id
           WHERE mp.membership_id = %1
        ORDER BY c.id DESC
           LIMIT 1)
       )
    ", [1 => [$membershipID, 'Integer']]);

    return (int) $statusID === (int) CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', 'Cancelled');
  }

}
