<?php

use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;

/**
 * Creates the term flags of the renewals that were set up before term flags
 * existed and are still unpaid.
 *
 * Without a flag their payment would no longer extend the membership. A flag on
 * anything else would add a year too many, so a flag is only created when the
 * records show that it is a renewal and that its term wasn't given yet. What
 * isn't clear is written to the CiviCRM log, for staff to check.
 *
 * Runs once, when the extension is upgraded.
 */
class CRM_MembershipExtras_Service_UnpaidRenewalFlagger {

  public const FLAG = 'flag';
  public const NO_FLAG = 'no_flag';
  public const CHECK_BY_HAND = 'check_by_hand';

  /**
   * How long before the renewal was set up to look at the old end date.
   *
   * In summer a payment plan's creation date is an hour ahead of the change
   * log, and the membership log often keeps only the day. Both make the new
   * end date look like the old one when they are compared too closely.
   */
  private const MARGIN = '-1 day';

  /**
   * An end date that moved by less than this wasn't moved by a whole term.
   */
  private const SHORTEST_TERM_DAYS = 60;

  /**
   * The part of a term that has to be left to call it a full one.
   */
  private const FULL_TERM = 0.9;

  private const UNIT_DAYS = ['day' => 1, 'month' => 30, 'year' => 365];

  /**
   * How the renewal job starts the source of the contributions it creates.
   */
  private const RENEWAL_JOB_SOURCES = ['Offline Autorenewal', 'Payment Scheme Autorenewal'];

  /**
   * Text in the source of a contribution from the back office Renew form.
   */
  private const RENEW_FORM_SOURCE = 'Offline membership renewal';

  /**
   * Creates the flags.
   *
   * @return array
   *   The number of records for each outcome.
   */
  public function run(): array {
    $totals = [self::FLAG => 0, self::NO_FLAG => 0, self::CHECK_BY_HAND => 0];
    foreach ($this->getDecisions() as $decision) {
      $totals[$decision['outcome']]++;

      if ($decision['outcome'] === self::FLAG) {
        $this->createFlag($decision);
      }
      if ($decision['outcome'] === self::CHECK_BY_HAND) {
        Civi::log()->warning("Term flags: check this unpaid renewal by hand. {$this->describe($decision)}. {$decision['reason']}");
      }
    }
    Civi::log()->info("Term flags: {$totals[self::FLAG]} created for unpaid renewals, {$totals[self::NO_FLAG]} unpaid records don't need one, {$totals[self::CHECK_BY_HAND]} to check by hand");

    return $totals;
  }

  /**
   * Decides for every unpaid contribution or payment plan, per membership.
   *
   * Changes nothing, so it can also be used to see what run() would do.
   *
   * @return array
   */
  public function getDecisions(): array {
    $candidates = $this->getCandidates();
    $this->addContributionCreationDates($candidates);
    $endDates = $this->getEndDateHistory(array_unique(array_column($candidates, 'membership_id')));

    foreach ($candidates as &$candidate) {
      [$candidate['outcome'], $candidate['reason']] = $this->decide($candidate, $endDates[$candidate['membership_id']] ?? []);
    }

    return $candidates;
  }

