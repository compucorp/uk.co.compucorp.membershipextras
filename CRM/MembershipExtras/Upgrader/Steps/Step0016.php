<?php

class CRM_MembershipExtras_Upgrader_Steps_Step0016 {

  /**
   * Chooses the membership statuses that count as cancelled.
   *
   * @return void
   */
  public function apply() {
    (new CRM_MembershipExtras_Setup_Configure_SetDefaultCancelledMembershipStatuses())->apply();
  }

}
