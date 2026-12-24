<?php

use CRM_MembershipExtras_ExtensionUtil as ExtensionUtil;
use CRM_MembershipExtras_Service_CancelledMembershipStatus as CancelledMembershipStatus;
use CRM_MembershipExtras_Service_LatePaymentActivity as LatePaymentActivity;
use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;

/**
 * Follows a contribution while its order is being completed.
 *
 * When a contribution is paid in full, core completes its order and renews
 * every membership on it by one term, unless the membership is Pending. Core
 * doesn't check if that term was already given, so
 * CRM_MembershipExtras_Hook_Pre_MembershipEdit decides. This class gives it
 * what it needs: which contribution is being paid, what its memberships looked
 * like before core touched them, and which of them still wait for a term.
 *
 * A payment can also arrive after the plan, the membership or the event
 * registration was cancelled, such as a Direct Debit that was already with the
 * bank. It is recorded, but only a person can undo a cancellation, so this
 * class keeps core from changing what was cancelled and tells staff about the
 * payment.
 *
 * In CiviCRM 6.4.1 every payment that completes an order sends the
 * civi.order.complete event, whatever the payment processor or the screen:
 * Record Payment, Pay Online, a GoCardless or Stripe message, a batch. Core
 * renews the memberships at priority 0, so the two listeners here run around
 * it.
 *
 * The orders are kept as a stack, because completing one can complete another
 * one inside it. The innermost one is the one being completed.
 */
class CRM_MembershipExtras_Hook_Config_OrderCompletion {

  private const STACK = 'orderCompletionStack';

  private const IS_CORE_HANDLER_OFF = 'isCoreMembershipHandlerOff';

  /**
   * The core service that renews the memberships of a paid contribution.
   */
  private const CORE_HANDLER = 'civi_membership_order_complete';

  /**
   * API calls that complete an order.
   */
  private const ORDER_APIS = [
    '3.contribution.completetransaction',
    '3.payment.create',
    '4.payment.create',
  ];

  /**
   * Registers the listeners, once.
   *
   * CiviCRM can send hook_civicrm_config more than once in a run. Registered
   * twice, an order would be added to the stack twice and removed once.
   *
   * @param \Civi\Core\CiviEventDispatcherInterface $dispatcher
   */
  public static function register($dispatcher): void {
    if (in_array([__CLASS__, 'onOrderCompleteStart'], $dispatcher->getListeners('civi.order.complete'), TRUE)) {
      return;
    }

    $dispatcher->addListener('civi.order.complete', [__CLASS__, 'onOrderCompleteStart'], 100);
    $dispatcher->addListener('civi.order.complete', [__CLASS__, 'onOrderCompleteEnd'], -100);
    $dispatcher->addListener('civi.api.prepare', [__CLASS__, 'onApiStart']);
    $dispatcher->addListener('civi.api.respond', [__CLASS__, 'onApiEnd']);
    $dispatcher->addListener('civi.api.exception', [__CLASS__, 'onApiEnd']);
  }

  /**
   * Gets the contribution whose order is being completed, if any.
   *
   * It is still set while core updates the event registrations and saves the
   * contribution, after the memberships are done.
   */
  public static function getCompletingContributionID(): ?int {
    return self::getCurrentOrder()['contribution_id'] ?? NULL;
  }

  /**
   * Is core renewing the memberships of a paid contribution at this moment?
   */
  public static function isRenewingMemberships(): bool {
    return self::getCurrentOrder()['is_renewing'] ?? FALSE;
  }

  /**
   * Gets a membership of the paid contribution as it was before core changed
   * it.
   *
   * Core changes the status straight in the table before it saves the
   * membership, so the database no longer has it at that point.
   *
   * @return array|null
   *   NULL if the membership isn't on the contribution, e.g. one that is
   *   inherited from it.
   */
  public static function getMembershipBefore(int $membershipID): ?array {
    return self::getCurrentOrder()['memberships'][$membershipID] ?? NULL;
  }

