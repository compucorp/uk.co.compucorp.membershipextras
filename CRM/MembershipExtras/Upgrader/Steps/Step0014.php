<?php

/**
 * Sets the stored error mode of the renewal queues to 'delete'.
 *
 * The renewal jobs used to create these queues with error mode 'abort', and
 * Civi::queue() keeps loading that stored mode on later runs. The renewal
 * runner now sets its own error mode, but the stored spec is updated as well
 * so it no longer contradicts the code.
 */
class CRM_MembershipExtras_Upgrader_Steps_Step0014 {

  public function apply() {
    \Civi\Api4\Queue::update(FALSE)
      ->addWhere('name', 'IN', [
        'membershipextras_offline_renewal',
        'membershipextras_paymentscheme_renewal',
      ])
      ->addValue('error', 'delete')
      ->execute();

    return TRUE;
  }

}
