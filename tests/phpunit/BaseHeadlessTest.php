<?php

use Civi\Test\HeadlessInterface;
use Civi\Test\TransactionalInterface;

abstract class BaseHeadlessTest extends \PHPUnit\Framework\TestCase implements
    HeadlessInterface,
    TransactionalInterface {

  public function setUpHeadless() {
    return \Civi\Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  /**
   * Gets the ID of a financial account by name.
   *
   * APIv3 PaymentProcessor.create does not resolve financial_account_id
   * from a name on CiviCRM 6.4.1, so the ID has to be passed.
   */
  protected function getFinancialAccountID(string $name): int {
    return \Civi\Api4\FinancialAccount::get(FALSE)
      ->addSelect('id')
      ->addWhere('name', '=', $name)
      ->execute()
      ->single()['id'];
  }

}
