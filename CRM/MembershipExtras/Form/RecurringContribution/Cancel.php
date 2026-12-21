<?php

use CRM_MembershipExtras_Helper_RecurringContributionHelper as RecurringContributionHelper;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier as Classifier;

/**
 * QuickForm used to cancel memberships.
 */
class CRM_MembershipExtras_Form_RecurringContribution_Cancel extends CRM_Core_Form {

  /**
   * ID of recurring contribution to be cancelled.
   *
   * @var int
   */
  private $id;

  /**
   * The recurring contribution to be cancelled data.
   * @var array
   */
  private $recurContribution;

  /**
   * ID of contact from where contributions is being cancelled.
   *
   * @var int
   */
  private $contactID;

  /**
   * @var bool
   */
  private $isOfflinePaymentProcessor;

  /**
   * @var bool
   */
  private $isMembershipextrasPaymentPlan;

  /**
   * @inheritdoc
   */
  public function preProcess() {
    $this->id = CRM_Utils_Request::retrieve('crid', 'Positive', $this, TRUE);
    $this->contactID = CRM_Utils_Request::retrieve('cid', 'Positive', $this);

    $this->recurContribution = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('payment_processor_id', 'payment_processor_id:name', 'contribution_status_id:label', 'custom.*')
      ->addWhere('id', '=', $this->id)
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->execute()
      ->first();
    if (empty($this->recurContribution)) {
      CRM_Core_Error::statusBounce(ts('Recurring contribution #%1 was not found.', [1 => $this->id]));
    }
    // The Cancel link is not offered for these, but the address can be typed.
    if (!RecurringContributionHelper::filterActive([$this->id])) {
      CRM_Core_Error::statusBounce(ts('Recurring contribution #%1 is %2, so it cannot be cancelled.', [
        1 => $this->id,
        2 => $this->recurContribution['contribution_status_id:label'],
      ]));
    }

    // These two payment processors are special case given they are both are not external payment processors.
    $this->isOfflinePaymentProcessor = in_array($this->recurContribution['payment_processor_id:name'], ['Offline Recurring Contribution', 'Direct Debit']);
    $this->assign('isOfflinePaymentProcessor', $this->isOfflinePaymentProcessor);

    // If the is_active field is not set, it means this recurring contribution was not created using Membershipextras
    // and might have been created using different method such as using Contribution Pages.
    $this->isMembershipextrasPaymentPlan = $this->recurContribution['payment_plan_extra_attributes.is_active'] !== NULL;
    $this->assign('isMembershipextrasPaymentPlan', $this->isMembershipextrasPaymentPlan);
  }

  /**
   * @inheritdoc
   */
  public function buildQuickForm() {
    if (Classifier::classify($this->id)->isPaymentPlan()) {
      $this->setTitle(ts('Cancel Payment Plan #%1', [1 => $this->id]));
    }
    else {
      $this->setTitle(ts('Cancel Recurring Contribution #%1', [1 => $this->id]));
    }

    if ($this->isMembershipextrasPaymentPlan) {
      $this->add(
        'checkbox',
        'cancel_pending_installments',
        ts('Do you wish to cancel any pending instalment contribution?'),
        '',
        FALSE
      );

      $this->add(
        'checkbox',
        'cancel_memberships',
        ts('Do you wish to cancel any linked membership?'),
        '',
        FALSE
      );
    }

    $this->addButtons([
      [
        'type' => 'submit',
        'name' => ts('Yes'),
        'isDefault' => TRUE,
      ],
      [
        'type' => 'cancel',
        'name' => ts('No'),
      ],
    ]);
  }

  /**
   * @@inheritdoc
   */
  public function postProcess() {
    $submittedValues = $this->controller->exportValues($this->_name);

    if (!$this->isOfflinePaymentProcessor) {
      $isProcessedExternallySuccessfully = $this->invokePreRecurContributionCancellationHook();
      if ($isProcessedExternallySuccessfully === FALSE) {
        CRM_Core_Session::setStatus(ts('An error occurred while trying to cancel this recurring contribution.'), ts('Cancellation Failed'), 'error');
        return;
      }
    }

    $transaction = new CRM_Core_Transaction();
    try {
      if (!empty($submittedValues['cancel_memberships'])) {
        $this->cancelMemberships();
      }

      if (!empty($submittedValues['cancel_pending_installments'])) {
        $this->cancelPendingInstallments();
      }

      $this->cancelRecurringContribution();

      $transaction->commit();
    }
    catch (Exception $e) {
      $transaction->rollback();
      CRM_Core_Session::setStatus(ts('An error occurred while trying to cancel this recurring contribution: ') . ':' . $e->getMessage(), ts('Cancellation Failed'), 'error');
    }
  }

  private function invokePreRecurContributionCancellationHook() {
    $nullObject = CRM_Utils_Hook::$_nullObject;
    $isProcessedExternallySuccessfully = FALSE;
    CRM_Utils_Hook::singleton()->invoke(
      ['recurContribution', 'isMembershipextrasPaymentPlan', 'isProcessedExternallySuccessfully'],
      $this->recurContribution, $this->isMembershipextrasPaymentPlan, $isProcessedExternallySuccessfully,
      $nullObject, $nullObject, $nullObject,
      'membershipextras_preRecurContributionCancellation'
    );

    return $isProcessedExternallySuccessfully;
  }

  /**
   * Cancels memberships being payed for with the current recurring
   * contribution.
   */
  private function cancelMemberships() {
    civicrm_api3('MembershipPayment', 'get', [
      'sequential' => 1,
      'contribution_id.contribution_recur_id.id' => $this->id,
      'options' => ['limit' => 0],
      'api.Membership.create' => [
        'id' => '$value.membership_id',
        'is_override' => 1,
        'status_override_end_date' => '',
        'status_id' => 'Cancelled',
      ],
    ]);
  }

  /**
   * Cancels pending contributions associated to current recurring contribution.
   */
  private function cancelPendingInstallments() {
    civicrm_api3('Contribution', 'get', [
      'sequential' => 1,
      'contribution_recur_id' => $this->id,
      'contact_id' => $this->contactId,
      'contribution_status_id' => 'Pending',
      'options' => ['limit' => 0],
      'api.Contribution.create' => [
        'id' => '$value.id',
        'contribution_status_id' => 'Cancelled',
        'cancel_date' => date('Y-m-d H:i:s'),
        'cancel_reason' => 'Cancelled because related recurring contribution was cancelled.',
      ],
    ]);
  }

  /**
   * Cancels current recurring contribution.
   */
  private function cancelRecurringContribution() {
    civicrm_api3('ContributionRecur', 'cancel', [
      'id' => $this->id,
    ]);
  }

}