  /**
   * Must the payment leave the membership exactly as it was?
   */
  public static function isProtected(int $membershipID): bool {
    return in_array($membershipID, self::getCurrentOrder()['protected'] ?? [], TRUE);
  }

  /**
   * Is this a cancelled event registration that the paid contribution is for?
   */
  public static function isCancelledRegistration(int $participantID): bool {
    return in_array($participantID, self::getCurrentOrder()['cancelled_registrations'] ?? [], TRUE);
  }

  /**
   * Does the payment pay for a term that the membership didn't get yet?
   */
  public static function hasUnpaidTerm(int $membershipID): bool {
    $order = self::getCurrentOrder();

    return isset($order['flags'][$membershipID]) || in_array($membershipID, $order['dated_by_form'] ?? [], TRUE);
  }

  /**
   * Remembers that core was allowed to add the term.
   *
   * The flag itself is marked as used in onOrderCompleteEnd(), once the end
   * date has really moved.
   */
  public static function allowTerm(int $membershipID): void {
    $index = self::getCurrentOrderIndex();
    if ($index !== NULL) {
      $stack = &self::getStack();
      $stack[$index]['allowed'][$membershipID] = TRUE;
    }
  }

  /**
   * Runs before core renews the memberships.
   *
   * @param \Civi\Order\Event\OrderCompleteEvent $event
   */
  public static function onOrderCompleteStart($event): void {
    // The last order could have failed before it turned the handler on again.
    self::turnCoreHandlerOn();

    $contributionID = (int) $event->contributionID;
    $contribution = CRM_Core_DAO::executeQuery(
      'SELECT c.contribution_recur_id, cr.contribution_status_id AS plan_status_id
         FROM civicrm_contribution c
    LEFT JOIN civicrm_contribution_recur cr ON cr.id = c.contribution_recur_id
        WHERE c.id = %1',
      [1 => [$contributionID, 'Integer']]
    );
    $contribution->fetch();
    $recurringContributionID = empty($contribution->contribution_recur_id) ? NULL : (int) $contribution->contribution_recur_id;

    $memberships = self::lockMemberships($contributionID);
    CRM_MembershipExtras_Hook_PostProcess_MembershipTermFlag::createForPageContribution($contributionID, array_keys($memberships));

    $planStatus = empty($contribution->plan_status_id) ? NULL
      : CRM_Core_PseudoConstant::getName('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $contribution->plan_status_id);
    $isPlanCancelled = $planStatus === 'Cancelled';

    $flags = $isPlanCancelled ? [] : self::lockUsableFlags($contributionID, $recurringContributionID, $memberships);
    $datedByForm = $isPlanCancelled ? [] : self::getMembershipsDatedByForm($contributionID, $memberships);
    $protected = array_keys($isPlanCancelled ? $memberships : array_diff_key(self::getCancelled($memberships), $flags, array_flip($datedByForm)));

    $stack = &self::getStack();
    $stack[] = [
      'contribution_id' => $contributionID,
      'is_plan_cancelled' => $isPlanCancelled,
      'memberships' => $memberships,
      'protected' => $protected,
      'cancelled_registrations' => self::getCancelledRegistrations($contributionID),
      'flags' => $flags,
      'dated_by_form' => $datedByForm,
      'allowed' => [],
      'is_renewing' => TRUE,
    ];
    self::forgetWhenTransactionEnds($contributionID);

    if (!empty($protected) && count($protected) === count($memberships)) {
      self::turnCoreHandlerOff();
    }
  }

  /**
   * Runs after core renewed the memberships.
   *
   * @param \Civi\Order\Event\OrderCompleteEvent $event
   */
  public static function onOrderCompleteEnd($event): void {
    self::turnCoreHandlerOn();

    $order = self::getCurrentOrder();
    if ($order === NULL || $order['contribution_id'] !== (int) $event->contributionID) {
      return;
    }

    foreach (array_keys(array_intersect_key($order['allowed'], $order['flags'])) as $membershipID) {
      self::useFlagIfTermWasAdded($order, $membershipID);
    }

    if ($order['is_plan_cancelled'] || !empty($order['protected']) || !empty($order['cancelled_registrations'])) {
      LatePaymentActivity::add($order['contribution_id'], $event->params['effective_date'] ?? NULL);
    }

    $stack = &self::getStack();
    $stack[self::getCurrentOrderIndex()]['is_renewing'] = FALSE;
  }

  /**
   * Runs after a contribution is saved: its order is completed now.
   */
  public static function onContributionSaved(int $contributionID): void {
    $order = self::getCurrentOrder();
    if ($order !== NULL && !$order['is_renewing'] && $order['contribution_id'] === $contributionID) {
      $stack = &self::getStack();
      $stack = array_slice($stack, 0, self::getCurrentOrderIndex());
    }
  }

  /**
   * Forgets an order that failed, when the transaction it ran in ends.
   *
   * Such an order never gets to onContributionSaved(). Without an API call
   * around it, e.g. in a PayPal message, it would stay for the rest of the run,
   * and a membership that is edited after it, such as by the renewal job in the
   * same cron run, would be treated as one that is being paid.
   *
   * A commit counts too, because core doesn't always roll a failed order back.
   */
  private static function forgetWhenTransactionEnds(int $contributionID): void {
    $transaction = \Civi\Core\Transaction\Manager::singleton()->getFrame();
    if ($transaction === NULL) {
      return;
    }

    foreach ([CRM_Core_Transaction::PHASE_POST_COMMIT, CRM_Core_Transaction::PHASE_POST_ROLLBACK] as $phase) {
      $transaction->addCallback($phase, [__CLASS__, 'onTransactionEnd'], [$contributionID]);
    }
  }

  /**
   * Runs after the transaction of an order ended.
   *
   * An order that was completed is no longer on the stack at this point.
   */
  public static function onTransactionEnd(int $contributionID): void {
    $stack = &self::getStack();
    foreach ($stack as $index => $entry) {
      if (($entry['contribution_id'] ?? NULL) === $contributionID) {
        $stack = array_slice($stack, 0, $index);
        return;
      }
    }
  }

  /**
   * Runs before an API call that can complete an order.
   *
   * Remembers where the stack was, so an order that fails leaves nothing
   * behind for the next payment in the same run.
   *
   * @param \Civi\API\Event\PrepareEvent $event
   */
  public static function onApiStart($event): void {
    if (in_array($event->getApiRequestSig(), self::ORDER_APIS, TRUE)) {
      $stack = &self::getStack();
      $stack[] = ['api_request_id' => $event->getApiRequest()['id']];
    }
  }

  /**
   * Runs after an API call that can complete an order, also when it failed.
   *
   * @param \Civi\API\Event\RespondEvent|\Civi\API\Event\ExceptionEvent $event
   */
  public static function onApiEnd($event): void {
    if (!in_array($event->getApiRequestSig(), self::ORDER_APIS, TRUE)) {
      return;
    }

    // A call that was refused before it started has no entry here.
    $requestID = $event->getApiRequest()['id'];
    $stack = &self::getStack();
    foreach ($stack as $index => $entry) {
      if (($entry['api_request_id'] ?? NULL) === $requestID) {
        $stack = array_slice($stack, 0, $index);
        return;
      }
    }
  }

  /**
   * Reads the memberships on a contribution and locks them until the order is
   * completed.
   *
   * Two instalments can be paid at the same moment. The second one has to wait
   * here and then read the dates that the first one saved, otherwise it would
   * put the old dates back.
   *
   * @param int $contributionID
   *
   * @return array
   *   Keyed by membership ID.
   */
  private static function lockMemberships(int $contributionID): array {
    $rows = CRM_Core_DAO::executeQuery(
      'SELECT entity_id AS membership_id FROM civicrm_line_item WHERE contribution_id = %1 AND entity_table = %2
        UNION
       SELECT membership_id FROM civicrm_membership_payment WHERE contribution_id = %1',
      [
        1 => [$contributionID, 'Integer'],
        2 => ['civicrm_membership', 'String'],
      ]
    );
    $membershipIDs = [];
    while ($rows->fetch()) {
      $membershipIDs[] = (int) $rows->membership_id;
    }
    if (empty($membershipIDs)) {
      return [];
    }

    $rows = CRM_Core_DAO::executeQuery(
      'SELECT m.id, m.membership_type_id, m.status_id, m.is_override, m.status_override_end_date, m.join_date, m.start_date, m.end_date
         FROM civicrm_membership m
        WHERE m.id IN (%1)
        ORDER BY m.id
          FOR UPDATE',
      [1 => [implode(',', $membershipIDs), 'CommaSeparatedIntegers']]
    );
    $memberships = [];
    while ($rows->fetch()) {
      $memberships[(int) $rows->id] = [
        'membership_type_id' => (int) $rows->membership_type_id,
        'status_id' => (int) $rows->status_id,
        'is_override' => (int) $rows->is_override,
        'status_override_end_date' => $rows->status_override_end_date,
        'join_date' => $rows->join_date,
        'start_date' => $rows->start_date,
        'end_date' => $rows->end_date,
      ];
    }

    return $memberships;
  }

  /**
   * Gets the flags that the payment can use.
   *
   * A cancelled membership only comes back when the member renewed after the
   * cancellation. A renewal that was set up before it doesn't count any more.
   *
   * @return int[]
   *   Flag IDs, keyed by membership ID.
   */
  private static function lockUsableFlags(int $contributionID, ?int $recurringContributionID, array $memberships): array {
    $cancelled = self::getCancelled($memberships);
    $live = array_diff_key($memberships, $cancelled);

    return MembershipTermFlag::lockUnusedFlags($contributionID, $recurringContributionID, array_keys($live))
      + MembershipTermFlag::lockUnusedFlags($contributionID, $recurringContributionID, array_keys($cancelled), TRUE);
  }

  /**
   * Gets the memberships that a core form renews with this payment.
   *
   * Since CiviCRM 6.20 a renewal that staff record as paid is saved as an
   * unpaid order first. The form keeps the renewal's new dates on the line item
   * and core applies them when the payment that follows completes the order, so
   * the membership didn't get its term yet. Before 6.20 the form changed the
   * dates itself.
   *
   * Batch entry keeps the dates there as well, but it has already given them to
   * the membership, and its order can stay unpaid for long. So the dates only
   * count when they are later than the ones that the membership has now. A
   * cancelled membership never counts: the form gives it no term either.
   *
   * @return int[]
   */
  private static function getMembershipsDatedByForm(int $contributionID, array $memberships): array {
    if (!class_exists('\Civi\Api4\OrderCompletionMetadata')) {
      return [];
    }

    $lineItems = \Civi\Api4\LineItem::get(FALSE)
      ->addSelect('entity_id', 'completion.metadata')
      ->addJoin('OrderCompletionMetadata AS completion', 'INNER', ['completion.line_item_id', '=', 'id'])
      ->addWhere('contribution_id', '=', $contributionID)
      ->addWhere('entity_table', '=', 'civicrm_membership')
      ->execute();

    $membershipIDs = [];
    $renewable = array_diff_key($memberships, self::getCancelled($memberships));
    foreach ($lineItems as $lineItem) {
      $membershipID = (int) $lineItem['entity_id'];
      $endDate = $lineItem['completion.metadata']['entity']['end_date'] ?? NULL;
      $endDateNow = $renewable[$membershipID]['end_date'] ?? NULL;
      if (!empty($endDate) && !empty($endDateNow) && strtotime($endDate) > strtotime($endDateNow)) {
        $membershipIDs[] = $membershipID;
      }
    }

    return $membershipIDs;
  }

  /**
   * Picks the memberships that were cancelled before the payment.
   */
  private static function getCancelled(array $memberships): array {
    return array_filter($memberships, fn($membership) => CancelledMembershipStatus::includes($membership['status_id']));
  }

  /**
   * Gets the cancelled event registrations that a contribution pays for.
   *
   * @return int[]
   */
  private static function getCancelledRegistrations(int $contributionID): array {
    $rows = CRM_Core_DAO::executeQuery(
      "SELECT p.id
         FROM civicrm_participant p
         JOIN civicrm_participant_status_type pst ON pst.id = p.status_id AND pst.name = 'Cancelled'
        WHERE p.id IN (
                SELECT participant_id FROM civicrm_participant_payment WHERE contribution_id = %1
                 UNION
                SELECT entity_id FROM civicrm_line_item WHERE contribution_id = %1 AND entity_table = 'civicrm_participant'
              )",
      [1 => [$contributionID, 'Integer']]
    );

    return array_map('intval', array_column($rows->fetchAll(), 'id'));
  }

  /**
   * Keeps core from renewing the memberships of this order.
   *
   * Nothing is written then, not to the memberships and not to their log or
   * activities.
   */
  private static function turnCoreHandlerOff(): void {
    $handler = Civi::service(self::CORE_HANDLER);
    if ($handler->isActive()) {
      $handler->setActive(FALSE);
      Civi::$statics[ExtensionUtil::LONG_NAME][self::IS_CORE_HANDLER_OFF] = TRUE;
    }
  }

  /**
   * Turns core's handler on again, unless it was turned off by someone else.
   */
  private static function turnCoreHandlerOn(): void {
    if (!empty(Civi::$statics[ExtensionUtil::LONG_NAME][self::IS_CORE_HANDLER_OFF])) {
      Civi::service(self::CORE_HANDLER)->setActive(TRUE);
      Civi::$statics[ExtensionUtil::LONG_NAME][self::IS_CORE_HANDLER_OFF] = FALSE;
    }
  }

  /**
   * Marks a flag as used, if core did move the end date.
   *
   * A membership that had no end date, such as a lifetime one, only has a flag
   * when the member comes back after a cancellation. It is live again then, and
   * there is no date to check.
   */
  private static function useFlagIfTermWasAdded(array $order, int $membershipID): void {
    $endDateBefore = $order['memberships'][$membershipID]['end_date'];
    $endDate = CRM_Core_DAO::getFieldValue('CRM_Member_DAO_Membership', $membershipID, 'end_date', 'id', TRUE);
    if (empty($endDateBefore) || strtotime((string) $endDate) > strtotime($endDateBefore)) {
      MembershipTermFlag::markAsUsed($order['flags'][$membershipID], $order['contribution_id']);
      return;
    }

    Civi::log()->warning("Contribution {$order['contribution_id']} pays for a term of membership {$membershipID}, but CiviCRM did not move its end date. The term is still waiting for a payment.");
  }

  /**
   * Gets the innermost order.
   */
  private static function getCurrentOrder(): ?array {
    $index = self::getCurrentOrderIndex();

    return $index === NULL ? NULL : self::getStack()[$index];
  }

  private static function getCurrentOrderIndex(): ?int {
    $orders = array_filter(self::getStack(), fn($entry) => isset($entry['contribution_id']));

    return array_key_last($orders);
  }

  /**
   * Gets the orders being completed, with the API calls they run in.
   */
  private static function &getStack(): array {
    if (!isset(Civi::$statics[ExtensionUtil::LONG_NAME][self::STACK])) {
      Civi::$statics[ExtensionUtil::LONG_NAME][self::STACK] = [];
    }

    return Civi::$statics[ExtensionUtil::LONG_NAME][self::STACK];
  }

}
