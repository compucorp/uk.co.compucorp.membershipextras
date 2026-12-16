<?php

use CRM_MembershipExtras_Service_LatePaymentActivity as LatePaymentActivity;
use CRM_MembershipExtras_Setup_Manage_AbstractManager as AbstractManager;

/**
 * Managing the 'Payment received on cancelled plan' activity type.
 *
 * The GoCardless extension creates the same type, so it is matched on its name.
 * It stays when this extension is disabled or removed, because GoCardless and
 * the activities that were already added still use it.
 */
class CRM_MembershipExtras_Setup_Manage_LatePaymentActivityType extends AbstractManager {

  /**
   * @inheritDoc
   */
  public function create() {
    $existing = civicrm_api3('OptionValue', 'getcount', [
      'option_group_id' => 'activity_type',
      'name' => LatePaymentActivity::ACTIVITY_TYPE,
    ]);
    if ($existing) {
      return;
    }

    civicrm_api3('OptionValue', 'create', [
      'option_group_id' => 'activity_type',
      'name' => LatePaymentActivity::ACTIVITY_TYPE,
      'label' => 'Payment received on cancelled plan',
      'description' => 'A payment arrived after its plan, membership or event registration was cancelled. The payment was recorded and nothing else was changed.',
      'is_active' => 1,
      'is_reserved' => 1,
    ]);
  }

  /**
   * @inheritDoc
   */
  public function remove() {}

  /**
   * @inheritDoc
   */
  protected function toggle($status) {}

}
