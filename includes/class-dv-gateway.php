<?php

namespace DvWoocommerce;

use DvNet\DvNetClient\Dto\WebhookMapper\ConfirmedWebhookResponse;
use DvNet\DvNetClient\MerchantClient;
use DvNet\DvNetClient\MerchantMapper;
use DvNet\DvNetClient\MerchantUtilsManager;
use DvNet\DvNetClient\SimpleHttpClient;
use DvNet\DvNetClient\WebhookMapper;
use WC_Payment_Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DV_Gateway extends WC_Payment_Gateway {
	private $url;
	private $apiKey;
	private $apiSecret;

	public function __construct() {
		$this->id                 = 'dv_gateway';
		$this->icon               = '';
		$this->has_fields         = false;
		$this->method_title       = 'DV.net Gateway';
		$this->method_description = 'Allows payments with DV.net';

		$this->init_form_fields();
		$this->init_settings();

		$this->title        = $this->get_option( 'title' );
		$this->description  = $this->get_option( 'description' );
		$this->enabled      = $this->get_option( 'enabled' );

		$this->url    = $this->get_option( 'url' );
		$this->apiKey = $this->get_option( 'api_key' );
		$this->apiSecret = $this->get_option( 'api_secret' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
		add_action( 'woocommerce_api_dv_gateway', [ $this, 'handle_webhook' ] );
	}

	public function init_form_fields() {
		$this->form_fields = [
			'enabled' => [
				'title'   => 'Enable/Disable',
				'type'    => 'checkbox',
				'label'   => 'Enable DV.net Gateway',
				'default' => 'yes'
			],
			'title' => [
				'title'       => 'Title',
				'type'        => 'text',
				'description' => 'This controls the title which the user sees during checkout.',
				'default'     => 'Pay with DV.net',
				'desc_tip'    => true,
			],
			'description' => [
				'title'       => 'Description',
				'type'        => 'textarea',
				'description' => 'This controls the description which the user sees during checkout.',
				'default'     => 'Pay via our secure payment gateway.',
			],
			'merchant_url' => [
				'title'       => 'Merchant Url',
				'type'        => 'url'
			],
			'api_key' => [
				'title'       => 'API Key',
				'description' => 'This key is using for communication from your store to merchant',
				'type'        => 'password',
			],
			'api_secret' => [
				'title'       => 'API Secret',
				'description' => 'This key is using for validation webhooks from merchant',
				'type'        => 'password',
			]
		];
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		$merchantUrl = $this->get_option( 'merchant_url' );
		$apiKey = $this->get_option( 'api_key' );

		if ( empty($merchantUrl) || empty($apiKey) ) {
			wc_add_notice( 'Payment gateway is not configured. Please contact support.', 'error' );
			return;
		}

		if ( ! $order ) {
			wc_add_notice( 'Payment error: order not found.', 'error' );
			return;
		}

		try {
			$email = $order->get_billing_email();
			if ( ! $email && $order->get_user() ) {
				$email = $order->get_user()->user_email;
			}

			$amount_usd = $this->expected_usd( $order );

			$result = (new MerchantClient(
				new SimpleHttpClient(),
				new MerchantMapper(),
				$merchantUrl,
				$apiKey,
			))->getExternalWallet(
				storeExternalId: (string) $order->get_id(),
				email: $email,
				amount: (string) $amount_usd,
				currency: 'USD',
			);

			return [
				'result'   => 'success',
				'redirect' => $result->payUrl,
			];
		} catch ( \Exception $e ) {
			wc_add_notice( 'Payment error: ' . $e->getMessage(), 'error' );
			return;
		}
	}

	public function handle_webhook() {
		$payload = file_get_contents( 'php://input' );

		if ( ! $payload ) {
			wp_die( 'No payload received', 'DV.net Webhook Error', [ 'response' => 400 ] );
		}

		try {
			$webhookResponse = new WebhookMapper();
			$hashChecker = new MerchantUtilsManager();
			$signature = isset( $_SERVER['HTTP_X_SIGN'] ) ? $_SERVER['HTTP_X_SIGN'] : '';

			if ( $this->apiSecret === '' || $this->apiSecret === null ) {
				wp_die( 'Invalid signature', 'DV.net Webhook Error', [ 'response' => 403 ] );
			}

			if ( ! $hashChecker->checkSign(
				clientSignature: $signature,
				clientKey: $this->apiSecret,
				requestBody: $payload,
			) ) {
				wp_die( 'Invalid signature', 'DV.net Webhook Error', [ 'response' => 403 ] );
			}

			$webhookData = $webhookResponse->mapWebhook( json_decode($payload, true) );

			if (
				$webhookData instanceof ConfirmedWebhookResponse
				&& $webhookData->type === 'PaymentReceived'
				&& $webhookData->status === 'completed'
			) {
				$order = wc_get_order( $webhookData->wallet->storeExternalId );

				if ( $order && $order->get_payment_method() === $this->id ) {
					$this->apply_payment( $order, $webhookData );
				}

				wp_send_json_success( 'Webhook processed successfully.' );
			} else {
				wp_send_json_success( 'Webhook received but not a confirmation. No action taken.' );
			}
		} catch ( \Exception $e ) {
			wp_die( 'Webhook processing error: ' . $e->getMessage(), 'DV.net Webhook Error', [ 'response' => 500 ] );
		}
	}

	private function apply_payment( $order, $webhookData ) {
		$expected = $this->expected_usd( $order );

		$amount_usd  = $webhookData->transactions->amountUsd;
		$tx_hash     = $webhookData->transactions->txHash;
		$bc_uniq_key = $webhookData->transactions->bcUniqKey;

		if ( $this->covers( $amount_usd, '0.00000001' ) && $tx_hash !== '' && $bc_uniq_key !== '' ) {
			$meta_key = '_dv_paid_tx_' . md5( $tx_hash . ':' . $bc_uniq_key );
			if ( $order->get_meta( $meta_key, true ) === '' ) {
				$order->add_meta_data( $meta_key, (string) $amount_usd, true );
				$order->save();
				$order = wc_get_order( $order->get_id() );
				if ( ! $order ) {
					return;
				}
			}
		}

		if ( $order->needs_payment() && $this->covers( $this->paid_usd( $order ), $expected ) ) {
			$order->payment_complete();
			$order->add_order_note( 'Payment successfully confirmed via DV.net Webhook.' );
		}
	}

	private function expected_usd( $order ) {
		$stored = $order->get_meta( '_dv_expected_usd', true );
		if ( $stored !== '' && $stored !== null ) {
			return $stored;
		}

		$amount_usd = $this->order_amount_usd( $order );
		if ( ! $this->covers( $amount_usd, '0.00000001' ) ) {
			throw new \Exception( 'Order total must be greater than zero.' );
		}

		$order->add_meta_data( '_dv_expected_usd', (string) $amount_usd, true );
		$order->save();

		$stored_order = wc_get_order( $order->get_id() );
		if ( $stored_order ) {
			$stored = $stored_order->get_meta( '_dv_expected_usd', true );
			if ( $stored !== '' && $stored !== null ) {
				return $stored;
			}
		}

		return $amount_usd;
	}

	private function paid_usd( $order ) {
		$paid = array();

		foreach ( $order->get_meta_data() as $meta ) {
			$data = $meta->get_data();
			if ( strpos( $data['key'], '_dv_paid_tx_' ) !== 0 ) {
				continue;
			}

			$paid[ $data['key'] ] = (string) $data['value'];
		}

		$total = '0';
		foreach ( $paid as $amount ) {
			$total = $this->add_usd( $total, $amount );
		}

		return $total;
	}

	private function order_amount_usd( $order ) {
		$amount   = $order->get_total();
		$currency = strtoupper( $order->get_currency() );

		if ( $currency === 'USD' ) {
			return round( (float) $amount, 2 );
		}

		$cache_key = 'dv_gateway_usd_rate_' . $currency;
		$rate      = get_transient( $cache_key );

		if ( ! is_numeric( $rate ) ) {
			$response = wp_remote_get(
				'https://open.er-api.com/v6/latest/' . rawurlencode( $currency ),
				[ 'timeout' => 5 ]
			);

			if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
				throw new \Exception( 'Could not convert order total to USD.' );
			}

			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if (
				empty( $body['result'] )
				|| $body['result'] !== 'success'
				|| empty( $body['rates']['USD'] )
				|| ! is_numeric( $body['rates']['USD'] )
			) {
				throw new \Exception( 'Could not convert order total to USD.' );
			}

			$rate = $body['rates']['USD'];
			set_transient( $cache_key, (string) $rate, HOUR_IN_SECONDS );
		}

		return round( (float) $amount * (float) $rate, 2 );
	}

	private function covers( $paid, $expected ) {
		$paid     = $this->split_usd( $paid );
		$expected = $this->split_usd( $expected );

		if ( $paid === null || $expected === null ) {
			return false;
		}

		if ( strlen( $paid[0] ) !== strlen( $expected[0] ) ) {
			return strlen( $paid[0] ) > strlen( $expected[0] );
		}

		$integer = strcmp( $paid[0], $expected[0] );
		if ( $integer !== 0 ) {
			return $integer > 0;
		}

		$scale = max( strlen( $paid[1] ), strlen( $expected[1] ) );

		return strcmp(
			str_pad( $paid[1], $scale, '0' ),
			str_pad( $expected[1], $scale, '0' )
		) >= 0;
	}

	private function split_usd( $value ) {
		$value = trim( (string) $value );
		if ( ! preg_match( '/^\d+(?:\.\d+)?$/', $value ) ) {
			return null;
		}

		$parts   = explode( '.', $value, 2 );
		$integer = ltrim( $parts[0], '0' );

		return array( $integer === '' ? '0' : $integer, isset( $parts[1] ) ? $parts[1] : '' );
	}

	private function add_usd( $left, $right ) {
		$left  = $this->split_usd( $left );
		$right = $this->split_usd( $right );
		if ( $left === null || $right === null ) {
			return '0';
		}

		$scale  = max( strlen( $left[1] ), strlen( $right[1] ) );
		$sum    = $this->add_digit_strings(
			$left[0] . str_pad( $left[1], $scale, '0' ),
			$right[0] . str_pad( $right[1], $scale, '0' )
		);

		if ( $scale === 0 ) {
			return $sum;
		}

		$sum     = str_pad( $sum, $scale + 1, '0', STR_PAD_LEFT );
		$integer = ltrim( substr( $sum, 0, -$scale ), '0' );
		$frac    = substr( $sum, -$scale );

		return ( $integer === '' ? '0' : $integer ) . '.' . $frac;
	}

	private function add_digit_strings( $left, $right ) {
		$width = max( strlen( $left ), strlen( $right ) );
		$left  = str_pad( $left, $width, '0', STR_PAD_LEFT );
		$right = str_pad( $right, $width, '0', STR_PAD_LEFT );
		$carry = 0;
		$sum   = '';

		for ( $i = $width - 1; $i >= 0; $i-- ) {
			$digit = (int) $left[ $i ] + (int) $right[ $i ] + $carry;
			$sum   = ( $digit % 10 ) . $sum;
			$carry = intdiv( $digit, 10 );
		}

		if ( $carry ) {
			$sum = $carry . $sum;
		}

		$sum = ltrim( $sum, '0' );

		return $sum === '' ? '0' : $sum;
	}
}