  /**
   * Gets the unpaid contributions that pay for a membership.
   *
   * The instalments of a payment plan are one candidate, because the flag goes
   * on the plan.
   */
  private function getCandidates(): array {
    $rows = CRM_Core_DAO::executeQuery(
      "SELECT c.id AS contribution_id, c.receive_date, c.source, c.contribution_page_id,
              m.id AS membership_id, m.join_date, m.end_date, mt.duration_unit, mt.duration_interval,
              cr.id AS plan_id, cr.create_date AS plan_created, pa.id AS is_payment_plan
         FROM civicrm_contribution c
         JOIN (
                SELECT contribution_id, entity_id AS membership_id FROM civicrm_line_item
                 WHERE entity_table = 'civicrm_membership' AND contribution_id IS NOT NULL
                 UNION
                SELECT contribution_id, membership_id FROM civicrm_membership_payment
              ) cm ON cm.contribution_id = c.id
         JOIN civicrm_membership m ON m.id = cm.membership_id
         JOIN civicrm_membership_status ms ON ms.id = m.status_id
         JOIN civicrm_membership_type mt ON mt.id = m.membership_type_id
    LEFT JOIN civicrm_contribution_recur cr ON cr.id = c.contribution_recur_id
    LEFT JOIN civicrm_value_payment_plan_extra_attributes pa ON pa.entity_id = cr.id
        WHERE c.contribution_status_id IN (%1)
          AND c.is_test = 0
          AND ms.name <> 'Pending'
          AND m.status_id NOT IN (%3)
          AND m.end_date IS NOT NULL
          AND m.owner_membership_id IS NULL
          AND (cr.id IS NULL OR cr.contribution_status_id <> %2)
     ORDER BY c.id",
      [
        1 => [implode(',', $this->getUnpaidStatusIDs()), 'CommaSeparatedIntegers'],
        2 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', 'Cancelled'), 'Integer'],
        3 => [implode(',', CRM_MembershipExtras_Service_CancelledMembershipStatus::getIDs()), 'CommaSeparatedIntegers'],
      ]
    );

    $candidates = [];
    while ($rows->fetch()) {
      $planID = empty($rows->is_payment_plan) ? NULL : (int) $rows->plan_id;
      $key = ($planID ? "plan $planID" : "contribution {$rows->contribution_id}") . " membership {$rows->membership_id}";
      $candidates[$key] ??= [
        'contribution_id' => (int) $rows->contribution_id,
        'plan_id' => $planID,
        'membership_id' => (int) $rows->membership_id,
        'join_date' => $rows->join_date,
        'end_date' => $rows->end_date,
        'term_days' => (self::UNIT_DAYS[$rows->duration_unit] ?? 365) * (int) $rows->duration_interval,
        'created' => $planID ? $rows->plan_created : NULL,
        'receive_date' => $rows->receive_date,
        'is_from_job' => $this->isFromRenewalJob($rows->source),
        'is_renewal' => $this->isRenewal($rows->source, $rows->contribution_page_id),
        'is_plan_paid' => FALSE,
      ];
    }
    $this->addPaymentPlanDetails($candidates);

    return $candidates;
  }

  /**
   * Looks at all the instalments of the payment plans.
   *
   * Pay Online replaces the source of the instalment it pays, so one instalment
   * can't tell who made the plan.
   */
  private function addPaymentPlanDetails(array &$candidates): void {
    $planIDs = array_unique(array_filter(array_column($candidates, 'plan_id')));
    if (empty($planIDs)) {
      return;
    }

    $rows = CRM_Core_DAO::executeQuery(
      'SELECT contribution_recur_id, source, contribution_page_id, contribution_status_id
         FROM civicrm_contribution
        WHERE contribution_recur_id IN (%1)',
      [1 => [implode(',', $planIDs), 'CommaSeparatedIntegers']]
    );
    $completedStatusID = (int) CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', 'Completed');
    $plans = [];
    while ($rows->fetch()) {
      $plan = &$plans[(int) $rows->contribution_recur_id];
      $plan['is_from_job'] = !empty($plan['is_from_job']) || $this->isFromRenewalJob($rows->source);
      $plan['is_renewal'] = !empty($plan['is_renewal']) || $this->isRenewal($rows->source, $rows->contribution_page_id);
      $plan['is_plan_paid'] = !empty($plan['is_plan_paid']) || (int) $rows->contribution_status_id === $completedStatusID;
      unset($plan);
    }
    foreach ($candidates as &$candidate) {
      if ($candidate['plan_id']) {
        $candidate = array_merge($candidate, $plans[$candidate['plan_id']] ?? []);
      }
    }
  }

