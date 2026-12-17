<?php

/**
 * A recurring contribution could not be cancelled. Nothing changed in CiviCRM.
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationException extends CRM_Core_Exception {

  /**
   * @var bool
   */
  private $isStoppedByProvider;

  /**
   * @param string $message
   * @param bool $isStoppedByProvider
   *   Did the payment provider already cancel the mandate or the subscription?
   *   That can't be undone, so staff have to run the cancellation again.
   * @param \Throwable|null $previous
   */
  public function __construct(string $message, bool $isStoppedByProvider = FALSE, ?\Throwable $previous = NULL) {
    parent::__construct($message, 0, [], $previous);
    $this->isStoppedByProvider = $isStoppedByProvider;
  }

  public function isStoppedByProvider(): bool {
    return $this->isStoppedByProvider;
  }

}
