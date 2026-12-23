<?php

use CRM_MembershipExtras_Helper_RecurringContributionHelper as RecurringContributionHelper;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier as Classifier;
use CRM_MembershipExtras_Service_SupportedPaymentProcessors as SupportedPaymentProcessors;

/**
 * Makes CiviCRM's "Cancel auto-renew" link turn auto-renew off.
 *
 * CiviCRM shows it when a membership is edited or renewed. Its own page says
 * that a payment plan is cancelled, but the plan stays active and still renews.
 */
class CRM_MembershipExtras_Hook_BuildForm_CancelAutoRenewLink {

  /**
   * @var \CRM_Member_Form
   */
  private $form;

  public function __construct(CRM_Member_Form $form) {
    $this->form = $form;
  }

  public function buildForm() {
    if (!$this->form->getTemplateVars('cancelAutoRenew')) {
      return;
    }

    $recurContribution = $this->getRecurContribution();
    if ($recurContribution === NULL || !SupportedPaymentProcessors::isSupportedPaymentProcessor($recurContribution['payment_processor_id'])) {
      return;
    }

    $query = "reset=1&crid={$recurContribution['id']}&cid={$recurContribution['contact_id']}&context=contribution";
    if (RecurringContributionHelper::filterActive([$recurContribution['id']])) {
      $this->form->assign('cancelAutoRenew', CRM_Utils_System::url('civicrm/recurring-contribution/cancel', $query));
      return;
    }

    // A plan that is paid in full is Completed. There is nothing left to
    // cancel, but it can still renew. That is turned off for each line.
    if (Classifier::classify($recurContribution['id'])->isPaymentPlan()) {
      $url = $recurContribution['auto_renew'] ? CRM_Utils_System::url('civicrm/recurring-contribution/edit-lineitems', $query) : NULL;
      $this->form->assign('cancelAutoRenew', $url);
    }
  }

  private function getRecurContribution(): ?array {
    $recurID = CRM_Core_DAO::getFieldValue('CRM_Member_DAO_Membership', $this->form->_id, 'contribution_recur_id');
    if (!$recurID) {
      return NULL;
    }

    return \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('id', 'contact_id', 'payment_processor_id', 'auto_renew')
      ->addWhere('id', '=', $recurID)
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->execute()
      ->first();
  }

}
