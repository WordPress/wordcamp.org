<?php

namespace WordCamp\Reports\Tests;

use ReflectionMethod, WP_UnitTestCase;
use QuickBooksOnline\API\Data\IPPPayment;
use WordCamp\Reports\Report\Sponsor_Invoices;

defined( 'WPINC' ) || die();

/**
 * @group wordcamp-reports
 */
class Test_Sponsor_Invoices extends WP_UnitTestCase {
	/**
	 * Build a payment for the given transactions.
	 *
	 * @param string $amount The payment's total.
	 * @param mixed  $lines  The payment's lines.
	 */
	protected function create_payment( string $amount, $lines ): IPPPayment {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- QBO's names.
		$payment              = new IPPPayment();
		$payment->TxnDate     = '2026-12-01';
		$payment->CurrencyRef = 'USD';
		$payment->TotalAmt    = $amount;
		$payment->Line        = $lines;
		// phpcs:enable

		return $payment;
	}

	/**
	 * Payments are matched to their invoices without writing to the QBO objects, which is deprecated in PHP 8.2.
	 *
	 * @covers WordCamp\Reports\Report\Sponsor_Invoices::normalize_payments
	 */
	public function test_normalize_payments(): void {
		$invoice  = (object) array(
			'TxnType' => 'Invoice',
			'TxnId'   => '12',
		);
		$other    = (object) array(
			'TxnType' => 'Invoice',
			'TxnId'   => '99',
		);
		$deposit  = (object) array(
			'TxnType' => 'Deposit',
			'TxnId'   => '12',
		);
		$payments = array(
			$this->create_payment( '1', (object) array( 'LinkedTxn' => $invoice ) ),
			$this->create_payment( '2', array( (object) array(), (object) array( 'LinkedTxn' => array( $deposit, $other, $invoice ) ) ) ),
			$this->create_payment( '3', (object) array( 'LinkedTxn' => $deposit ) ),
			$this->create_payment( '4', (object) array( 'LinkedTxn' => $other ) ),
			$this->create_payment( '5', null ),
		);
		$invoices = array(
			12 => array(
				'wordcamp_name' => 'WordCamp Test',
				'sponsor_name'  => 'Sponsor',
				'invoice_title' => 'Gold',
			),
		);

		$report = new Sponsor_Invoices( '2026-12-01', '2026-12-31' );
		$method = new ReflectionMethod( $report, 'normalize_payments' );
		$result = $method->invoke( $report, $payments, $invoices );

		$this->assertObjectNotHasProperty( 'invoice_id', $payments[0] );
		$this->assertSame( array( '1', '2' ), wp_list_pluck( $result, 'amount' ) );
		$this->assertSame(
			array(
				'date'          => '2026-12-01',
				'type'          => 'Payment',
				'invoice_id'    => 12,
				'wordcamp_name' => 'WordCamp Test',
				'sponsor_name'  => 'Sponsor',
				'invoice_title' => 'Gold',
				'currency'      => 'USD',
				'amount'        => '1',
			),
			$result[0]
		);
	}
}
