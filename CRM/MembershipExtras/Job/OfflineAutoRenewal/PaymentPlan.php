<?php

use Civi\Api4\Contribution;
use Civi\Api4\Membership;
use Civi\Api4\UserJob;
use CRM_MembershipExtras_Service_CancelledMembershipStatus as CancelledMembershipStatus;
use CRM_MembershipExtras_Service_MoneyUtilities as MoneyUtilities;
use CRM_MembershipExtras_Service_MembershipEndDateCalculator as MembershipEndDateCalculator;
use CRM_MembershipExtras_Service_MembershipTermFlag as MembershipTermFlag;
use CRM_MembershipExtras_SettingsManager as SettingsManager;
use CRM_MembershipExtras_Hook_CustomDispatch_PostOfflineAutoRenewal as PostOfflineAutoRenewalDispatcher;
use CRM_MembershipExtras_Hook_CustomDispatch_CalculateMembershipMinimumFee as CalculateMembershipMinimumFeeHook;

/**
 * Renews a payment plan.
 */
abstract class CRM_MembershipExtras_Job_OfflineAutoRenewal_PaymentPlan {
  /**
   * Array with the recurring contribution's data.
   *
   * @var array
   */
  protected $currentRecurringContribution;

  /**
   * ID for the current recurring contribution that is getting renewed.
   *
   * @var int
   */
  protected $currentRecurContributionID;

  /**
   * Array with the recurring contribution's data.
   *
   * @var array
   */
  protected $newRecurringContribution;

  /**
   * Holds the information of the new recurring contribution ID, once its created.
   *
   * @var int
   */
  protected $newRecurringContributionID;

  /**
   * Holds data for the last contribution of the current payment plan.
   *
   * @var array
   */
  protected $lastContribution;

  /**
   * Start date for the new period.
   *
   * @var string
   */
  protected $paymentPlanStartDate;

  /**
   * Start date for renewed memberships.
   *
   * @var date
   */
  protected $membershipsStartDate;

  /**
   * True if we should use the membership latest price
   * for renewal or false otherwise.
   *
   * @var bool
   */
  protected $useMembershipLatestPrice = FALSE;

  /**
   * The list of line items to be created.
   *
   * @var array
   */
  protected $lineItems;

  /**
   * The calculated total amount that to be used to create the recurring
   * contribution as well as the installment contributions.
   *
   * @var int
   */
  protected $totalAmount;

  /**
   * The calculated tax amount that to be used to create the recurring
   * contribution as well as the installment contributions.
   *
   * @var int
   */
  protected $totalTaxAmount = 0;

  /**
   * The option value "value" for the "pending" contribution status.
   *
   * @var int
   */
  protected $contributionPendingStatusValue;

  /**
   * Maps contribution status names to their corresponding ID's.
   *
   * @var array
   */
  protected $recurContributionStatusesNameMap;

  /**
   * Number of days in advance a membership shuld be renewed.
   *
   * @var int
   */
  protected $daysToRenewInAdvance;

  /**
   * Queue name for processing
   * @var string
   */
  protected $queueName = 'membershipextras_renewal_processing';

  /**
   * ID's for payment processors that are supported by this extension.
   *
   * @var array
   */
  protected $supportedPaymentProcessorIDs;

  /**
   * @var CRM_MembershipExtras_Service_AutoUpgradableMembershipChecker
   */
  protected $autoUpgradableMembershipCheckService;

  /**
   * Failed renewals of the current run, keyed by recurring contribution ID.
   *
   * Queue tasks run through a static callback, so failures are collected here
   * to let run() report them once the queue has been processed.
   *
   * @var array
   */
  protected static $failedRenewals = [];

  /**
   * CRM_MembershipExtras_Job_OfflineAutoRenewal_PaymentPlan constructor.
   */
  public function __construct() {
    $this->autoUpgradableMembershipCheckService = new CRM_MembershipExtras_Service_AutoUpgradableMembershipChecker();

    $this->setUseMembershipLatestPrice();
    $this->setContributionPendingStatusValue();
    $this->setRecurContributionStatusesNameMap();
    $this->setSupportedPaymentProcessorIDs();
    $this->setDaysToRenewInAdvance();
  }

  /**
   * Sets given recurring contribution ID as the current one and loads its data
   * into a clss attribute.
   *
   * @param $recurringContributionID
   */
  private function setCurrentRecurringContribution($recurringContributionID) {
    $this->currentRecurContributionID = $recurringContributionID;
    $this->currentRecurringContribution = civicrm_api3('ContributionRecur', 'getsingle', [
      'id' => $this->currentRecurContributionID,
    ]);
  }

  /**
   * Sets the value for the flag to determine if latest membership price should
   * be used or not on renewal.
   */
  private function setUseMembershipLatestPrice() {
    $settingFieldName = 'membershipextras_paymentplan_use_membership_latest_price';
    $useMembershipLatestPrice = civicrm_api3('Setting', 'get', [
      'sequential' => 1,
      'return' => [$settingFieldName],
    ]);

    if (!empty($useMembershipLatestPrice['values'][0][$settingFieldName])) {
      $this->useMembershipLatestPrice = TRUE;
    }
  }

  /**
   * Loads value for Pending contribution status into a class attribute.
   */
  private function setContributionPendingStatusValue() {
    $this->contributionPendingStatusValue = civicrm_api3('OptionValue', 'getvalue', [
      'return' => 'value',
      'option_group_id' => 'contribution_status',
      'name' => 'Pending',
    ]);
  }

