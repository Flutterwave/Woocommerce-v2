<?php
/**
 * Verification must finish before a webhook can be marked processed.
 *
 * @package Flutterwave\WooCommerce\Tests
 */

use Flutterwave\WooCommerce\Client\FLW_WC_Payment_Gateway_Sdk;
use Flutterwave\WooCommerce\Contracts\FLW_WC_Payment_Gateway_Event_Handler_Interface;

/**
 * Exercise the SDK's actual request path with queued verification replies.
 */
class Test_Flutterwave_Webhook_Retry extends WP_UnitTestCase {

	/**
	 * Respond only to transaction verification. No live API calls.
	 *
	 * @param array $responses Responses in delivery order.
	 */
	private function mock_verification( array $responses ) {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$responses ) {
				if ( false === strpos( $url, '/transactions/verify_by_reference?' ) ) {
					return $pre;
				}
				return array_shift( $responses );
			},
			10,
			3
		);
	}

	/**
	 * Verification failures that do not tell us whether a charge succeeded.
	 *
	 * @return array
	 */
	public static function transient_responses() {
		return array(
			'timeout'         => array( new WP_Error( 'http_request_failed', 'Timed out' ) ),
			'unreadable'      => array( array( 'body' => '<html>Unavailable</html>' ) ),
			'incomplete'      => array( array( 'body' => '{"status":"success","data":null}' ) ),
			'request timeout' => array(
				array(
					'response' => array( 'code' => 408 ),
					'body'     => '{"status":"error"}',
				),
			),
			'gateway failure' => array(
				array(
					'response' => array( 'code' => 502 ),
					'body'     => '{"status":"error"}',
				),
			),
			'rate limit'      => array(
				array(
					'response' => array( 'code' => 429 ),
					'body'     => '{"status":"error"}',
				),
			),
		);
	}

	/**
	 * A later delivery can verify the same transaction.
	 *
	 * @dataProvider transient_responses
	 * @param array|WP_Error $transient Inconclusive first response.
	 */
	public function test_unknown_result_can_be_retried( $transient ) {
		$this->mock_verification(
			array(
				$transient,
				array( 'body' => '{"status":"success","data":{"status":"successful"}}' ),
			)
		);
		$event   = (object) array( 'tx_ref' => 'WOOC_42_retry' );
		$handler = $this->createMock( FLW_WC_Payment_Gateway_Event_Handler_Interface::class );
		$handler->expects( $this->never() )->method( 'on_failure' );
		$handler->expects( $this->once() )->method( 'on_successful' );
		$sdk = new FLW_WC_Payment_Gateway_Sdk( 'test' );
		$sdk->set_event_handler( $handler );

		$claims = 0;
		$claim  = static function () use ( &$claims ) {
			++$claims;
			return true;
		};

		$this->assertFalse( $sdk->webhook_verify( 'charge.completed', $event, $claim ) );
		$this->assertSame( 0, $claims );
		$this->assertTrue( $sdk->webhook_verify( 'charge.completed', $event, $claim ) );
		$this->assertSame( 1, $claims );
	}

	/**
	 * A definitive negative result is still dispatched to the failure handler.
	 */
	public function test_definite_failure_is_handled_without_retry() {
		$this->mock_verification( array( array( 'body' => '{"status":"error","message":"Not found"}' ) ) );
		$handler = $this->createMock( FLW_WC_Payment_Gateway_Event_Handler_Interface::class );
		$handler->expects( $this->once() )->method( 'on_failure' );
		$handler->expects( $this->never() )->method( 'on_successful' );
		$sdk = new FLW_WC_Payment_Gateway_Sdk( 'test' );
		$sdk->set_event_handler( $handler );

		$this->assertTrue( $sdk->webhook_verify( 'charge.completed', (object) array( 'tx_ref' => 'WOOC_42_failed' ) ) );
	}

	/**
	 * Only the delivery that recorded the id should update the order.
	 */
	public function test_another_delivery_finished_during_verification() {
		$this->mock_verification( array( array( 'body' => '{"status":"success","data":{"status":"successful"}}' ) ) );
		$handler = $this->createMock( FLW_WC_Payment_Gateway_Event_Handler_Interface::class );
		$handler->expects( $this->never() )->method( 'on_successful' );
		$handler->expects( $this->never() )->method( 'on_failure' );
		$sdk = new FLW_WC_Payment_Gateway_Sdk( 'test' );
		$sdk->set_event_handler( $handler );

		$this->assertTrue( $sdk->webhook_verify( 'charge.completed', (object) array( 'tx_ref' => 'WOOC_42_overlap' ), '__return_false' ) );
	}

	/**
	 * The shared lookup must not turn a transient server error into a cancellation.
	 */
	public function test_unavailable_verification_leaves_cancellation_pending() {
		$this->mock_verification(
			array(
				array(
					'response' => array( 'code' => 503 ),
					'body'     => '{"status":"error"}',
				),
			)
		);
		$handler = $this->createMock( FLW_WC_Payment_Gateway_Event_Handler_Interface::class );
		$handler->expects( $this->never() )->method( 'on_cancel' );
		$handler->expects( $this->never() )->method( 'on_successful' );
		$sdk = new FLW_WC_Payment_Gateway_Sdk( 'test' );
		$sdk->set_event_handler( $handler );
		$sdk->cancel_payment( 'WOOC_42_deferred' );
	}
}
