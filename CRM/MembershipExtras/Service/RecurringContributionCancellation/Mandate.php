<?php

use CRM_MembershipExtras_Helper_RecurringContributionHelper as RecurringContributionHelper;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationException as CancellationException;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification as Classification;

/**
 * The Direct Debit mandate behind a recurring contribution.
 *
 * The extension of the payment processor knows the mandate, so it is asked
 * through two hooks: what uses the mandate, and to cancel it. What must happen
 * to the mandate is decided here, so the rule is the same for every processor.
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate {

  /**
   * There is no mandate, for example for a payment by cheque.
   */
  public const OUTCOME_NONE = 'none';

  /**
   * Nothing else uses the mandate, so it is cancelled too.
   */
  public const OUTCOME_CANCELLED = 'cancelled';

  /**
   * Something else is still paid with the mandate, so it stays.
   */
  public const OUTCOME_KEPT = 'kept';

  /**
   * A previous period is cancelled, so the payment provider is not contacted.
   */
  public const OUTCOME_NOT_TOUCHED = 'not_touched';

  /**
   * @var array
   */
  private $recurContribution;

  /**
   * @var \CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification
   */
  private $classification;

  /**
   * @var array
   */
  private $usage;

  /**
   * @var int[][]
   */
  private $submitted;

  /**
   * @var int[]
   */
  private $earlierPlanIDsWithSubscription = [];

  /**
   * @var bool
   */
  private $isStoppedByProvider = FALSE;

  public function __construct(Classification $classification) {
    $this->classification = $classification;
    $this->recurContribution = $this->getRecurContribution($classification->getRecurID(), $classification->getEarlierOpenPlanIDs());
    $this->usage = $this->askWhatUsesTheMandate($this->recurContribution);
    $this->submitted = $this->getSubmittedToGoCardless($this->usage);

    // An earlier period can have another payment processor. Then only the
    // extension of that one knows what was sent for collection.
    foreach ($classification->getEarlierOpenPlanIDs() as $planID) {
      $usage = $this->askWhatUsesTheMandate($this->getRecurContribution($planID));
      $this->submitted += $this->getSubmittedToGoCardless($usage);
      if ($usage['has_subscription']) {
        $this->earlierPlanIDsWithSubscription[] = $planID;
      }
    }
  }

  /**
   * What happens to the mandate when the recurring contribution is cancelled?
   *
   * @return string
   *   One of the OUTCOME constants.
   */
  public function getOutcome(): string {
    if ($this->classification->isOldPeriod()) {
      return $this->usage['has_mandate'] || $this->hasSubscription() ? self::OUTCOME_NOT_TOUCHED : self::OUTCOME_NONE;
    }
    if (!$this->usage['has_mandate']) {
      return self::OUTCOME_NONE;
    }

    return $this->getSharedWith() ? self::OUTCOME_KEPT : self::OUTCOME_CANCELLED;
  }

  /**
   * Which extension looks after the mandate?
   *
   * @return string|null
   *   For example gocardless or manual_direct_debit.
   */
  public function getProvider(): ?string {
    return $this->usage['provider'];
  }

  /**
   * Gets what else is paid with the mandate.
   *
   * Only what is still active counts. What is cancelled in the same action
   * doesn't.
   *
   * @return int[]
   *   Recurring contribution IDs.
   */
  public function getSharedWith(): array {
    $others = array_diff(array_map('intval', $this->usage['used_by']), $this->classification->getRecurIDsToCancel());

    return RecurringContributionHelper::filterActive(array_values(array_unique($others)));
  }

  /**
   * Is the money collected by a subscription that has to be stopped?
   */
  public function hasSubscription(): bool {
    return (bool) $this->usage['has_subscription'];
  }

  /**
   * Gets the earlier periods that GoCardless goes on collecting.
   *
   * It is only contacted for the latest period. That stops an earlier one too
   * when both have the same mandate and it is cancelled.
   *
   * @return int[]
   */
  public function getEarlierPlanIDsStillCollected(): array {
    $stoppedIDs = $this->getOutcome() === self::OUTCOME_CANCELLED ? array_map('intval', $this->usage['used_by']) : [];

    return array_values(array_diff($this->earlierPlanIDsWithSubscription, $stoppedIDs));
  }

  /**
   * Gets the contributions that were already sent to GoCardless.
   *
   * Only GoCardless collects them on its own.
   *
   * @return int[][]
   *   Contribution IDs, keyed by recurring contribution ID.
   */
  public function getSubmittedContributionIDs(): array {
    return $this->submitted;
  }

  private function getSubmittedToGoCardless(array $usage): array {
    return $usage['provider'] === 'gocardless' ? $usage['submitted'] : [];
  }

  /**
   * Can it be cancelled from CiviCRM?
   *
   * Not when a payment provider is involved and its extension doesn't say what
   * uses the mandate. An older version of the extension doesn't, and would
   * cancel a mandate that something else still uses.
   */
  public function canBeCancelled(): bool {
    return $this->classification->isOldPeriod() || $this->isPaidWithoutProvider() || $this->usage['provider'] !== NULL;
  }

  /**
   * Asks the extension of the payment processor to stop collecting.
   *
   * The payment provider is not contacted for a previous period.
   *
   * @throws \CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationException
   */
  public function cancel(): void {
    if ($this->classification->isOldPeriod()) {
      return;
    }
    if (!$this->canBeCancelled()) {
      throw new CancellationException(ts('The extension of the payment processor does not support it.'));
    }

    $recurContribution = $this->recurContribution;
    $recurContribution['is_mandate_shared'] = $this->getOutcome() === self::OUTCOME_KEPT;
    $isPaymentPlan = $this->classification->isPaymentPlan();
    $isSomethingToStop = $this->hasSubscription() || $this->getOutcome() === self::OUTCOME_CANCELLED;
    $isProcessed = NULL;
    $null = CRM_Utils_Hook::$_nullObject;
    CRM_Utils_Hook::singleton()->invoke(
      ['recurContribution', 'isMembershipextrasPaymentPlan', 'isProcessedExternallySuccessfully'],
      $recurContribution, $isPaymentPlan, $isProcessed,
      $null, $null, $null,
      'membershipextras_preRecurContributionCancellation'
    );

    // Without an answer there is nothing to do, but only when no payment
    // provider is involved. Otherwise the money could still be collected while
    // CiviCRM shows it as cancelled.
    if ($isProcessed === FALSE || ($isProcessed === NULL && !$this->isPaidWithoutProvider())) {
      throw new CancellationException(ts('The payment provider could not cancel it.'));
    }

    $this->isStoppedByProvider = $isProcessed && $isSomethingToStop && !$this->isPaidWithoutProvider();
  }

  /**
   * Did the payment provider cancel the mandate or the subscription?
   *
   * Nothing in CiviCRM can undo that.
   */
  public function isStoppedByProvider(): bool {
    return $this->isStoppedByProvider;
  }

  /**
   * Is it paid by hand, by a Direct Debit batch, or without a processor?
   */
  private function isPaidWithoutProvider(): bool {
    return empty($this->recurContribution['payment_processor_id'])
      || $this->recurContribution['payment_processor_id.class_name'] === 'Payment_Manual';
  }

  private function getRecurContribution(int $recurID, array $alsoCancellingIDs = []): array {
    $recurContribution = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('*', 'payment_processor_id:name', 'payment_processor_id.class_name', 'custom.*')
      ->addWhere('id', '=', $recurID)
      ->execute()
      ->single();

    return ['also_cancelling' => $alsoCancellingIDs] + $recurContribution;
  }

  private function askWhatUsesTheMandate(array $recurContribution): array {
    $usage = [
      // The extension that looks after the mandate.
      'provider' => NULL,
      'has_mandate' => FALSE,
      // Does the provider collect the money on its own, with a subscription?
      'has_subscription' => FALSE,
      // Every recurring contribution with this mandate, whatever its status.
      'used_by' => [],
      // The contributions already sent for collection, by recurring
      // contribution, for this one and for the ones in also_cancelling.
      'submitted' => [],
    ];
    $null = CRM_Utils_Hook::$_nullObject;
    CRM_Utils_Hook::singleton()->invoke(
      ['recurContribution', 'usage'],
      $recurContribution, $usage,
      $null, $null, $null, $null,
      'membershipextras_recurContributionMandateUsage'
    );

    return $usage;
  }

}