  /**
   * Decides if a candidate needs a flag.
   *
   * @param array $candidate
   * @param array $history
   *   See getEndDateHistory().
   *
   * @return array
   *   The outcome and the reason.
   */
  private function decide(array $candidate, array $history): array {
    if ($candidate['is_from_job']) {
      return [self::NO_FLAG, 'The renewal job gave the term'];
    }

    $setUp = strtotime($candidate['created'] ?? $candidate['receive_date'] ?? '');
    if (!$setUp || empty($history)) {
      return [self::CHECK_BY_HAND, 'There is nothing to compare its end date with'];
    }

    $before = strtotime(self::MARGIN, $setUp);
    $daysLeft = (strtotime($candidate['end_date']) - $setUp) / 86400;
    if (strtotime($history['first_entry']) > $before) {
      if ($history['is_creation_logged'] || $this->isJoinedAfter($candidate['join_date'], $before)) {
        return [self::NO_FLAG, 'It is a sign-up'];
      }
      if ($daysLeft > $candidate['term_days'] * self::FULL_TERM) {
        return [self::NO_FLAG, 'It has a full term from the moment it was set up'];
      }
    }

    $endDateBefore = NULL;
    $changedSince = FALSE;
    foreach ($history['end_dates'] as [$date, $endDate]) {
      if (strtotime($date) < $before) {
        $endDateBefore = $endDate;
      }
      elseif ($endDate !== $candidate['end_date']) {
        $changedSince = TRUE;
      }
    }
    if ($endDateBefore === NULL) {
      return [self::CHECK_BY_HAND, 'The logs do not go back to before it was set up'];
    }

    $daysMoved = (int) round((strtotime($candidate['end_date']) - strtotime($endDateBefore)) / 86400);
    if ($daysMoved > self::SHORTEST_TERM_DAYS) {
      return [self::NO_FLAG, 'The term was given when it was set up, or since'];
    }
    if ($daysMoved !== 0 || $changedSince) {
      return [self::CHECK_BY_HAND, "The end date was changed after it was set up: $endDateBefore became {$candidate['end_date']}"];
    }

    if ($candidate['is_plan_paid']) {
      return [self::NO_FLAG, 'An instalment of the plan is already paid'];
    }
    if (strtotime($candidate['end_date']) < strtotime('-1 year', CRM_Utils_Time::strtotime('today'))) {
      return [self::CHECK_BY_HAND, 'The membership ended more than a year ago'];
    }
    if ($daysLeft > $candidate['term_days'] / 2) {
      // Nobody renews that early. Staff gave the term before the member sent the
      // form, or the member sent the form twice.
      return [self::CHECK_BY_HAND, 'More than half of its term was left when the renewal was set up, so the term may be given already'];
    }
    if (!$candidate['is_renewal']) {
      return [self::CHECK_BY_HAND, 'Nothing shows that it is a renewal, it can be a contribution added by hand'];
    }

    return [self::FLAG, 'It is an unpaid renewal and its term was not given yet'];
  }

