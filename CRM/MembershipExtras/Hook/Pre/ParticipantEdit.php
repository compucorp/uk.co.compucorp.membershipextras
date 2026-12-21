<?php

use CRM_MembershipExtras_Hook_Config_OrderCompletion as OrderCompletion;

/**
 * Implements hook to be run before an event registration is edited.
 */
class CRM_MembershipExtras_Hook_Pre_ParticipantEdit {

  /**
   * @var int
   */
  private $id;

  /**
   * @var array
   */
  private $params;

  public function __construct(int $id, array &$params) {
    $this->id = $id;
    $this->params = &$params;
  }

  /**
   * Keeps a cancelled registration cancelled when its payment arrives late.
   *
   * Core sets every registration on a paid contribution to Registered, whatever
   * its status is.
   */
  public function preProcess(): void {
    if (OrderCompletion::isCancelledRegistration($this->id)) {
      unset($this->params['status_id']);
    }
  }

}
