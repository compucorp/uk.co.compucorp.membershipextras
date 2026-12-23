<?php

use CRM_MembershipExtras_Helper_RecurringContributionHelper as RecurringContributionHelper;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Answers as Answers;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_CancellationException as CancellationException;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Classifier as Classifier;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_FormContent as FormContent;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Mandate as Mandate;
use CRM_MembershipExtras_Service_RecurringContributionCancellation_Processor as Processor;

/**
 * QuickForm used to cancel memberships.
 */
class CRM_MembershipExtras_Form_RecurringContribution_Cancel extends CRM_Core_Form {

  /**
   * ID of recurring contribution to be cancelled.
   *
   * @var int
   */
  private $id;

  /**
   * The recurring contribution to be cancelled data.
   * @var array
   */
  private $recurContribution;

  /**
   * What kind of recurring contribution it is, and what hangs on it.
   *
   * @var \CRM_MembershipExtras_Service_RecurringContributionCancellation_Classification
   */
  private $classification;

  /**
   * @var \CRM_MembershipExtras_Service_RecurringContributionCancellation_FormContent
   */
  private $content;

  /**
   * @inheritdoc
   */
  public function preProcess() {
    $this->id = CRM_Utils_Request::retrieve('crid', 'Positive', $this, TRUE);

    $this->recurContribution = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('contact_id', 'contribution_status_id:label')
      ->addWhere('id', '=', $this->id)
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->execute()
      ->first();
    if (!is_array($this->recurContribution)) {
      CRM_Core_Error::statusBounce(ts('Recurring contribution #%1 was not found.', [1 => $this->id]));
    }
    // The Cancel link is not offered for these, but the address can be typed.
    if (!RecurringContributionHelper::filterActive([$this->id])) {
      CRM_Core_Error::statusBounce(ts('Recurring contribution #%1 is %2, so it cannot be cancelled.', [
        1 => $this->id,
        2 => $this->recurContribution['contribution_status_id:label'],
      ]));
    }

    $this->classification = Classifier::classify($this->id);
    $mandate = new Mandate($this->classification);
    if (!$mandate->canBeCancelled()) {
      CRM_Core_Error::statusBounce(ts('Recurring contribution #%1 cannot be cancelled here, because the extension of its payment processor does not support it.', [1 => $this->id]));
    }
    $this->content = new FormContent($this->classification, $mandate);
    $this->assign('messages', array_merge([$this->content->getOpeningMessage()], $this->content->getNotices()));
    $this->assign('memberships', $this->content->getMemberships());
    $this->assign('endedMembershipNotices', $this->content->getEndedMembershipNotices());
    $this->assign('notChangedNotice', $this->content->getNotChangedNotice());
  }

  /**
   * @inheritdoc
   */
  public function buildQuickForm() {
    if ($this->classification->isPaymentPlan()) {
      $this->setTitle(ts('Cancel Payment Plan #%1', [1 => $this->id]));
    }
    else {
      $this->setTitle(ts('Cancel Recurring Contribution #%1', [1 => $this->id]));
    }

    $reasonQuestion = $this->content->getReasonQuestion();
    if ($reasonQuestion) {
      $this->addRadio('cancel_reason', $reasonQuestion['label'], Answers::getReasonLabels(), [], NULL, TRUE, $this->describeOptions('cancel_reason', $reasonQuestion['help']));
      $this->assign('reasonHelp', $reasonQuestion['help']);
      $this->addFormRule([self::class, 'checkReason']);
    }

    $endDateQuestion = $this->content->getEndDateQuestion();
    if ($endDateQuestion) {
      $this->addRadio('end_date_option', $endDateQuestion['label'], $endDateQuestion['options'], [], NULL, FALSE, $this->describeOptions('end_date_option', $endDateQuestion['help']));
      // CiviCRM moves to the first text field of a popup, unless it has this
      // class. The calendar would then open by itself.
      $this->add('datepicker', 'end_date', ts('End date'), ['class' => 'dateplugin'], FALSE, ['time' => FALSE]);
      $this->assign('endDateHelp', $endDateQuestion['help']);
      $this->addFormRule([self::class, 'formRule'], $this);
    }

    $instalmentsQuestion = $this->content->getInstalmentsQuestion();
    if ($instalmentsQuestion) {
      $this->addRadio('pending_instalments', $instalmentsQuestion['label'], $instalmentsQuestion['options'], [], NULL, FALSE, $this->describeOptions('pending_instalments', $instalmentsQuestion['help']));
      $this->assign('instalmentsQuestion', $instalmentsQuestion);
    }

    $confirmLines = $this->content->getConfirmLines();
    $this->assign('confirmLines', $confirmLines);

    // The script only shows, hides and fills in. Every text is made here.
    $this->assign('settings', json_encode([
      'memberships' => $this->content->getMemberships(),
      'endDate' => $endDateQuestion,
      'confirmLines' => $confirmLines,
      'dateMarker' => FormContent::DATE_MARKER,
      // A chosen date is shown as the server shows dates.
      'dates' => [
        'format' => CRM_Core_Config::singleton()->dateformatFull,
        'months' => CRM_Utils_Date::getFullMonthNames(),
        'shortMonths' => CRM_Utils_Date::getAbbrMonthNames(),
        // In the order of the week in this language, so the keys are kept.
        'days' => (object) CRM_Utils_Date::getFullWeekdayNames(),
        'shortDays' => (object) CRM_Utils_Date::getAbbrWeekdayNames(),
      ],
    ]));
    Civi::resources()->addScriptFile('uk.co.compucorp.membershipextras', 'js/cancelRecurringContribution.js');
    Civi::resources()->addStyleFile('uk.co.compucorp.membershipextras', 'css/cancelRecurringContribution.css');

    $this->addButtons([
      [
        'type' => 'submit',
        'name' => $this->classification->isPaymentPlan() ? ts('Cancel payment plan') : ts('Cancel recurring contribution'),
        'isDefault' => TRUE,
      ],
      [
        'type' => 'cancel',
        'name' => ts('Close'),
      ],
    ]);
  }

