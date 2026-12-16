<?php

use CRM_MembershipExtras_ExtensionUtil as ExtensionUtil;
use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;

/**
 * Creates the term flag of a renewal that is set up on a core form.
 *
 * The back office Renew form and contribution pages leave the membership's end
 * date alone when the renewal isn't paid yet. The flag tells the payment that
 * it still has to add the term.
 */
class CRM_MembershipExtras_Hook_PostProcess_MembershipTermFlag {

  private const FREE_CONTRIBUTIONS = 'freeContributionPageContributions';

  /**
   * Runs after the back office Renew form is saved without a payment plan.
   *
   * @param CRM_Member_Form_MembershipRenewal $form
   */
  public static function onMembershipRenewal($form): void {
    $contributionID = $form->getContributionID();
    if (empty($contributionID) || !self::isContributionPending($contributionID)) {
      return;
    }

    MembershipTermFlag::createForContribution($contributionID, (int) $form->getMembershipID(), MembershipTermFlag::SOURCE_RENEW_FORM);
  }

  /**
   * Runs after a contribution page is submitted.
   *
   * Core calls this before it takes a card payment, so the flag is there when
   * the payment completes. It calls it once more after the payment. By then the
   * contribution is Completed, and a new member isn't Pending any more.
   *
   * @param CRM_Contribute_Form_Contribution_Confirm $form
   */
  public static function onContributionPage($form): void {
    if (!empty($form->_ccid)) {
      // Pay Online: the page pays an existing invoice. The renewal that created
      // the invoice also created its flag, if it needed one.
      return;
    }

    $contributionID = (int) ($form->_values['contribution_id'] ?? 0);
    $membershipIDs = $form->_params['createdMembershipIDs'] ?? [];
    if (empty($contributionID) || empty($membershipIDs) || !self::isContributionPending($contributionID)) {
      return;
    }

    foreach ($membershipIDs as $membershipID) {
      MembershipTermFlag::createForContribution($contributionID, (int) $membershipID, MembershipTermFlag::SOURCE_CONTRIBUTION_PAGE);
    }
  }

  /**
   * Remembers a free contribution that a contribution page created.
   *
   * Core completes its order before it calls onContributionPage(), so its flags
   * are created when the order starts.
   *
   * @param CRM_Contribute_BAO_Contribution $contribution
   *
   * @see CRM_MembershipExtras_Hook_Config_OrderCompletion::onOrderCompleteStart()
   */
  public static function rememberFreeContribution($contribution): void {
    if (!empty($contribution->contribution_page_id) && (float) $contribution->total_amount === 0.0) {
      Civi::$statics[ExtensionUtil::LONG_NAME][self::FREE_CONTRIBUTIONS][(int) $contribution->id] = TRUE;
    }
  }

  /**
   * Creates the flags of a free contribution page renewal.
   *
   * @param int $contributionID
   * @param int[] $membershipIDs
   */
  public static function createForFreeContribution(int $contributionID, array $membershipIDs): void {
    if (empty(Civi::$statics[ExtensionUtil::LONG_NAME][self::FREE_CONTRIBUTIONS][$contributionID])) {
      return;
    }

    foreach ($membershipIDs as $membershipID) {
      MembershipTermFlag::createForContribution($contributionID, (int) $membershipID, MembershipTermFlag::SOURCE_CONTRIBUTION_PAGE);
    }
  }

  private static function isContributionPending(int $contributionID): bool {
    $statusID = CRM_Core_DAO::getFieldValue('CRM_Contribute_DAO_Contribution', $contributionID, 'contribution_status_id', 'id', TRUE);

    return CRM_Core_PseudoConstant::getName('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $statusID) === 'Pending';
  }

}
