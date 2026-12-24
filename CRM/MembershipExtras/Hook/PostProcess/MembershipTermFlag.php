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

  private const PAGE_SUBMITTED = 'contributionPageSubmitted';
  private const PAGE_CONTRIBUTIONS = 'contributionPageContributions';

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
    if (empty($contributionID) || !self::isContributionPending($contributionID)) {
      return;
    }

    foreach (self::getMembershipsPaidBy($contributionID) as $membershipID) {
      MembershipTermFlag::createForContribution($contributionID, $membershipID, MembershipTermFlag::SOURCE_CONTRIBUTION_PAGE);
    }
  }

  /**
   * Gets the memberships on a contribution's line items.
   *
   * The form's createdMembershipIDs can't be used: since CiviCRM 6.20 it only
   * has the memberships that the page created, not the ones it renews.
   *
   * @param int $contributionID
   *
   * @return int[]
   */
  private static function getMembershipsPaidBy(int $contributionID): array {
    $lineItem = CRM_Core_DAO::executeQuery(
      "SELECT DISTINCT entity_id FROM civicrm_line_item
        WHERE contribution_id = %1 AND entity_table = 'civicrm_membership' AND entity_id IS NOT NULL",
      [1 => [$contributionID, 'Integer']]
    );

    $membershipIDs = [];
    while ($lineItem->fetch()) {
      $membershipIDs[] = (int) $lineItem->entity_id;
    }

    return $membershipIDs;
  }

  /**
   * Runs when the last form of a contribution page is built.
   *
   * That is also done in the request that submits the page, before it creates
   * the contribution. Webforms never build this form. They also set a
   * contribution page on their contributions, but create their own flags.
   */
  public static function onContributionPageBuilt(): void {
    Civi::$statics[ExtensionUtil::LONG_NAME][self::PAGE_SUBMITTED] = TRUE;
  }

  /**
   * Remembers a contribution that a contribution page created in this request.
   *
   * Core doesn't always call onContributionPage() before it completes the
   * order: not when the contribution is free, and not when the membership is a
   * separate payment next to a donation of nothing. So the flags of a page that
   * is paid at once are created when the order starts.
   *
   * @param CRM_Contribute_BAO_Contribution $contribution
   *
   * @see CRM_MembershipExtras_Hook_Config_OrderCompletion::onOrderCompleteStart()
   */
  public static function rememberPageContribution($contribution): void {
    $isPageSubmitted = !empty(Civi::$statics[ExtensionUtil::LONG_NAME][self::PAGE_SUBMITTED]);
    if ($isPageSubmitted && !empty($contribution->contribution_page_id)) {
      Civi::$statics[ExtensionUtil::LONG_NAME][self::PAGE_CONTRIBUTIONS][(int) $contribution->id] = TRUE;
    }
  }

  /**
   * Creates the flags of a contribution page renewal that is paid at once.
   *
   * @param int $contributionID
   * @param int[] $membershipIDs
   */
  public static function createForPageContribution(int $contributionID, array $membershipIDs): void {
    if (empty(Civi::$statics[ExtensionUtil::LONG_NAME][self::PAGE_CONTRIBUTIONS][$contributionID])) {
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