  /**
   * Sets recur contribution Statuses Name to Value mapping
   */
  private function setRecurContributionStatusesNameMap() {
    $recurContributionStatuses = civicrm_api3('OptionValue', 'get', [
      'sequential' => 1,
      'return' => ['name', 'value'],
      'option_group_id' => 'contribution_recur_status',
      'options' => ['limit' => 0],
    ])['values'];

    $recurContributionStatusesNameMap = [];
    foreach ($recurContributionStatuses as $status) {
      $recurContributionStatusesNameMap[$status['name']] = $status['value'];
    }

    $this->recurContributionStatusesNameMap = $recurContributionStatusesNameMap;
  }

  /**
   * Loads setting and assigns it to a class attribute.
   */
  private function setDaysToRenewInAdvance() {
    $this->daysToRenewInAdvance = CRM_MembershipExtras_SettingsManager::getDaysToRenewInAdvance();
  }

  private function setSupportedPaymentProcessorIDs() {
    $payLaterProcessorID = 0;
    $this->supportedPaymentProcessorIDs = array_merge([$payLaterProcessorID], CRM_MembershipExtras_Service_SupportedPaymentProcessors::getIDs());
  }

  /**
   * Renews the given payment plan.
   *
   * @throws \CRM_Core_Exception
   */
  public function run() {
    self::$failedRenewals = [];
    $paymentPlans = $this->skipPaymentPlansWaitingForPayment($this->getRecurringContributions());

    // A failing plan must not stop the renewal of the plans queued after it,
    // so failed items are logged and dropped instead of aborting the queue.
    $queueName = $this->queueName;
    $queue = \Civi::queue($queueName, [
      'type'   => 'Sql',
      'error'  => 'delete',
      'reset'  => TRUE,
    ]);

    $queuedCount = 0;

    // Queue each renewal as individual task
    foreach ($paymentPlans as $recurContribution) {
      $task = new \CRM_Queue_Task(
        [get_class($this), 'processRenewalTask'],
        [$recurContribution],
        'Processing renewal for recurring contribution ' . $recurContribution['contribution_recur_id']
      );

      $queue->createItem($task);
      $queuedCount++;
    }

    if ($queuedCount > 0) {
      \Civi::log()->info("Queued {$queuedCount} renewals for processing");
      $this->executeQueue($queue);
    }

    $this->throwIfAnyRenewalFailed();

    return TRUE;
  }

  /**
   * Leaves out the payment plans that still wait for the payment of a term.
   *
   * A member who renews with a new payment plan on a webform keeps the old end
   * date until the first payment, so the plan looks due for renewal. Renewing
   * it here would give one free term, and the payment would add another. The
   * same goes for a member on a plan who renews without one and hasn't paid
   * the invoice yet.
   *
   * @param array $paymentPlans
   *   As returned by getRecurringContributions().
   *
   * @return array
   */
  private function skipPaymentPlansWaitingForPayment(array $paymentPlans) {
    $waitingPlanIDs = MembershipTermFlag::getPaymentPlansWaitingForPayment(array_column($paymentPlans, 'contribution_recur_id'));
    if (empty($waitingPlanIDs)) {
      return $paymentPlans;
    }

    \Civi::log()->info('Skipped the renewal of these payment plans, because the first payment of their current term is not completed yet: ' . implode(', ', $waitingPlanIDs));

    return array_values(array_filter(
      $paymentPlans,
      fn($paymentPlan) => !in_array((int) $paymentPlan['contribution_recur_id'], $waitingPlanIDs, TRUE)
    ));
  }

  /**
   * Gets the SQL for the earliest end date of the memberships on a plan that
   * still renew, for use in getRecurringContributions().
   *
   * It is NULL, so the plan is never due, when all of them are cancelled.
   *
   * @return string
   */
  protected function getEarliestRenewingEndDateSQL() {
    $cancelledStatusIDs = implode(',', CancelledMembershipStatus::getIDs());

    return "MIN(CASE WHEN cm.status_id NOT IN ({$cancelledStatusIDs}) THEN cm.end_date END)";
  }

  /**
   * Throws an exception listing the plans that failed to renew in this run,
   * so the scheduled job is recorded as a failure instead of a success.
   *
   * @throws \CRM_Core_Exception
   */
  private function throwIfAnyRenewalFailed() {
    if (empty(self::$failedRenewals)) {
      return;
    }

    $failures = [];
    foreach (self::$failedRenewals as $recurContributionID => $errorMessage) {
      $failures[] = "Recurring contribution ID {$recurContributionID}: {$errorMessage}";
    }
    self::$failedRenewals = [];

    throw new CRM_Core_Exception(count($failures) . " payment plan(s) failed to renew:\n" . implode("\n", $failures));
  }

