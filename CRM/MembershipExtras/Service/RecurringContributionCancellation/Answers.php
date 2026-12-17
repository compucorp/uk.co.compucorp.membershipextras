<?php

/**
 * What staff answered on the cancel form.
 */
class CRM_MembershipExtras_Service_RecurringContributionCancellation_Answers {

  public const REASON_LEAVING = 'member_leaving';

  public const REASON_PAY_ANOTHER_WAY = 'pay_another_way';

  public const END_DATE_KEEP = 'keep';

  public const END_DATE_TODAY = 'today';

  public const END_DATE_OTHER = 'date';

  public const INSTALMENTS_CANCEL = 'cancel';

  public const INSTALMENTS_LEAVE = 'leave';

  /**
   * @param string $reason
   *   Why it is cancelled. Not used without memberships.
   * @param string $endDateOption
   *   When the memberships end. Only used when the member is leaving.
   * @param string|null $endDate
   *   The date that goes with END_DATE_OTHER, as Y-m-d.
   * @param string $instalments
   *   What to do with the unpaid instalments. Only used for a payment plan.
   */
  public function __construct(
    private string $reason = self::REASON_LEAVING,
    private string $endDateOption = self::END_DATE_KEEP,
    private ?string $endDate = NULL,
    private string $instalments = self::INSTALMENTS_CANCEL
  ) {}

  /**
   * @return string[]
   *   The reasons as staff see them. This text is stored as the cancel reason.
   */
  public static function getReasonLabels(): array {
    return [
      self::REASON_LEAVING => ts('The member is leaving'),
      self::REASON_PAY_ANOTHER_WAY => ts('The member will pay another way'),
    ];
  }

  public function getReasonLabel(): string {
    return self::getReasonLabels()[$this->reason];
  }

  public function isMemberLeaving(): bool {
    return $this->reason === self::REASON_LEAVING;
  }

  /**
   * Gets the date that the memberships have to end on.
   *
   * @return string|null
   *   As Y-m-d, or NULL to keep the end dates.
   */
  public function getNewEndDate(): ?string {
    if (!$this->isMemberLeaving()) {
      return NULL;
    }

    switch ($this->endDateOption) {
      case self::END_DATE_TODAY:
        return CRM_Utils_Time::date('Y-m-d');

      case self::END_DATE_OTHER:
        return $this->endDate;

      default:
        return NULL;
    }
  }

  public function areInstalmentsCancelled(): bool {
    return $this->instalments === self::INSTALMENTS_CANCEL;
  }

}