  /**
   * Finds out when the contributions without a payment plan were created.
   *
   * CiviCRM doesn't store that, so it comes from the change log. The log table
   * has no useful index and can be very large, so it is read once, not once per
   * contribution. Without a change log, the contribution's own date is used.
   */
  private function addContributionCreationDates(array &$candidates): void {
    $contributionIDs = [];
    foreach ($candidates as $candidate) {
      if (!$candidate['plan_id']) {
        $contributionIDs[] = $candidate['contribution_id'];
      }
    }
    $logTable = $this->getChangeLogTable('civicrm_contribution');
    if (empty($contributionIDs) || $logTable === NULL) {
      return;
    }

    $ids = $this->createTemporaryIDTable($contributionIDs);
    $rows = CRM_Core_DAO::executeQuery("
      SELECT STRAIGHT_JOIN l.id, MIN(l.log_date) AS created
        FROM $logTable l
        JOIN $ids ids ON ids.id = l.id
       WHERE l.log_action = 'Insert'
    GROUP BY l.id
    ");
    $created = [];
    while ($rows->fetch()) {
      $created[(int) $rows->id] = $rows->created;
    }
    foreach ($candidates as &$candidate) {
      if (!$candidate['plan_id']) {
        $candidate['created'] = $created[$candidate['contribution_id']] ?? NULL;
      }
    }
  }

  /**
   * Gets every end date that the memberships had.
   *
   * The change log comes first, because it also has the changes that the
   * renewal job made. The membership log is used where the change log doesn't
   * go back far enough. Entries without an end date are left out: payments used
   * to write those to the membership log, while the membership kept its date.
   *
   * @param int[] $membershipIDs
   *
   * @return array
   *   Keyed by membership ID, with keys:
   *   - first_entry: the date of the oldest entry.
   *   - is_creation_logged: is that entry the creation of the membership? An
   *     imported membership has none, and a change log can be switched on
   *     later.
   *   - end_dates: list of [date of the change, end date], oldest first.
   */
  private function getEndDateHistory(array $membershipIDs): array {
    if (empty($membershipIDs)) {
      return [];
    }

    $ids = $this->createTemporaryIDTable($membershipIDs);
    $history = [];
    $rows = CRM_Core_DAO::executeQuery("
      SELECT ml.membership_id, ml.modified_date AS date, ml.end_date
        FROM civicrm_membership_log ml
        JOIN $ids ids ON ids.id = ml.membership_id
    ORDER BY ml.membership_id, ml.id
    ");
    $membershipLog = [];
    while ($rows->fetch()) {
      $membershipLog[(int) $rows->membership_id][] = [$rows->date, $rows->end_date];
    }

    $changeLog = [];
    $logTable = $this->getChangeLogTable('civicrm_membership');
    if ($logTable !== NULL) {
      $rows = CRM_Core_DAO::executeQuery("
        SELECT STRAIGHT_JOIN l.id, l.log_date AS date, l.log_action, l.end_date
          FROM $logTable l
          JOIN $ids ids ON ids.id = l.id
         WHERE l.log_action <> 'Delete'
      ");
      while ($rows->fetch()) {
        $changeLog[(int) $rows->id][] = [$rows->date, $rows->end_date, $rows->log_action];
      }
    }

    $hasEndDate = fn($entry) => !empty($entry[1]);
    foreach ($membershipIDs as $membershipID) {
      $changes = $changeLog[$membershipID] ?? [];
      usort($changes, fn($a, $b) => strcmp($a[0], $b[0]));
      $firstChange = $changes[0] ?? NULL;
      $isCreationLogged = $firstChange !== NULL && $firstChange[2] === 'Insert';
      $older = array_filter(
        $membershipLog[$membershipID] ?? [],
        fn($entry) => !empty($entry[0]) && ($firstChange === NULL || (!$isCreationLogged && $entry[0] < $firstChange[0]))
      );
      $endDates = array_merge(array_values($older), array_map(fn($change) => [$change[0], $change[1]], $changes));
      if (empty($endDates)) {
        continue;
      }
      $history[$membershipID] = [
        'first_entry' => $endDates[0][0],
        'is_creation_logged' => $isCreationLogged,
        'end_dates' => array_values(array_filter($endDates, $hasEndDate)),
      ];
    }

    return $history;
  }

  /**
   * Gets the change log table of a table, with its database.
   *
   * @return string|null
   *   NULL if the site doesn't keep a change log.
   */
  private function getChangeLogTable(string $table): ?string {
    $dsn = defined('CIVICRM_LOGGING_DSN') ? CRM_Utils_SQL::autoSwitchDSN(CIVICRM_LOGGING_DSN) : CRM_Utils_SQL::autoSwitchDSN(CIVICRM_DSN);
    $database = DB::parseDSN($dsn)['database'];
    $exists = CRM_Core_DAO::singleValueQuery(
      'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %1 AND TABLE_NAME = %2',
      [
        1 => [$database, 'String'],
        2 => ["log_$table", 'String'],
      ]
    );

    return $exists ? "`$database`.`log_$table`" : NULL;
  }

  /**
   * Did the member join after a moment? The join date has no time, so its whole
   * day counts.
   */
  private function isJoinedAfter(?string $joinDate, int $time): bool {
    return !empty($joinDate) && strtotime("$joinDate 23:59:59") > $time;
  }

  private function createTemporaryIDTable(array $ids): string {
    $table = CRM_Utils_SQL_TempTable::build()->setCategory('termflag')->createWithColumns('id INT UNSIGNED NOT NULL PRIMARY KEY')->getName();
    foreach (array_chunk(array_unique($ids), 1000) as $chunk) {
      CRM_Core_DAO::executeQuery("INSERT INTO $table (id) VALUES (" . implode('), (', array_map('intval', $chunk)) . ')');
    }

    return $table;
  }

  private function createFlag(array $decision): void {
    if ($decision['plan_id']) {
      MembershipTermFlag::createForPaymentPlan($decision['plan_id'], $decision['membership_id'], MembershipTermFlag::SOURCE_RELEASE_FILL);
      return;
    }

    MembershipTermFlag::createForContribution($decision['contribution_id'], $decision['membership_id'], MembershipTermFlag::SOURCE_RELEASE_FILL);
  }

  private function describe(array $decision): string {
    $plan = $decision['plan_id'] ? ", payment plan {$decision['plan_id']}" : '';

    return "Contribution {$decision['contribution_id']}{$plan}, membership {$decision['membership_id']}";
  }

  private function isFromRenewalJob(?string $source): bool {
    foreach (self::RENEWAL_JOB_SOURCES as $start) {
      if (str_starts_with((string) $source, $start)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Webforms and contribution pages both set a contribution page.
   */
  private function isRenewal(?string $source, $contributionPageID): bool {
    return !empty($contributionPageID) || str_contains((string) $source, self::RENEW_FORM_SOURCE);
  }

  private function getUnpaidStatusIDs(): array {
    $statusIDs = [];
    foreach (['Pending', 'Partially paid'] as $status) {
      $statusIDs[] = (int) CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $status);
    }

    return array_filter($statusIDs);
  }

}
