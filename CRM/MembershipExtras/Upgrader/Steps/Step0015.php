<?php

class CRM_MembershipExtras_Upgrader_Steps_Step0015 {

  /**
   * Creates the membershipextras_term_flag table, and the flags of the renewals
   * that are unpaid at this moment.
   *
   * @return void
   */
  public function apply() {
    $base = new CRM_MembershipExtras_Upgrader();
    $base->init(['key' => CRM_MembershipExtras_ExtensionUtil::LONG_NAME]);
    $base->executeSqlFile('sql/upgrade/Step0015.sql');

    CRM_Utils_System::flushCache();

    (new CRM_MembershipExtras_Service_UnpaidRenewalFlagger())->run();
  }

}
