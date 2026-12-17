<?php

class CRM_MembershipExtras_Upgrader_Steps_Step0016 {

  /**
   * Prepares the site for payments that arrive after a cancellation.
   *
   * @return void
   */
  public function apply() {
    (new CRM_MembershipExtras_Setup_Manage_LatePaymentActivityType())->create();
    (new CRM_MembershipExtras_Setup_Configure_SetDefaultCancelledMembershipStatuses())->apply();
  }

}