  /**
   * Links the help text under each answer to its radio button, for screen
   * readers.
   */
  private function describeOptions(string $question, array $help): array {
    $attributes = [];
    foreach (array_keys($help) as $answer) {
      $attributes[$answer] = ['aria-describedby' => "{$question}_{$answer}_help"];
    }

    return $attributes;
  }

  /**
   * Accepts only the two reasons.
   *
   * QuickForm drops an answer that it doesn't know after checking the form, so
   * it would count as the default one, and the end date would not be checked.
   *
   * @param array $values
   *
   * @return array|true
   */
  public static function checkReason($values) {
    $reason = $values['cancel_reason'] ?? '';
    if ($reason === '' || array_key_exists($reason, Answers::getReasonLabels())) {
      return TRUE;
    }

    return ['cancel_reason' => ts('Choose one of the reasons.')];
  }

  /**
   * Checks the end date, when the member is leaving.
   *
   * @param array $values
   * @param array $files
   * @param self $form
   *
   * @return array|true
   */
  public static function formRule($values, $files, $form) {
    if (($values['cancel_reason'] ?? NULL) !== Answers::REASON_LEAVING) {
      return TRUE;
    }

    switch ($values['end_date_option'] ?? NULL) {
      case Answers::END_DATE_TODAY:
        $error = $form->content->checkEndDate(CRM_Utils_Time::date('Y-m-d'));
        return $error ? ['end_date_option' => htmlspecialchars($error)] : TRUE;

      case Answers::END_DATE_OTHER:
        if (empty($values['end_date'])) {
          return ['end_date' => ts('Choose a date.')];
        }
        // The mandate is cancelled before anything is saved, so a date that
        // can't be saved has to be stopped here.
        $date = DateTime::createFromFormat('!Y-m-d', $values['end_date']);
        if (!$date || $date->format('Y-m-d') !== $values['end_date']) {
          return ['end_date' => ts('This is not a valid date.')];
        }
        $error = $form->content->checkEndDate($values['end_date']);
        return $error ? ['end_date' => htmlspecialchars($error)] : TRUE;

      default:
        return TRUE;
    }
  }

  /**
   * @inheritdoc
   */
  public function setDefaultValues() {
    return [
      'cancel_reason' => Answers::REASON_LEAVING,
      'end_date_option' => Answers::END_DATE_KEEP,
      'pending_instalments' => Answers::INSTALMENTS_CANCEL,
    ];
  }

  /**
   * Cancels it with the answers given.
   *
   * Everything is worked out again here, because the records can have changed
   * since the form was opened.
   */
  public function postProcess() {
    $values = $this->controller->exportValues($this->_name);
    $classification = Classifier::classify($this->id);
    if (!empty($this->_submitValues['cancel_reason']) && !$classification->hasMemberships()) {
      // Staff answered for the memberships, but they are no longer paid through
      // this plan. Cancelling only this plan would not do what they asked.
      CRM_Core_Session::setStatus(
        ts('Nothing was changed: the memberships of #%1 have changed since you opened the form. For example, the plan has renewed. Open the form again to see what can be cancelled now.', [1 => $this->id]),
        ts('Cancellation Failed'),
        'error'
      );
      return;
    }
    $answers = new Answers(
      $values['cancel_reason'] ?? Answers::REASON_LEAVING,
      $values['end_date_option'] ?? Answers::END_DATE_KEEP,
      empty($values['end_date']) ? NULL : $values['end_date'],
      $values['pending_instalments'] ?? Answers::INSTALMENTS_CANCEL
    );

    try {
      (new Processor($classification, new Mandate($classification), $answers))->process();
    }
    catch (CancellationException $e) {
      $reason = [1 => htmlspecialchars($e->getMessage())];
      $message = $e->isStoppedByProvider()
        ? ts('The payment provider has stopped collecting, but nothing else was changed: %1 Cancel it again to finish.', $reason)
        : ts('Nothing was changed: %1', $reason);
      CRM_Core_Session::setStatus($message, ts('Cancellation Failed'), 'error');
      return;
    }

    $message = $classification->isPaymentPlan() ? ts('Payment plan #%1 is cancelled.', [1 => $this->id]) : ts('Recurring contribution #%1 is cancelled.', [1 => $this->id]);
    CRM_Core_Session::setStatus($message, ts('Cancelled'), 'success');
    // A popup closes. A page would show the form again, as if nothing happened.
    $this->controller->setDestination(
      CRM_Utils_System::url('civicrm/contact/view', "reset=1&cid={$this->recurContribution['contact_id']}&selectedChild=contribute", FALSE, NULL, FALSE)
    );
  }

}
