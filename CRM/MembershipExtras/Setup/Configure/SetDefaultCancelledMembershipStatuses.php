<?php

use CRM_MembershipExtras_Setup_Configure_ConfigurerInterface as ConfigurerInterface;

/**
 * Makes Cancelled and Deceased the membership statuses that count as
 * cancelled. The admin can change them on the Payment Plan Settings page.
 */
class CRM_MembershipExtras_Setup_Configure_SetDefaultCancelledMembershipStatuses implements ConfigurerInterface {

  public function apply() {
    CRM_MembershipExtras_Service_CancelledMembershipStatus::saveDefault();
  }

}
