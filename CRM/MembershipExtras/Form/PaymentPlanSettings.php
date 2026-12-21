<?php
use CRM_MembershipExtras_Service_SupportedPaymentProcessors as SupportedPaymentProcessors;

/**
 * Payment Plan Settings form controller
 *
 * @see http://wiki.civicrm.org/confluence/display/CRMDOC43/QuickForm+Reference
 */
class CRM_MembershipExtras_Form_PaymentPlanSettings extends CRM_Core_Form {

  /**
   * Contains the setting field names for payment plan.
   * Used for caching the list since it require an API
   * call to get it.
   *
   * @var string[]
   */
  private $settingFields = [];

  /**
   * @inheritdoc
   */
  public function buildQuickForm() {
    CRM_Utils_System::setTitle(ts('Payment Plan Settings'));

    $settingFieldNames = [];
    $settingFields  = $this->getSettingFields();

    foreach ($settingFields as $name => $field) {
      switch ($name) {
        case 'membershipextras_paymentplan_default_processor':
          $this->addDefaultProcessorField($field);
          break;

        case 'membershipextras_customgroups_to_exclude_for_autorenew':
          $this->addCustomGroupsToExcludeField($field);
          break;

        case CRM_MembershipExtras_Service_CancelledMembershipStatus::SETTING:
          $this->addCancelledStatusesField($field);
          break;

        case 'membershipextras_webform_existing_membership_mode':
          $this->addWebformExistingMembershipModeField($field);
          break;

        default:
          $this->addSettingField($field);
          break;
      }

      $settingFieldNames[] = $name;
    }

    $this->addButtons([
      [
        'type' => 'submit',
        'name' => ts('Submit'),
        'isDefault' => TRUE,
      ],
      [
        'type' => 'cancel',
        'name' => ts('Cancel'),
      ],
    ]);

    $this->assign('settingFields', $settingFieldNames);
  }

  /**
   * Adds the 'Re-joining through a webform' select (MRJ-001.1).
   *
   * @param array $field
   */
  private function addWebformExistingMembershipModeField($field) {
    $this->add(
      $field['html_type'],
      $field['name'],
      ts($field['title']),
      CRM_MembershipExtras_SettingsManager::getWebformExistingMembershipModeOptions(),
      $field['is_required']
    );
  }

  /**
   * Adds default processor field to the form.
   *
   * @param array $defaultProcessorField
   */
  private function addDefaultProcessorField($defaultProcessorField) {
    $processorOptions = ['' => ts('- select -')] + SupportedPaymentProcessors::getIDNameMap();

    $this->add(
      $defaultProcessorField['html_type'],
      $defaultProcessorField['name'],
      ts($defaultProcessorField['title']),
      $processorOptions,
      $defaultProcessorField['is_required'],
      ''
    );
  }

  private function addCustomGroupsToExcludeField($field) {
    $customGroups = ['' => ts('- select -')] + $this->getCustomGroupsToExcludeFieldOptions();

    $this->add(
      $field['html_type'],
      $field['name'],
      ts($field['title']),
      $customGroups,
      $field['is_required'],
      $field['extra_attributes']
    );
  }

  private function addCancelledStatusesField($field) {
    $this->add(
      $field['html_type'],
      $field['name'],
      ts($field['title']),
      CRM_MembershipExtras_Service_CancelledMembershipStatus::getOptions(),
      $field['is_required'],
      $field['extra_attributes']
    );
  }

  private function getCustomGroupsToExcludeFieldOptions() {
    $customGroups = civicrm_api3('CustomGroup', 'get', [
      'sequential' => 1,
      'return' => ['id', 'title', 'extends'],
      'extends' => ['IN' => ['Contribution', 'ContributionRecur']],
      'is_active' => 1,
      'options' => ['limit' => 0],
    ]);

    $customGroupsOptions = [];
    if (!empty($customGroups['values'])) {
      foreach ($customGroups['values'] as $customGroup) {
        $customGroupsOptions[$customGroup['id']] = $customGroup['extends'] . ' : ' . $customGroup['title'];
      }
    }

    return $customGroupsOptions;
  }

  /**
   * Adds a setting field to the form.
   *
   * @param array $field
   */
  private function addSettingField($field) {
    $attributes = $field['attributes'] ?? '';
    $this->add(
      $field['html_type'],
      $field['name'],
      ts($field['title']),
      $attributes,
      $field['is_required']
    );
  }

  /**
   * @inheritdoc
   */
  public function setDefaultValues() {
    $currentValues = civicrm_api3('setting', 'get',
      ['return' => array_keys($this->getSettingFields())]);

    $defaults = [];
    $domainID = CRM_Core_Config::domainID();
    foreach ($currentValues['values'][$domainID] as $name => $value) {
      $defaults[$name] = $value;
    }

    return $defaults;
  }

  /**
   * @inheritdoc
   */
  public function postProcess() {
    $settingFields = $this->getSettingFields();
    $submittedValues = $this->exportValues();

    foreach ($settingFields as $fieldName => $fieldData) {
      if (array_key_exists($fieldName, $submittedValues)) {
        $newValue = $submittedValues[$fieldName];
      }
      elseif ($fieldData['html_type'] === 'checkbox') {
        $newValue = FALSE;
      }

      Civi::settings()->set($fieldName, $newValue);
    }
  }

  /**
   * Gets the setting field names to be set on this form.
   *
   * @return array
   */
  private function getSettingFields() {
    if (!empty($this->settingFields)) {
      return $this->settingFields;
    }

    $this->settingFields = civicrm_api3('setting', 'getfields', [
      'filters' => ['group' => 'membershipextras_paymentplan'],
    ])['values'];

    return $this->settingFields;
  }

}
