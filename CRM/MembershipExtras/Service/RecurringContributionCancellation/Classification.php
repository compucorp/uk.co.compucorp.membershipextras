<?php

/**
 * What kind of recurring contribution is being cancelled, and what hangs on it.
 *
 * @see CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification {

  /**
   * A membership payment plan that nothing newer has replaced.
   */
  public const PLAN_LATEST = 'plan_latest';

  /**
   * A previous period: its memberships are paid through a newer plan now.
   */
  public const PLAN_OLD = 'plan_old';

  /**
   * Not a payment plan, but a membership points at it.
   */
  public const WITH_MEMBERSHIP = 'with_membership';

  /**
   * A donation, or anything else without a membership.
   */
  public const OTHER = 'other';

  /**
   * @param int $recurID
   * @param string $type
   *   One of the constants above.
   * @param int[] $membershipIDs
   *   The memberships that the cancellation is about, the ones inherited from
   *   them included. Always empty for an old period, which leaves them alone.
   * @param int[] $earlierOpenPlanIDs
   *   Previous periods that are still active and are cancelled along with it.
   * @param int|null $currentPlanID
   *   The plan that pays for the memberships now. Only for an old period.
   */
  public function __construct(
    private int $recurID,
    private string $type,
    private array $membershipIDs = [],
    private array $earlierOpenPlanIDs = [],
    private ?int $currentPlanID = NULL
  ) {}

  public function getRecurID(): int {
    return $this->recurID;
  }

  public function getType(): string {
    return $this->type;
  }

  public function isPaymentPlan(): bool {
    return in_array($this->type, [self::PLAN_LATEST, self::PLAN_OLD], TRUE);
  }

  public function isOldPeriod(): bool {
    return $this->type === self::PLAN_OLD;
  }

  public function hasMemberships(): bool {
    return !empty($this->membershipIDs);
  }

  /**
   * @return int[]
   */
  public function getMembershipIDs(): array {
    return $this->membershipIDs;
  }

  /**
   * @return int[]
   */
  public function getEarlierOpenPlanIDs(): array {
    return $this->earlierOpenPlanIDs;
  }

  public function getCurrentPlanID(): ?int {
    return $this->currentPlanID;
  }

  /**
   * Gets every recurring contribution that this cancellation cancels.
   *
   * @return int[]
   */
  public function getRecurIDsToCancel(): array {
    return array_merge([$this->recurID], $this->earlierOpenPlanIDs);
  }

}
