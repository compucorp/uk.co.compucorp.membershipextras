<?php

class CRM_MembershipExtras_Upgrader_Steps_Step0017 {

  /**
   * Creates the 'Payment Plan Cancelled' activity type.
   *
   * @return void
   */
  public function apply() {
    (new CRM_MembershipExtras_Setup_Manage_PaymentPlanActivityTypes())->create();
  }

}