  /**
   * Returns an SQL subquery for the latest end date of the memberships linked
   * to the plan's current lines (aliased as ccr), including the lines that
   * are not set to auto-renew.
   *
   * Used for plans with no auto-renewable membership line, such as a plan
   * whose current membership is set not to renew while a new membership type
   * is added for the next period. It keeps their renewal in step with the
   * end of the current membership, as calculateRenewedMembershipsStartDate()
   * does. It is NULL when no current line has a live membership.
   *
   * @return string
   */
  protected function getLatestCurrentMembershipEndDateSubquery() {
    return "(
      SELECT MAX(current_membership.end_date)
        FROM membershipextras_subscription_line current_line
  INNER JOIN civicrm_line_item current_line_item
          ON current_line_item.id = current_line.line_item_id
         AND current_line_item.entity_table = 'civicrm_membership'
  INNER JOIN civicrm_membership current_membership
          ON current_membership.id = current_line_item.entity_id
       WHERE current_line.contribution_recur_id = ccr.id
         AND current_line.is_removed = 0
    )";
  }

  /**
   * Retunrs an array of recurring contributions that need to be renewed.
   *
   * @return array
   */
  abstract protected function getRecurringContributions();

  /**
   * Renews the current payment plan.
   */
  abstract public function renew();

  /**
   * Dispatches postOfflineAutoRenewal hook for the recurring contribution.
   */
  protected function dispatchMembershipRenewalHook() {
    $dispatcher = new PostOfflineAutoRenewalDispatcher(NULL, $this->newRecurringContributionID, $this->currentRecurContributionID);
    $dispatcher->dispatch();
  }

  /**
   * Queue task processor - processes individual renewal
   * Static method required for queue task callbacks
   */
  public static function processRenewalTask(\CRM_Queue_TaskContext $ctx, $recurContribution) {
    $startTime = microtime(TRUE);
    $recurContributionID = $recurContribution['contribution_recur_id'];
    $transaction = NULL;

    try {
      $ctx->log->info("Starting renewal for recurring contribution ID: {$recurContributionID}");

      // Create new instance of the calling class to handle renewal
      $calledClass = get_called_class();
      $processor = new $calledClass();
      $processor->setCurrentRecurringContribution($recurContribution['contribution_recur_id']);

      if ($processor->isMissingNextScheduledContributionDate()) {
        // Civi::log() writes to the same file as the task log, and to the CMS
        // log where that is enabled, so the warning is logged through it only.
        \Civi::log()->warning("Skipped renewal of payment plan {$recurContribution['contribution_recur_id']}: its next scheduled contribution date is empty. The plan was not renewed and will be checked again at the next run.");

        // Not a failure: a failed task makes the job end with an error, at
        // every run until somebody sets the date.
        return TRUE;
      }

      // Nested, so that inside an outer transaction (eg. in tests) a failed
      // renewal is rolled back to a savepoint straight away instead of
      // marking the whole outer transaction for rollback.
      $transaction = new CRM_Core_Transaction(TRUE);

      $processor->setLastContribution();
      $processor->takeCancelledMembershipsOffNextPeriod();
      $processor->renew();
      $processor->dispatchMembershipRenewalHook();

      $transaction->commit();

      $executionTime = (microtime(TRUE) - $startTime);
      $ctx->log->info("Successfully renewed recurring contribution ID: {$recurContributionID} in {$executionTime} seconds");

      return TRUE;
    }
    catch (\Throwable $e) {
      // Catch PHP errors as well as exceptions: an uncaught \Error would leave
      // the transaction to be committed by its destructor, saving a half-done
      // renewal.
      if ($transaction) {
        $transaction->rollback();
      }

      $executionTime = (microtime(TRUE) - $startTime);
      $errorMessage = "Failed to renew recurring contribution ID: {$recurContributionID} after {$executionTime} seconds - Error: {$e->getMessage()}";
      $ctx->log->err($errorMessage);
      \Civi::log()->error($errorMessage, ['exception' => $e]);

      self::$failedRenewals[$recurContributionID] = $e->getMessage();

      return FALSE;
    }
  }

  /**
   * Checks if the current plan has no next scheduled contribution date.
   *
   * renew() dates the new payment from this field. When it is empty, the new
   * payment would be dated today and collected straight away, before the
   * period it pays for starts. Such plans are not renewed until the date is
   * set on the plan.
   *
   * @return bool
   */
  private function isMissingNextScheduledContributionDate() {
    if (!$this->usesNextScheduledContributionDate()) {
      return FALSE;
    }

    return empty($this->currentRecurringContribution['next_sched_contribution_date']);
  }

  /**
   * Whether renew() dates the new payment from the current plan's next
   * scheduled contribution date.
   *
   * @return bool
   */
  protected function usesNextScheduledContributionDate() {
    return TRUE;
  }

  /**
   * Sets the plan's lines of cancelled memberships not to renew.
   *
   * This is what staff do by hand when they remove a membership from the next
   * period in View/Modify Future Instalments. renew() only extends and copies
   * the lines that renew, so the dates and the amount of the new period come
   * from the other memberships.
   */
  private function takeCancelledMembershipsOffNextPeriod() {
    $lines = CRM_Core_DAO::executeQuery(
      'SELECT msl.id
         FROM membershipextras_subscription_line msl
         JOIN civicrm_line_item li ON li.id = msl.line_item_id AND li.entity_table = %1
         JOIN civicrm_membership m ON m.id = li.entity_id
        WHERE msl.contribution_recur_id = %2
          AND msl.auto_renew = 1
          AND msl.is_removed = 0
          AND m.status_id IN (%3)',
      [
        1 => ['civicrm_membership', 'String'],
        2 => [$this->currentRecurContributionID, 'Integer'],
        3 => [implode(',', CancelledMembershipStatus::getIDs()), 'CommaSeparatedIntegers'],
      ]
    );
    while ($lines->fetch()) {
      CRM_MembershipExtras_BAO_ContributionRecurLineItem::create([
        'id' => $lines->id,
        'auto_renew' => 0,
      ]);
    }
  }

  /**
   * Execute the queue - simplified without environment checks
   */
  protected function executeQueue(\CRM_Queue_Queue $queue) {
    // The error mode is set on the runner because it takes precedence over the
    // queue spec: Civi::queue() loads the spec stored in civicrm_queue on
    // earlier runs, which overrides the 'error' mode passed in run().
    $runner = new \CRM_Queue_Runner([
      'title' => 'Processing Membership Renewals',
      'queue' => $queue,
      'errorMode' => \CRM_Queue_Runner::ERROR_CONTINUE,
    ]);

    if (!(CIVICRM_UF === 'UnitTests' || PHP_SAPI === 'cli')) {
      UserJob::create(FALSE)
        ->setValues(['job_type' => $this->queueName, 'status_id:name' => 'in_progress', 'queue_id.name' => $queue->getName()])
        ->execute();
      $runner->onEndUrl = \CRM_Utils_System::url('civicrm/admin/job', ['reset' => 1]);
      return $runner->runAllViaWeb();
    }

    return $runner->runAll();
  }

  /**
   * Obtains the list of recurring line items to be renewed for the plan.
   *
   * Returns an array with all the line items of the payment plan that are not
   * removed and are set to auto-renew.
   *
   * @param int $recurringContributionID
   *
   * @return array
   */
  abstract protected function getRecurringContributionLineItemsToBeRenewed($recurringContributionID);

  /**
   * Obtains list of all active line items of the given recurring contribution.
   *
   * Returns an array with all the line items that ar not removed from the
   * payment plan, irrespective if they are renewable or not.
   *
   * @param int $recurringContributionID
   *
   * @return array
   */
  abstract protected function getAllRecurringContributionActiveLineItems($recurringContributionID);

  /**
   * Obtains list of recurring line items that are active for the new recurring
   * contribution.
   *
   * @return array
   */
  abstract protected function getNewPaymentPlanActiveLineItems();

  /**
   * Sets $lastContribution
   */
  private function setLastContribution() {
    $contribution = Contribution::get(FALSE)
      ->addSelect('id')
      ->addWhere('contribution_recur_id', '=', $this->currentRecurContributionID)
      // APIv4 excludes test contributions by default, so match the plan's own
      // test mode for test plans to find their contributions.
      ->addWhere('is_test', '=', !empty($this->currentRecurringContribution['is_test']))
      ->addOrderBy('id', 'DESC')
      ->setLimit(1)
      ->execute()
      ->first();

    if (!is_array($contribution) || empty($contribution['id'])) {
      throw new CRM_Core_Exception("Payment plan {$this->currentRecurContributionID} has no contributions, so it cannot be renewed.");
    }

    $softContribution = civicrm_api3('ContributionSoft', 'get', [
      'sequential' => 1,
      'return' => ['contact_id', 'soft_credit_type_id'],
      'contribution_id' => $contribution['id'],
      'options' => ['limit' => 1],
    ]);
    if (!empty($softContribution['values'][0])) {
      $softContribution = $softContribution['values'][0];
      $contribution['soft_credit'] = [
        'soft_credit_type_id' => $softContribution['soft_credit_type_id'],
        'contact_id' => $softContribution['contact_id'],
      ];
    }

    $this->lastContribution = $contribution;
  }

  /**
   * Obtains ID for custom field name in given group.
   *
   * @param $fieldGroup
   * @param $fieldName
   *
   * @return int
   * @throws \Exception
   */
  protected function getCustomFieldID($fieldGroup, $fieldName) {
    $result = civicrm_api3('CustomField', 'get', [
      'sequential' => 1,
      'custom_group_id' => $fieldGroup,
      'name' => $fieldName,
    ]);

    if ($result['count'] > 0) {
      return $result['values'][0]['id'];
    }

    throw new Exception("Cannot find customfield $fieldName in $fieldGroup group.");
  }

  /**
   * Calculates the unit price for the line item, checking if it is a membership
   * that requires its price to be updated to latest.
   *
   * @param array $lineItem
   *
   * @return float
   */
  protected function calculateLineItemUnitPrice($lineItem) {
    $priceFieldValue = !empty($lineItem['price_field_value_id']) ? $this->getPriceFieldValue($lineItem['price_field_value_id']) : [];
    if (!$this->isMembershipLineItem($lineItem, $priceFieldValue)) {
      return $lineItem['unit_price'];
    }

    $membershipMinimumFee = $this->getMembershipMinimumFeeFromLineItem($lineItem, $priceFieldValue);
    if ($this->isUseLatestPriceForMembership($lineItem)) {
      $unitPrice = $this->calculateSingleInstallmentAmount($membershipMinimumFee);
    }
    else {
      $unitPrice = $lineItem['unit_price'];
    }

    return $unitPrice;
  }

  /**
   * Obtains price field value with given ID.
   *
   * @param int $priceFieldValueID
   *
   * @return array
   */
  protected function getPriceFieldValue($priceFieldValueID) {
    return civicrm_api3('PriceFieldValue', 'getsingle', [
      'id' => $priceFieldValueID,
    ]);
  }

  /**
   * Checks if given line item is a memberhip.
   *
   * @param array $lineItem
   * @param array $priceFieldValue
   *
   * @return boolean
   */
  protected function isMembershipLineItem($lineItem, $priceFieldValue = NULL) {
    if ($lineItem['entity_table'] == 'civicrm_membership') {
      return TRUE;
    }

    if (isset($priceFieldValue) && !empty($priceFieldValue['membership_type_id'])) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Obtains the minimum fee for a membership from the given line item, takiing
   * into account the membership might not exist yet if it corresponds for a
   * line item added for next period.
   *
   * @param array $lineItem
   * @param array $priceFieldValue
   *
   * @return mixed
   */
  private function getMembershipMinimumFeeFromLineItem($lineItem, $priceFieldValue) {
    if ($lineItem['entity_table'] == 'civicrm_membership') {
      $membershipTypeID = $this->getLineItemMembershipTypeID($lineItem);
    }
    else {
      $membershipTypeID = $priceFieldValue['membership_type_id'];
    }

    /**
     * @var CRM_Member_DAO_MembershipType[]
     */
    $membershipTypes = [CRM_Member_BAO_MembershipType::findById($membershipTypeID)];
    $contactId = $this->currentRecurringContribution['contact_id'];
    (new CalculateMembershipMinimumFeeHook($membershipTypes, $contactId ?? NULL))->dispatch();

    return $membershipTypes[0]->minimum_fee;
  }

  /**
   * Obtains the membership type of the membership the given line item
   * points to, failing with a clear message if that membership was deleted.
   *
   * @param array $lineItem
   *   Must contain 'id' and 'entity_id' (the membership ID).
   *
   * @return int
   *
   * @throws \CRM_Core_Exception
   */
  protected function getLineItemMembershipTypeID($lineItem) {
    if (empty($lineItem['entity_id'])) {
      throw new CRM_Core_Exception("Line item {$lineItem['id']} of payment plan {$this->currentRecurContributionID} is not linked to a membership.");
    }

    $membership = Membership::get(FALSE)
      ->addSelect('membership_type_id')
      ->addWhere('id', '=', $lineItem['entity_id'])
      ->execute()
      ->first();

    if (!is_array($membership) || empty($membership['membership_type_id'])) {
      throw new CRM_Core_Exception("Line item {$lineItem['id']} of payment plan {$this->currentRecurContributionID} points to membership {$lineItem['entity_id']}, which no longer exists.");
    }

    return $membership['membership_type_id'];
  }

  /**
   * Checks if the given line item, that should correspond to an existing
   * membership, requires its price to be updated oon renewal or not.
   *
   * @param array $lineItem
   *
   * @return bool
   */
  private function isUseLatestPriceForMembership($lineItem) {
    $isOptoutUsingLastPrice = FALSE;
    $optoutUsingLastPriceFieldID = civicrm_api3('CustomField', 'getvalue', [
      'return' => 'id',
      'custom_group_id' => 'offline_autorenew_option',
      'name' => 'optout_last_price_offline_autorenew',
    ]);
    if ($lineItem['entity_table'] == 'civicrm_membership') {
      $lineItemMembership = civicrm_api3('Membership', 'get', [
        'sequential' => 1,
        'return' => ["custom_$optoutUsingLastPriceFieldID"],
        'id' => $lineItem['entity_id'],
      ]);

      if (!empty($lineItemMembership['values'][0]["custom_$optoutUsingLastPriceFieldID"])) {
        $isOptoutUsingLastPrice = TRUE;
      }
    }

    return $this->useMembershipLatestPrice && !$isOptoutUsingLastPrice;
  }

  /**
   * Calulcates the value for a single installment of the given amount.
   *
   * @param $amount
   *
   * @return mixed
   */
  protected function calculateSingleInstallmentAmount($amount) {
    $resultAmount = $amount;

    if ($this->currentRecurringContribution['installments'] > 1) {
      $resultAmount = MoneyUtilities::roundToCurrencyPrecision(($amount / $this->currentRecurringContribution['installments']));
    }

    return $resultAmount;
  }

  /**
   * Calculates the tax amount for
   * the line item given the line item
   * total amount and its financial type.
   *
   * @param float $lineTotal
   * @param int $financialTypeId
   *
   * @return float
   */
  protected function calculateLineItemTaxAmount($lineTotal, $financialTypeId) {
    $taxAmount = 0;
    $taxRates = CRM_Core_PseudoConstant::getTaxRates();

    if (!empty($taxRates[$financialTypeId])) {
      $taxRate = $taxRates[$financialTypeId];
      $taxAmount = CRM_Contribute_BAO_Contribution_Utils::calculateTaxAmount($lineTotal, $taxRate);
      $taxAmount = MoneyUtilities::roundToCurrencyPrecision($taxAmount['tax_amount']);
    }

    return $taxAmount;
  }

  /**
   * Updates amount on recurring contribution by calculating from associated line
   * items.
   *
   * @param $recurringContributionID
   */
  protected function updateRecurringContributionAmount($recurringContributionID) {
    $totalAmount = $this->calculateRecurringContributionTotalAmount($recurringContributionID);
    civicrm_api3('ContributionRecur', 'create', [
      'id' => $recurringContributionID,
      'amount' => $totalAmount,
    ]);
  }

  /**
   * Calculates total of recurring contribution according to recurring line
   * items.
   *
   * @param $recurringContributionID
   *
   * @return float
   */
  abstract protected function calculateRecurringContributionTotalAmount($recurringContributionID);

  /**
   * Renews/Extend the related payment plan memberships to be auto-renewed
   * for one term.
   *
   * @param int $sourceRecurringContribution
   *   ID of the recurring contribution to be used to copy line items.
   *
   * @throws \CiviCRM_API3_Exception
   */
  protected function renewPaymentPlanMemberships($sourceRecurringContribution) {
    $recurringLineItems = $this->getRecurringContributionLineItemsToBeRenewed($sourceRecurringContribution);

    foreach ($recurringLineItems as $lineItem) {
      $priceFieldValue = !empty($lineItem['price_field_value_id']) ? $this->getPriceFieldValue($lineItem['price_field_value_id']) : [];
      if (!$this->isMembershipLineItem($lineItem, $priceFieldValue)) {
        continue;
      }

      $existingMembershipID = $this->getExistingMembershipForLineItem($lineItem, $priceFieldValue);

      if ($existingMembershipID) {
        $currentMembershipTypeId = $this->getLineItemMembershipTypeID([
          'id' => $lineItem['id'],
          'entity_id' => $existingMembershipID,
        ]);
      }

      if ($existingMembershipID && ($currentMembershipTypeId == $priceFieldValue['membership_type_id'])) {
        $this->extendExistingMembership($existingMembershipID);
      }
      else {
        $existingMembershipID = $this->createMembership($lineItem, $priceFieldValue);
      }

      // Civicrm does not allow updating entity_table and
      // entity_id fields using API, so we use DAO class instead.
      $updateLineItemParams = [
        'id' => $lineItem['id'],
        'entity_table' => 'civicrm_membership',
        'entity_id' => $existingMembershipID,
      ];
      $lineItemDAO = new CRM_Price_DAO_LineItem();
      $lineItemDAO->copyValues($updateLineItemParams);
      $lineItemDAO->save();
    }
  }

  /**
   * Returns existing membership ID for contact and given membership type.
   *
   * A cancelled one isn't used: the new period would be billed, but its payments
   * leave a cancelled membership as it is. The member gets a new one instead.
   *
   * @param array $lineItem
   * @param array $priceFieldValue
   *
   * @return int
   */
  private function getExistingMembershipForLineItem($lineItem, $priceFieldValue) {
    if ($lineItem['entity_table'] == 'civicrm_membership') {
      return $lineItem['entity_id'];
    }

    if (!$lineItem['price_field_value_id']) {
      return 0;
    }

    if (!$priceFieldValue['membership_type_id']) {
      return 0;
    }

    $memberships = civicrm_api3('Membership', 'get', [
      'sequential' => 1,
      'contact_id' => $this->currentRecurringContribution['contact_id'],
      'membership_type_id' => $priceFieldValue['membership_type_id'],
      'status_id' => ['NOT IN' => CancelledMembershipStatus::getIDs()],
      'options' => ['sort' => 'id desc'],
    ]);

    if ($memberships['count'] > 0) {
      return $memberships['values'][0]['id'];
    }

    return 0;
  }

  /**
   * Creates a membership from the given line item's data.
   *
   * @param array $lineItem
   * @param array $priceFieldValue
   *
   * @return int
   */
  private function createMembership($lineItem, $priceFieldValue) {
    $membershipCreateResult = civicrm_api3('Membership', 'create', [
      'contact_id' => $this->currentRecurringContribution['contact_id'],
      'membership_type_id' => $priceFieldValue['membership_type_id'],
      'join_date' => $this->membershipsStartDate,
      'start_date' => $this->membershipsStartDate,
      'end_date' => $lineItem['end_date'],
      'contribution_recur_id' => $this->newRecurringContributionID,
      'skipLineItem' => TRUE,
    ]);

    return $membershipCreateResult['id'];
  }

  /**
   * Extend membership identified by given ID.
   *
   * @param int $membershipID
   *   ID of the membership to be extended.
   *
   * @throws \CiviCRM_API3_Exception
   */
  private function extendExistingMembership($membershipID) {
    $endDate = MembershipEndDateCalculator::calculate($membershipID);
    $isUpdateStartDateRenewal = self::isUpdateStartDateRenewal();
    $relatedMemberships = $this->loadRelatedMembershipIDs($membershipID);
    $membershipsToExtend = [$membershipID];
    $membershipsToExtend = array_merge($membershipsToExtend, $relatedMemberships);

    foreach ($membershipsToExtend as $relatedMembershipID) {
      $membership = new CRM_Member_DAO_Membership();
      $membership->id = $relatedMembershipID;
      $membership->end_date = $endDate;
      $membership->contribution_recur_id = $this->newRecurringContributionID;

      if ($isUpdateStartDateRenewal) {
        $membership->start_date = $this->membershipsStartDate;
      }

      $membership->save();
    }
  }

  /**
   * Obtains list of memberships related to given membership ID.
   *
   * @param int $membershipID
   *
   * @return array
   * @throws \CiviCRM_API3_Exception
   */
  private function loadRelatedMembershipIDs($membershipID) {
    $result = civicrm_api3('Membership', 'get', [
      'sequential' => 1,
      'owner_membership_id' => $membershipID,
    ]);

    if ($result['count'] < 1) {
      return [];
    }

    $memberships = [];
    foreach ($result['values'] as $row) {
      $memberships[] = $row['id'];
    }

    return $memberships;
  }

  /**
   * Builds the list of line items to be created based on active line items set
   * for the recurring contribution.
   */
  protected function buildLineItemsParams() {
    $recurringContributionLineItems = $this->getNewPaymentPlanActiveLineItems();

    $lineItemsList = [];
    foreach ($recurringContributionLineItems as $lineItem) {
      $unitPrice = $this->calculateLineItemUnitPrice($lineItem);
      $lineTotal = MoneyUtilities::roundToCurrencyPrecision($unitPrice * $lineItem['qty']);
      $taxAmount = $this->calculateLineItemTaxAmount($lineTotal, $lineItem['financial_type_id']);

      switch ($lineItem['entity_table']) {
        case 'civicrm_contribution':
        case 'civicrm_contribution_recur':
          $entityID = 'null';
          break;

        default:
          $entityID = $lineItem['entity_id'];
      }

      $lineItemParams = [
        'entity_table' => $lineItem['entity_table'],
        'entity_id' => $entityID,
        'contribution_id' => 'null',
        'price_field_id' => isset($lineItem['price_field_id']) ? $lineItem['price_field_id'] : NULL,
        'label' => $lineItem['label'],
        'qty' => $lineItem['qty'],
        'unit_price' => $unitPrice,
        'line_total' => $lineTotal,
        'price_field_value_id' => isset($lineItem['price_field_value_id']) ? $lineItem['price_field_value_id'] : NULL,
        'financial_type_id' => $lineItem['financial_type_id'],
        'non_deductible_amount' => $lineItem['non_deductible_amount'],
      ];

      if (!empty($taxAmount)) {
        $lineItemParams['tax_amount'] = $taxAmount;
      }

      $lineItemsList[] = $lineItemParams;
    }

    $this->lineItems = $lineItemsList;
  }

  /**
   * Sets $totalAmount and $totalTaxAmount
   * based on the line items to be created
   * data.
   */
  protected function setTotalAndTaxAmount() {
    $totalAmount = 0;
    $taxAmount = 0;
    foreach ($this->lineItems as $lineItem) {
      $totalAmount += $lineItem['line_total'];
      if (!empty($lineItem['tax_amount'])) {
        $totalAmount += $lineItem['tax_amount'];
        $taxAmount += $lineItem['tax_amount'];
      }
    }

    $this->totalAmount = $totalAmount;
    $this->totalTaxAmount = $taxAmount;
  }

  /**
   * Records the payment plan first contribution.
   *
   * @param array $overrideParams
   *   Supply parameters to override the default one defined in this method.
   */
  protected function recordPaymentPlanFirstContribution($overrideParams = []) {
    $params = [
      'currency' => $this->currentRecurringContribution['currency'],
      'source' => 'Offline Autorenewal: ' . date('Y-m-d H:i:s'),
      'contact_id' => $this->currentRecurringContribution['contact_id'],
      'net_amount' => $this->totalAmount,
      'total_amount' => $this->totalAmount,
      'receive_date' => $this->paymentPlanStartDate,
      'payment_instrument_id' => $this->currentRecurringContribution['payment_instrument_id'],
      'financial_type_id' => $this->currentRecurringContribution['financial_type_id'],
      'is_test' => $this->currentRecurringContribution['is_test'],
      'contribution_status_id' => $this->contributionPendingStatusValue,
      'is_pay_later' => TRUE,
      'skipLineItem' => 1,
      'skipCleanMoney' => TRUE,
      'contribution_recur_id' => $this->newRecurringContributionID,
    ];

    if (!empty($this->totalTaxAmount)) {
      $params['tax_amount'] = $this->totalTaxAmount;
    }

    if (!empty($this->lastContribution['soft_credit'])) {
      $params['soft_credit'][1] = $this->lastContribution['soft_credit'];
    }

    $params = array_merge($params, $overrideParams);
    $contribution = CRM_Contribute_BAO_Contribution::create($params);

    CRM_MembershipExtras_Service_CustomFieldsCopier::copy(
      $this->lastContribution['id'],
      $contribution->id,
      'Contribution'
    );

    foreach ($this->lineItems as &$lineItem) {
      $lineItem['contribution_id'] = $contribution->id;

      if ($lineItem['entity_table'] === 'civicrm_contribution') {
        $lineItem['entity_id'] = $contribution->id;
      }

      if ($lineItem['entity_table'] === 'civicrm_contribution_recur') {
        $lineItem['entity_id'] = $contribution->id;
        $lineItem['entity_table'] = 'civicrm_contribution';
      }

      if ($this->isDuplicateLineItem($lineItem)) {
        continue;
      }

      $newLineItem = CRM_Price_BAO_LineItem::create($lineItem);
      CRM_Financial_BAO_FinancialItem::add($newLineItem, $contribution);

      if (!empty($newLineItem->tax_amount)) {
        CRM_Financial_BAO_FinancialItem::add($newLineItem, $contribution, TRUE);
      }

      if ($this->isMembershipLineItem($lineItem)) {
        CRM_Member_BAO_MembershipPayment::create([
          'membership_id' => $lineItem['entity_id'],
          'contribution_id' => $contribution->id,
        ]);
      }
    }
  }

  /**
   * Checks if given line item already exists.
   *
   * Checks if there is already a similar line item related to the contribution,
   * by checking if there is already a line item with same entity_table,
   * entity_id, contribution_id, price_field_value_id, and price_field_id.
   *
   * @param array $lineItem
   *   Data for the line item to be used to check if it already exists.
   *
   * @return bool
   *   TRUE if it finds a line item with the same combination of fields, FALSE
   *   otherwise.
   *
   * @throws \CiviCRM_API3_Exception
   */
  private function isDuplicateLineItem($lineItem) {
    $priceFieldID = CRM_Utils_Array::value('price_field_id', $lineItem);
    $priceFieldValueID = CRM_Utils_Array::value('price_field_value_id', $lineItem);
    if (!$priceFieldID || !$priceFieldValueID) {
      return FALSE;
    }

    $result = civicrm_api3('LineItem', 'get', [
      'entity_table' => CRM_Utils_Array::value('entity_table', $lineItem),
      'entity_id' => CRM_Utils_Array::value('entity_id', $lineItem),
      'contribution_id' => CRM_Utils_Array::value('contribution_id', $lineItem),
      'price_field_id' => $priceFieldID,
      'price_field_value_id' => $priceFieldValueID,
    ]);

    if ($result['count'] > 0) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Calculates the start date renewed memberships should have.
   *
   * @return string
   *   Date the renewed memberships should have as start date.
   *
   * @throws \Exception
   */
  protected function calculateRenewedMembershipsStartDate() {
    $latestEndDates = [
      'auto_renewable' => NULL,
      'not_auto_renewable' => NULL,
    ];
    $currentPeriodLines = $this->getAllRecurringContributionActiveLineItems($this->currentRecurContributionID);

    foreach ($currentPeriodLines as $lineItem) {
      if ($lineItem['entity_table'] != 'civicrm_membership') {
        continue;
      }

      if (empty($lineItem['memberhsip_end_date'])) {
        continue;
      }

      $membershipEndDate = new DateTime($lineItem['memberhsip_end_date']);
      $isLineAutoRenewable = $lineItem['auto_renew'] == '1' ? 'auto_renewable' : 'not_auto_renewable';

      if (!isset($latestEndDates[$isLineAutoRenewable])) {
        $latestEndDates[$isLineAutoRenewable] = $membershipEndDate;
      }
      elseif ($latestEndDates[$isLineAutoRenewable] < $membershipEndDate) {
        $latestEndDates[$isLineAutoRenewable] = $membershipEndDate;
      }
    }

    // If there are no auto-renewable lines, we use the latest end date of
    // non-renewable lines. This happens when a membership is set not to
    // auto-renew for a period and a new membership is added to the next period.
    $latestDate = $latestEndDates['auto_renewable'] ?: $latestEndDates['not_auto_renewable'];

    if ($latestDate) {
      $latestDate->add(new DateInterval('P1D'));

      return $latestDate->format('Y-m-d');
    }

    return NULL;
  }

  /**
   * Check if update start date renewal is selected.
   *
   * @return bool
   */
  public static function isUpdateStartDateRenewal() {
    $updateStartDateRenewalSetting = SettingsManager::getUpdateStartDateRenewal();
    if ($updateStartDateRenewalSetting == 1) {
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Creates a subscription line item for the membership
   * we are going to current membership to in case
   * it is upgradable.
   *
   * @param int $newMembershipTypeId
   * @param int $recurContributionID
   * @param string $lineItemStartDate
   */
  protected function createUpgradableSubscriptionMembershipLine($newMembershipTypeId, $recurContributionID, $lineItemStartDate) {
    $newPriceFieldValue = civicrm_api3('PriceFieldValue', 'get', [
      'sequential' => 1,
      'membership_type_id' => $newMembershipTypeId,
      'options' => ['sort' => 'id ASC', 'limit' => 1],
    ])['values'][0];

    $newLineItemParams = [
      'entity_id' => $recurContributionID,
      'entity_table' => 'civicrm_contribution_recur',
      'qty' => 1,
      'price_field_id' => $newPriceFieldValue['price_field_id'],
      'price_field_value_id' => $newPriceFieldValue['id'],
      'label' => $newPriceFieldValue['label'],
      'financial_type_id' => $newPriceFieldValue['financial_type_id'],
    ];

    $newLineItemParams['unit_price'] = $this->calculateUpgradedMembershipPrice($newMembershipTypeId);
    $newLineItemParams['line_total'] = MoneyUtilities::roundToCurrencyPrecision($newLineItemParams['unit_price'] * $newLineItemParams['qty']);
    $newLineItemParams['tax_amount'] = $this->calculateLineItemTaxAmount($newLineItemParams['line_total'], $newPriceFieldValue['financial_type_id']);

    $newLineItem = civicrm_api3('LineItem', 'create', $newLineItemParams);

    CRM_MembershipExtras_BAO_ContributionRecurLineItem::create([
      'contribution_recur_id' => $recurContributionID,
      'line_item_id' => $newLineItem['id'],
      'start_date' => $lineItemStartDate,
      'auto_renew' => 1,
    ]);
  }

  private function calculateUpgradedMembershipPrice($membershipTypeId) {
    $membershipMinimumFee = civicrm_api3('MembershipType', 'getvalue', [
      'return' => 'minimum_fee',
      'id' => $membershipTypeId,
    ]);

    return $this->calculateSingleInstallmentAmount($membershipMinimumFee);
  }

  /**
   * Duplicates given subscription line with the given start date.
   *
   * @param array $lineItemParams
   * @param string $startDate
   * @param int $newRecurContributionId
   */
  protected function duplicateSubscriptionLine($lineItemParams, $startDate, $newRecurContributionId) {
    $lineItemParams['unit_price'] = $this->calculateLineItemUnitPrice($lineItemParams) ?: 0;
    $lineItemParams['line_total'] = MoneyUtilities::roundToCurrencyPrecision($lineItemParams['unit_price'] * $lineItemParams['qty']) ?: 0;
    $lineItemParams['tax_amount'] = $this->calculateLineItemTaxAmount($lineItemParams['line_total'], $lineItemParams['financial_type_id']) ?: 0;
    unset($lineItemParams['id']);

    $newLineItem = civicrm_api3('LineItem', 'create', $lineItemParams);

    CRM_MembershipExtras_BAO_ContributionRecurLineItem::create([
      'contribution_recur_id' => $newRecurContributionId,
      'line_item_id' => $newLineItem['id'],
      'start_date' => $startDate,
      'auto_renew' => 1,
    ]);
  }

}
