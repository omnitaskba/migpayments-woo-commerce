<?php
/*
Plugin Name: 		Migpayments WooCommerce
Plugin URI: 		https://pay.columis.com
Description: 		A crypto payment gateway.
Version: 			1.9.8
Author: 			Columis
Author URI: 		https://columis.com
*/
 
require_once 'src/MigpaymentsService.php';
require_once 'src/MigpaymentsDecrypt.php';
require_once __DIR__.'/vendor/autoload.php';
require 'plugin-update-checker/plugin-update-checker.php';

use chillerlan\QRCode\{QRCode, QROptions};
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

if (!defined( 'ABSPATH' )) {exit;} // Exit if accessed directly

if (!function_exists('migpaymentsWcLoadGateway') && !function_exists('migpaymentsWcActionLinks'))
{
 
	global $migpayments;
	global $cryptoCurrencies;

	$updateChecker = PucFactory::buildUpdateChecker(
		'https://github.com/omnitaskba/migpayments-woo-commerce/',
		__FILE__,
		'migpayments-woo-commerce'
	);
	 
	 
	DEFINE('MIGPAYMENTSWC', 'migpayments-woocommerce');
	DEFINE('MIGPAYMENTSWC_VERSION', '1.9.8');

	if (!defined('MIGPAYMENTSWC_AFFILIATE_KEY')){
		
		DEFINE('MIGPAYMENTSWC_AFFILIATE_KEY', 	'migpayments');
		add_action( 'plugins_loaded', 		'migpaymentsWcLoadGateway', 20 );
		add_filter( 'plugin_action_links', 	'migpaymentsWcActionLinks', 10, 2 );
		add_action( 'wp_head', 'migpaymentsWcStyle' );
		add_action('wp_enqueue_scripts','migpaymentsWcScripts');
		add_filter( 'template_include', 'migpaymentsWcPageTemplate', 100);
		add_action( 'wp_ajax_migpayments_wc_get_crypto_estimate', 'migpaymentsWcAsyncGetEstimate' );
		add_action( 'wp_ajax_nopriv_migpayments_wc_get_crypto_estimate', 'migpaymentsWcAsyncGetEstimate' );

		add_action( 'wp_ajax_migpayments_wc_get_currency_blockchains', 'migpaymentsWcAsyncGetCurrencyBlockchains' );
		add_action( 'wp_ajax_nopriv_migpayments_wc_get_currency_blockchains', 'migpaymentsWcAsyncGetCurrencyBlockchains' );

		add_action( 'wp_ajax_migpayments_wc_get_payment_data', 'migpaymentsWcAsyncGetPaymentData' );
		add_action( 'wp_ajax_nopriv_migpayments_wc_get_payment_data', 'migpaymentsWcAsyncGetPaymentData' );
		
		add_action( 'wp_ajax_migpayments_wc_check_payment_status', 'migpaymentsWcCheckAsyncStatus' );
		add_action( 'wp_ajax_nopriv_migpayments_wc_check_payment_status', 'migpaymentsWcCheckAsyncStatus' );
		
		
		add_action( 'wp_ajax_migpayments_wc_get_existing_payment_data_html', 'migpaymentsWcAsyncGetExistingPaymentData' );
		add_action( 'wp_ajax_nopriv_migpayments_wc_get_existing_payment_data_html', 'migpaymentsWcAsyncGetExistingPaymentData' );
		add_action( 'before_woocommerce_init', function() {
			if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
			}
		} );

		// Hook the custom function to the 'woocommerce_blocks_loaded' action
		add_action( 'woocommerce_blocks_loaded', 'migpaymentsWcRegisterBlock' );

		register_activation_hook(__FILE__, 'activatePlugin');
		register_deactivation_hook( __FILE__, 'deactivatePlugin' );
	}

	function migpaymentsWcRegisterBlock() {
		// Check if the required class exists
		if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
	
		// Include the custom Blocks Checkout class
		require_once plugin_dir_path(__FILE__) . 'class-block.php';
	
		// Hook the registration function to the 'woocommerce_blocks_payment_method_type_registration' action
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function( Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry ) {
				// Register an instance of My_Custom_Gateway_Blocks
				$payment_method_registry->register( new WcMigpaymentsGateway_Blocks );
			}
		);
	}
	
	function activatePlugin () {
		createRedirectPage('migpayments-payment-instructions');
	}

	function deactivatePlugin(){
		if( wp_next_scheduled( 'wc_migpayments_every_minute_event' ) ){
			wp_clear_scheduled_hook( 'wc_migpayments_every_minute_event' );
		}
	
	}

	function createRedirectPage($pageName) {
		$pageExists = false;
		$pages = get_pages();
		foreach ($pages as $page) {
			if ($page->post_name == $pageName) {
				$pageExists = true;
				break;
			}
		}
		if (!$pageExists) {
			wp_insert_post ([
				'post_type' =>	'page',
				'post_title' => 'Migpayments Payment Instructions',
				'post_content' => '<strong>Please send whole amount in ONE transaction.</strong></br><strong>
									Please add the mining fee on top of the displayed amount.</strong></br><hr>',
				'post_name' => $pageName,
				'post_status' => 'publish',
				'post_type' => 'page',
				'meta_input' => ['visibility' => 'private'],
				
			]);
		}
	}

	/**
	 * Load order from request and verify order key. Sends 403 and exits on failure.
	 */
	function migpaymentsWcGetVerifiedOrder( $request ) {
		$orderId  = isset( $request['order_id'] ) ? absint( $request['order_id'] ) : 0;
		$orderKey = isset( $request['order_key'] ) ? wc_clean( wp_unslash( $request['order_key'] ) ) : '';
		$order    = $orderId ? wc_get_order( $orderId ) : false;

		if ( ! $order || ! $orderKey || ! hash_equals( $order->get_order_key(), $orderKey ) ) {
			wp_send_json_error( 'Invalid order.', 403 );
		}

		return $order;
	}

	function migpaymentsWcStyle() {
		wp_enqueue_style('migpaymentsWcStyle',
						plugin_dir_url(__FILE__) . '/assets/css/migpayments_style.css?v='. MIGPAYMENTSWC_VERSION);
	}
	
	function migpaymentsWcScripts(){
		if ( is_page( 'migpayments-payment-instructions' ) ) {

			wp_register_script( 'redirect-js',   plugin_dir_url(__FILE__) . '/assets/js/migpayments_scripts.js' );

			wp_localize_script(
				'redirect-js',
				'ajaxObj',
				array(
					'ajaxurl' => admin_url('admin-ajax.php'),
					'orderId' => isset( $_GET['orderId'] ) ? absint( $_GET['orderId'] ) : 0,
					'redirectUrl' => isset( $_GET['success_url'] ) ? esc_url_raw( wp_unslash( $_GET['success_url'] ) ) : ''
				)
			);
		 
			wp_enqueue_script( 'redirect-js' );
  
		}
 
	}

	function migpaymentsWcAsyncGetPaymentData()
	{
		$migpayments = new WcMigpaymentsGateway();

		$order = migpaymentsWcGetVerifiedOrder( $_POST );

		if ( $order->get_payment_method() !== $migpayments->id || ! $order->has_status( 'pending' ) ) {
			wp_send_json_error( 'Order is not awaiting crypto payment.', 403 );
		}

		// Payment data already issued for this order: show it again instead of requesting a new one
		if ( $order->get_meta( '_migpayments_worder_crypto_address', true ) ) {
			migpaymentsWcAsyncGetExistingPaymentData();
		}

		$orderId =  $order->get_id();
		$fiatCurrencyCode = $order->get_currency();
		$orderTotal = $order->get_total();
		$cryptoCurrencyCode = isset( $_POST['currency_code'] ) ? wc_clean( wp_unslash( $_POST['currency_code'] ) ) : '';
		$blockchainCode = isset( $_POST['block_chain_code'] ) ? wc_clean( wp_unslash( $_POST['block_chain_code'] ) ) : '';

		if ( ! in_array( $cryptoCurrencyCode, $migpayments->cryptoCurrencies, true ) ) {
			wp_send_json_error( 'Invalid currency.', 400 );
		}
		$user = $order->get_user();

		$firstName = $order->get_billing_first_name();
		$lastName = $order->get_billing_last_name();
		$email = $order->get_billing_email();
		$country = $order->get_billing_country();
		$state = $order->get_billing_state();
		$address2 = $order->get_billing_address_2() ?  ' / ' . $order->get_billing_address_2() : '';
		$address = $order->get_billing_address_1() . $address2;
		$city = $order->get_billing_city();
		$zip = $order->get_billing_postcode();
		
		$orderData = [
			'customer_email_address' =>  $user ? $user->user_email : null,
			'customer_username' =>  $user ? $user->user_login . '('. $user->display_name . ')' : null,
		 
			
		];

		$response  = MigpaymentsService::getPaymentDataHtml(
			$orderTotal,
			$cryptoCurrencyCode,
			$fiatCurrencyCode,
			$orderId,
			$migpayments->apiToken,
			$migpayments->isSandbox,
			$orderData,
			$blockchainCode,
			$firstName,
			$lastName,
			$email,
			$address,
			$city,
			$zip,
			$country,
			$state
		);
		

		if(!$response->error && !empty($response->data['cryptoAddress'])){
			$order->update_meta_data('_migpayments_worder_crypto_amount',  $response->data['calculatedAmount']);
			$order->update_meta_data('_migpayments_worder_crypto_currency_code',  $response->data['currency']);
			$order->update_meta_data('_migpayments_worder_crypto_address',  $response->data['cryptoAddress']);
			$order->update_meta_data('_migpayments_worder_blockchain',  ucfirst($response->data['block_chain_code']));
			$order->update_meta_data('_migpayments_worder_expires_at', strtotime('+' . $response->data['expiry_in_hours'] . ' hours'));
			$order->save();
		}
		echo $response->data['html'];

		wp_die();
	}

	function migpaymentsWcAsyncGetExistingPaymentData()
	{
		$migpayments = new WcMigpaymentsGateway();

		$order = migpaymentsWcGetVerifiedOrder( $_POST );
		$currencyCode = $order->get_meta('_migpayments_worder_crypto_currency_code', true );
		$amount = $order->get_meta('_migpayments_worder_crypto_amount',true );
		$address = $order->get_meta('_migpayments_worder_crypto_address',true );
		$blockChain = $order->get_meta('_migpayments_worder_blockchain', true);
		$expiresAt = $order->get_meta('_migpayments_worder_expires_at', true);
 
		$partialPayments = 	$order->get_meta('_migpayments_worder_partial_payments', true);
		$remainingAmount = $amount;
		if($partialPayments && is_array($partialPayments)){
			foreach($partialPayments as $obj){
				$remainingAmount = bcsub($remainingAmount, $obj['amount'], 8 );
			}
		}
		
		$response  = MigpaymentsService::generatePaymentDataHtml(
			$migpayments,
			$remainingAmount,
			$currencyCode,
			$address, 
			$blockChain,
			$expiresAt
		);

		echo $response;

		wp_die();
	}

	function migpaymentsWcAsyncGetEstimate()
	{
		$migpayments = new WcMigpaymentsGateway();
		$order = migpaymentsWcGetVerifiedOrder( $_POST );

		$fiatCurrencyCode = $order->get_currency();
		$orderTotal = $order->get_total();

		$response  = MigpaymentsService::getCryptoPricesHtml($orderTotal, $migpayments->cryptoCurrencies,
																$fiatCurrencyCode, $migpayments->apiToken, $migpayments->isSandbox);
		
		if(!$response->error)
		{
			echo $response->data;
		} else {
			echo 'Failed to get crypto estimate';
		}
		
		wp_die();
	}

	function migpaymentsWcAsyncGetCurrencyBlockchains()
	{
	 
		$currencyCode = isset( $_POST['currency_code'] ) ? wc_clean( wp_unslash( $_POST['currency_code'] ) ) : '';

		$migpayments = new WcMigpaymentsGateway();
		$response  = MigpaymentsService::getCurrencyBlockchains($currencyCode, $migpayments->isSandbox);
		
		if(!$response->error)
		{
			if(function_exists('wc_get_logger')){
				$log = wc_get_logger();
			}

			$log->info(json_encode($response->data), ['source' => 'migpayments']);
			return 	wp_send_json($response->data);
		} else {
			return false;
		}
		
		wp_die();
	}

	function migpaymentsWcCheckAsyncStatus() {
		 
		$order = migpaymentsWcGetVerifiedOrder( $_POST );

		$status      = $order->get_meta('_migpayments_worder_crypto_payment_status', true );
		$currencyCode = $order->get_meta('_migpayments_worder_crypto_currency_code', true );
		$amount = $order->get_meta('_migpayments_worder_crypto_amount',true );
		$address = $order->get_meta('_migpayments_worder_crypto_address',true );
		$blockChain = $order->get_meta('_migpayments_worder_blockchain', true);
		$orderStatus = $order->get_status();
		$data  = [
			'status' => $status,
			'currency_code' => $currencyCode,
			'order_number' => $order->get_id(),
			'amount' => $amount,
			'crypto_address' => $address,
			'blockchain' => $blockChain,
			'order_status' => $orderStatus
		];

		switch($status){
			case 'Completed':
				$data['redirect'] = true;
				$data['redirectUrl'] = $order->get_meta('_return_url', true );
			break;
			case 'Overpaid':
				$data['overpaid_amount'] =  $order->get_meta('_migpayments_worder_overpaid_payment_amount', true );
 			break;
			case 'Partially paid':
				$data['partial_payments'] =  $order->get_meta('_migpayments_worder_partial_payments', true);

			break;
			default:
			break;
		}
		 
		wp_send_json($data);
	}
	
	function migpaymentsWcPageTemplate( $pageTemplate )
	{
		global $migpayments;
		$migpayments = new WcMigpaymentsGateway();
		
		if ( is_page( 'migpayments-payment-instructions' ) ) {
			$pageTemplate = dirname( __FILE__ ) . '/redirect.php';
			global $cryptoCurrencies;
			
		 	$cryptoCurrencies = $migpayments->cryptoCurrencies;
			
		}
		
		return $pageTemplate;
	 
		
	}

	function migpaymentsWcActionLinks($links, $file)
	{
		static $migpaymentsPlugin;

		if (!class_exists('WC_Payment_Gateway')) return $links;

		if (false === isset($migpaymentsPlugin) || true === empty($migpaymentsPlugin)) {
			$migpaymentsPlugin = plugin_basename(__FILE__);
		}

		if ($file == $migpaymentsPlugin) {
			$settingsLink = '<a href="'.admin_url('admin.php?page=wc-settings&tab=checkout&section=migpaymentspayments').'">'
								.__( 'Settings', MIGPAYMENTSWC ).'</a>';
			array_unshift($links, $settingsLink);

			if (defined('MIGPAYMENTS'))
			{
				$unrecognizedLink = '<a href="'.admin_url('admin.php?page='.MIGPAYMENTS.'payments&s=unrecognised').'">'
									.__( 'Unrecognised', MIGPAYMENTSWC ).'</a>';
				array_unshift($links, $unrecognizedLink);
				$paymentsLink = '<a href="'.admin_url('admin.php?page='.MIGPAYMENTS.'payments&s=migpaymentswoocommerce').'">
									'.__( 'Payments', MIGPAYMENTSWC ).'</a>';
				array_unshift($links, $paymentsLink);
			}
		}

		return $links;
	}
	  
	function migpaymentsWcAddGateway( $methods )
	{
		if (!in_array('WC_Gateway_Migpayments', $methods)) {
			$methods[] = 'WcMigpaymentsGateway';
		}
		return $methods;
	}
	// Admin Order details crypto payment info
	function migpayments_wc_admin_order_stats( $order )
	{
 
		$status      = $order->get_meta('_migpayments_worder_crypto_payment_status', true );
		$cryptoCurrencyCode      = $order->get_meta('_migpayments_worder_crypto_currency_code', true );
		$cryptoAmount      = $order->get_meta('_migpayments_worder_crypto_amount', true );
		$cryptoAddress      = $order->get_meta('_migpayments_worder_crypto_address', true );
		
		if($status){
	   
			$htmlResponse = '<h3>Crypto Payment Info</h3>';
			$htmlResponse .= 'Payment Status: '. esc_html( $status ) . '<br>';
			$htmlResponse .= 'Crypto Currency: '. esc_html( $cryptoCurrencyCode ) . '<br>';
			$htmlResponse .= 'Crypto Amount: '. esc_html( $cryptoAmount ). '<br>';
			$htmlResponse .= 'Crypto Address: '. esc_html( $cryptoAddress ). '<br>';
			
			echo $htmlResponse;
		}
	
	   
		return;
	}

	function wooCommerceAvailableGateways( $availableGateways ) {
    	if (! is_checkout() ) {return $availableGateways;}
		
		if (array_key_exists('migpaymentspayments',$availableGateways)) {
			
			$availableGateways['migpaymentspayments']->order_button_text = __( 'Proceed with Migpayments', 'woocommerce' );
		}
		return $availableGateways;
	}
	// Add support for WooCommerce checkout blocks
	function custom_payment_gateway_supports_blocks($supports, $block) {
		if ($block === 'woocommerce/checkout-payment-methods') {
			$supports['supports'] = true;
		}
		return $supports;
	}
	add_filter('woocommerce_blocks_checkout_payment_methods_integration', 'custom_payment_gateway_supports_blocks', 10, 2);
 
	function migpaymentsWcLoadGateway()
	{
		// WooCommerce required
		if (!class_exists('WC_Payment_Gateway') || class_exists('WcMigpaymentsGateway')) return;

		add_filter( 'woocommerce_payment_gateways', 		'migpaymentsWcAddGateway' );
		add_action('woocommerce_admin_order_data_after_billing_address', 	'migpayments_wc_admin_order_stats');
 		add_filter( 'woocommerce_available_payment_gateways', 'wooCommerceAvailableGateways' );
 	
 		/*
		*	Payment Gateway WC Class
		*/
		class WcMigpaymentsGateway extends WC_Payment_Gateway
		{
			public $isSandbox  = true;
			public $apiToken = null;
			private $publicKey = null;
			public $fiatCurrencies         = ['EUR', 'USD'];
			public $cryptoCurrencies         = ['BTC' => 'BTC', 'ETH' => 'ETH', 'USDT' => 'USDT', 'USDC' => 'USDC'];
			public $fiatCurrency = null;
			public $url3  = '';
			public $mainPluginUrl;
 			public $cryptoAddressLabelTxt = 'address';
			public $cryptoAmountLabelTxt = 'Send this exact amount:';
			public $paymentDataErrorTxt = 'Failed to get crypto payment data.';
			public $log;
			public $icon = 'test';
			public $description;
			public $context = ['source' => 'migpayments'];
			public $redirectLogoUrl;
			public $redirectBackgroundUrl;
			public $redirectBackgroundColor;
			public $paymentRedirectUrl;
			public $expiredOrderNotificationEmails;

			public function __construct()
			{
				global $migpayments;
				if(function_exists('wc_get_logger')){
					$this->log = wc_get_logger();
				}

				$this->id                 	= 'migpaymentspayments';
				$this->mainPluginUrl 		= admin_url("plugin-install.php?tab=search&type=term&s=MigPayments");
				$this->method_title       	= __( 'Migpayments', MIGPAYMENTSWC );
				$this->method_description  	= __( "Cryptocurrency Payment Gateway: Accept BTC, ETH, USDT and USDC with ease.", MIGPAYMENTSWC ) . '</b><br>';
				$this->supports 			= ['products'];
				$this->has_fields = true;
				$this->icon = apply_filters('woocommerce'. $this->id.'icon', plugins_url("/assets/img/currencies.png", __FILE__));
				$this->fiatCurrency = get_woocommerce_currency();
		 
				if (class_exists('migpaymentsclass') && defined('MIGPAYMENTS')  && is_object($migpayments))
				{
					$this->cryptoCurrencies			= $migpayments->cryptoCurrencies();
					$this->url		= MIGPAYMENTS_ADMIN.MIGPAYMENTS."settings";
					$this->url2		= MIGPAYMENTS_ADMIN.MIGPAYMENTS."payments&s=migpaymentswoocommerce";
					$this->url3		= MIGPAYMENTS_ADMIN.MIGPAYMENTS;
				}
				 
	
				// Load the settings.
				$this->init_form_fields();
				$this->init_settings();
				$this->migpaymentsSettings();
			  
				$availableCurrenciesSetting = $this->get_option('available_currencies');
			
				if ($availableCurrenciesSetting && is_array($availableCurrenciesSetting)) {
					$availableCurrencies = array_intersect_key($this->cryptoCurrencies, array_flip($availableCurrenciesSetting));
					$this->cryptoCurrencies = $availableCurrencies;
				}
 
		
				//update payment options(woocmmerce settings - payments)
				add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
				//Webhooks
				add_action( 'woocommerce_api_crypto-payment-confirmed', array( $this, 'paymentConfirmedWebhook' ) );
				add_action( 'woocommerce_api_crypto-partial-payment', array( $this, 'partialPaymentWebhook' ) );
				add_action( 'woocommerce_api_crypto-overpaid-payment', array( $this, 'overpaidPaymentWebhook' ) );
				add_action( 'woocommerce_api_crypto-payment-failed', array( $this, 'failedPaymentWebhook' ) );
				 
				return true;
			}

			/**
			 * Log that a wc-api webhook request reached PHP (before decrypt). Use for tracing CDN/WAF drops.
			 */
			private function logWebhookRequestEntry( $endpoint ) {
				if ( ! $this->log ) {
					return;
				}
				$order_id = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
				$uri      = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
				$ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
				$this->log->info(
					'WC API webhook reached: ' . $endpoint . ' | order_id=' . $order_id . ' | REQUEST_URI=' . $uri . ' | REMOTE_ADDR=' . $ip,
					$this->context
				);
			}
			 
			private function decryptData($methodName = ''){
				if ( $this->log ) {
					$content_len = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
					$this->log->info( $methodName . ' - decryptData start | CONTENT_LENGTH=' . $content_len, $this->context );
				}

				$body = file_get_contents('php://input');
				$headers = function_exists( 'getallheaders' ) ? getallheaders() : array();

				parse_str($body, $parsedData);
				
				$encryptedData = isset($parsedData['encryptedData']) ? $parsedData['encryptedData'] : '';

				// v2 API sends the ciphertext base64-encoded; orders created through v1 still get the raw RSA block.
				$decodedData = base64_decode($encryptedData, true);
				if($decodedData !== false && $decodedData !== ''){
					$encryptedData = $decodedData;
				}

				if($this->log){
					$this->log->info($methodName .' - Trying to decrypt data. Headers:' . json_encode($headers), $this->context);
				}

				$decryptResponse = MigpaymentsDecrypt::decryptData($encryptedData, $this->publicKey);
				if($decryptResponse->error)
				{
					if($this->log)
						$this->log->error($methodName .' error. Failed to decrypt data: ' .$decryptResponse->error, $this->context);
					return wp_send_json_error($decryptResponse->error, 403);
				}
				
				return $decryptResponse->data;
				 
			}

		
			/**
			 * Load webhook order and make sure the signed payload belongs to it.
			 * Sends 406 and exits on failure.
			 */
			private function getWebhookOrder( $data, $methodName ) {
				$orderId = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
				$order   = $orderId ? wc_get_order( $orderId ) : false;

				if ( ! $order ) {
					if ( $this->log )
						$this->log->error( $methodName . ': Failed to get order #' . $orderId, $this->context );
					wp_send_json( 'Failed to get order.', 406 );
				}

				if ( ! is_object( $data ) ) {
					if ( $this->log )
						$this->log->error( $methodName . ': Invalid payload for order #' . $orderId, $this->context );
					wp_send_json( 'Invalid payload.', 406 );
				}

				$payloadOrderId = null;
				foreach ( array( 'order_number', 'provider_id', 'reference', 'order_id' ) as $field ) {
					if ( isset( $data->$field ) && $data->$field !== '' ) {
						$payloadOrderId = (string) $data->$field;
						break;
					}
				}

				if ( $payloadOrderId === null ) {
					if ( $this->log )
						$this->log->warning( $methodName . ': Payload has no order reference for order #' . $orderId, $this->context );
				} elseif ( $payloadOrderId !== (string) $orderId ) {
					if ( $this->log )
						$this->log->error( $methodName . ': Payload order ' . $payloadOrderId . ' does not match order #' . $orderId, $this->context );
					wp_send_json( 'Order mismatch.', 406 );
				}

				if ( $order->get_payment_method() !== $this->id ) {
					wp_send_json( 'Payment method changed.', 406 );
				}

				return $order;
			}

			public function paymentConfirmedWebhook(){
				$this->logWebhookRequestEntry( 'crypto-payment-confirmed' );

				$data = $this->decryptData('Payment Confirmed Webhook');
				$this->log->info( 'Confirmed Payment Data Received:'. json_encode($data) ,  $this->context);

				try{
					$order = $this->getWebhookOrder( $data, 'Confirmed Payment Webhook' );
					$status = $order->get_status();
					$paymentStatus = $order->get_meta('_migpayments_worder_crypto_payment_status', true);

					if( $order->has_status( array( 'completed', 'processing', 'refunded' ) ) ){
						wp_send_json('Order is already in '. $status .' status.', 406);
					}

					// Check if payment status is expired, if so make order pending again
					if($paymentStatus == 'Expired'){
						$order->update_status('pending', __('Order payment status reset from expired to pending.', MIGPAYMENTSWC));
						$order->update_meta_data('_migpayments_worder_crypto_payment_status', 'Pending');
						$order->save();
						
						// Send email notification for expired order reset
						$this->sendExpiredOrderResetNotification($order);
						return wp_send_json('success');
					}

					$order->update_status('completed', __('Order payment completed.', MIGPAYMENTSWC));
					$order->payment_complete();

					$order->update_meta_data('_migpayments_worder_crypto_payment_status', 'Completed');
					$order->save();
				} catch(\Exception $e){
					if($this->log)
					{
						$this->log->error('Failed to confirm payment: ' .  esc_html($e->getMessage()), $this->context);
					}
					wp_send_json('Failed to confirm payment.', 406);
				}
				wp_send_json('success');
			}
			
			private function sendExpiredOrderResetNotification($order) {
				try {
					$emailAddresses = [];
					
					// If specific notification emails are configured, use them
					if (!empty($this->expiredOrderNotificationEmails)) {
						// Parse comma-separated email addresses
						$emailAddresses = array_map('trim', explode(',', $this->expiredOrderNotificationEmails));
						$emailAddresses = array_filter($emailAddresses, function($email) {
							return filter_var($email, FILTER_VALIDATE_EMAIL);
						});
					}
					
					// If no valid emails found, use default admin email
					if (empty($emailAddresses)) {
						$adminEmail = get_option('admin_email');
						if ($adminEmail && filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
							$emailAddresses = [$adminEmail];
						} else {
							if ($this->log) {
								$this->log->error('No valid email addresses found for expired order notification', $this->context);
							}
							return;
						}
					}
					
					$orderId = $order->get_id();
					$orderTotal = $order->get_total();
					$orderCurrency = $order->get_currency();
					$customerEmail = $order->get_billing_email();
					$customerName = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
					
					
					$mailer = WC()->mailer();
					$emailHeading = 'Expired Order Reset to Pending - Action Required';
					$messageBody = '<h3>Order #' . $orderId . ' has been reset from expired to pending status.</h3>';
					$messageBody .= '<p><strong>Order Details:</strong></p>';
					$messageBody .= '<ul>';
					$messageBody .= '<li><strong>Order ID:</strong> ' . $orderId . '</li>';
					$messageBody .= '<li><strong>Customer:</strong> ' . $customerName . ' (' . $customerEmail . ')</li>';
					$messageBody .= '<li><strong>Order Total:</strong> ' . $orderTotal . ' ' . $orderCurrency . '</li>';
					$messageBody .= '<li><strong>Order Date:</strong> ' . $order->get_date_created()->format('Y-m-d H:i:s') . '</li>';
					$messageBody .= '</ul>';
					$messageBody .= '<p><strong>Action Required:</strong> This order was previously marked as expired but has now received a payment confirmation. The order has been reset to pending status and requires manual review.</p>';
					$messageBody .= '<p><strong>Admin URL:</strong> <a href="' . admin_url('post.php?post=' . $orderId . '&action=edit') . '">View Order in Admin</a></p>';
					
					$emailContent = $mailer->wrap_message($emailHeading, $messageBody);
					
					// Send email to all configured addresses
					foreach ($emailAddresses as $email) {
						$mailer->send($email, $emailHeading, $emailContent);
					}
					
					if ($this->log) {
						$this->log->info('Expired order reset notification sent to: ' . implode(', ', $emailAddresses) . ' for order #' . $orderId, $this->context);
					}
					
				} catch (\Exception $e) {
					if ($this->log) {
						$this->log->error('Failed to send expired order reset notification: ' . esc_html($e->getMessage()), $this->context);
					}
				}
			}

			public function partialPaymentWebhook(){
				$this->logWebhookRequestEntry( 'crypto-partial-payment' );

				$data = $this->decryptData('Partial Payment Webhook');
				$this->log->info( 'Partial Payment Data Received:'. json_encode($data) ,  $this->context);
				 
				try{
					$order = $this->getWebhookOrder( $data, 'Partial Payment Webhook' );
					$orderId = $order->get_id();

					$order->add_order_note('Partial crypto payment received with amount of '.$data->amount . ' ' . $data->crypto_currency. '.', true);
					$order->update_meta_data( '_migpayments_worder_crypto_payment_status', 'Partially paid');
					
					$partialPayments = 	$order->get_meta('_migpayments_worder_partial_payments', true);
					if(!$partialPayments){
						$partialPayments = [];
					}

					$payment =  [
						'amount' => $data->amount,
						'received_at' => current_time('d.m.Y H:i'),
						'currency_code' => $data->crypto_currency
					];

					$partialPayments[] = $payment;
					
					$order->update_meta_data('_migpayments_worder_partial_payments', $partialPayments);
					$order->save();

				} catch(\Exception $e){
					if($this->log)
						$this->log->error('Failed to store partial payment: ' .  esc_html($e->getMessage()), $this->context);
					wp_send_json('Failed to store partial payment notification.', 406);
				}
								
				// Get customer email from the order
				$toEmail = $order->get_billing_email();
				if($toEmail){
					try{

						$amount = $order->get_meta('_migpayments_worder_crypto_amount',true );
						$cryptoAddress = $order->get_meta('_migpayments_worder_crypto_address',true );
						$blockChain = $order->get_meta('_migpayments_worder_blockchain', true);

						$partialPayments = 	$order->get_meta('_migpayments_worder_partial_payments', true);
						$remainingAmount = $amount;
						if($partialPayments && is_array($partialPayments)){
							foreach($partialPayments as $obj){
								if(isset($obj['amount']) && $obj['amount']){
									$remainingAmount = bcsub($remainingAmount, $obj['amount'], 8 );
								}
								
							}
						}
						if($remainingAmount > 0){
							$mailer = WC()->mailer();

							$emailHeading = 'Partial Payment Received';
							$messageBody  = 'A partial crypto payment of <b>'. $data->amount .' '. $data->crypto_currency .'</b> was received for your order #'. $orderId .'.';
							$messageBody .= '<h3><b> Please send remaining payment amount to complete your order.</b></h3>';
							$messageBody .= '<div>Network: <b>'  .  $blockChain . '</b></div>';
							$messageBody .= '<div>Crypto Address: <b>'  .  $cryptoAddress . '</b></div>';
							$messageBody .= '<div>Remaining Payment Amount: <b>'  .  $remainingAmount . ' '. $data->crypto_currency . '</b></div>';
							$emailContent = $mailer->wrap_message( $emailHeading, $messageBody );
						
							$mailer->send( $toEmail, 'Insufficient Payment', $emailContent );
						}
						
					} catch(\Exception $e){
						if($this->log)
						$this->log->error('Failed to send email notification for partial payment to email: ' . $toEmail . ' - Order ID: '. $order->get_id() . ' - Error: '. esc_html($e->getMessage()), $this->context);

					}
					
				}
				
 				wp_send_json('success');
			}

			public function overpaidPaymentWebhook(){
				$this->logWebhookRequestEntry( 'crypto-overpaid-payment' );

				$data = $this->decryptData('Overpaid Payment Webhook');
				$this->log->info( 'Overpaid Payment Data Received:'. json_encode($data) ,  $this->context);

				try{

					$order = $this->getWebhookOrder( $data, 'Overpaid Payment Webhook' );

					$order->add_order_note('Overpaid crypto payment received with amount of '.$data->amount . ' ' . $data->crypto_currency. '.', true);
					$order->update_meta_data('_migpayments_worder_crypto_payment_status', 'Overpaid');
					$order->update_meta_data('_migpayments_worder_overpaid_payment_amount', $data->amount);
					$order->save();

				} catch(\Exception $e){
					if($this->log)
					{
						$this->log->error('Failed to receive overpaid notification: '.  esc_html($e->getMessage()), $this->context);
					}
					wp_send_json('Failed to store overpaid payment notification.', 406);
				}
				 
 				wp_send_json('success');
			}

			public function failedPaymentWebhook(){
				$this->logWebhookRequestEntry( 'crypto-payment-failed' );

				$data = $this->decryptData('Order Expired Webhook');
				$this->log->info( 'Expired Order Data Received:'. json_encode($data) ,  $this->context);
			 
				try{

					$order = $this->getWebhookOrder( $data, 'Failed Payment Webhook' );
					$status = $order->get_status();
					$paymentStatus = $order->get_meta('_migpayments_worder_crypto_payment_status', true );

					if($status !== 'pending' || $paymentStatus == 'Overpaid'){
						wp_send_json('Order is already in '. $status .' status.', 406);
					}



					$order->update_status('cancelled', __('Payment Not Received - Order expired', MIGPAYMENTSWC));

 					$order->update_meta_data('_migpayments_worder_crypto_payment_status', 'Expired');
					$order->save();

				} catch(\Exception $e){
					if($this->log)
					{
						$this->log->error('Failed to receive failed notification: '.  esc_html($e->getMessage()), $this->context);
					}
					wp_send_json('Failed to store failed payment notification.', 406);
				}
				 
 				wp_send_json('success');
			}
			
			
			private function migpaymentsSettings()
			{

				// Define user set variables
				$this->isSandbox = ((MIGPAYMENTSWC_AFFILIATE_KEY=='migpayments' && $this->get_option('is_sandbox')==='') || $this->get_option('is_sandbox') == 'yes' || $this->get_option('is_sandbox') == '1' || $this->get_option('is_sandbox') === true) ? true : false;
				$this->apiToken = ltrim(rtrim($this->get_option( 'api_token' )));
				$this->publicKey = ltrim(rtrim($this->get_option( 'public_key' )));
				$this->redirectLogoUrl =  $this->get_option( 'redirect_page_logo' ) && $this->get_option( 'redirect_page_logo' ) != '' ? $this->get_option( 'redirect_page_logo' ) : $this->redirectLogoUrl; 
				$this->redirectBackgroundUrl =  $this->get_option( 'redirect_page_background' ) && $this->get_option( 'redirect_page_background' ) != '' ? $this->get_option( 'redirect_page_background' ) : $this->redirectBackgroundUrl;
				$this->title = $this->get_option( 'title' );
				$this->description = $this->get_option( 'description' );
				$this->cryptoAddressLabelTxt = $this->get_option( 'crypto_address_label_txt' ) && $this->get_option( 'crypto_address_label_txt' ) != '' ? $this->get_option( 'crypto_address_label_txt' ) : $this->cryptoAddressLabelTxt;
				$this->cryptoAmountLabelTxt = $this->get_option( 'crypto_amount_label_txt' ) && $this->get_option( 'crypto_amount_label_txt' ) != '' ? $this->get_option( 'crypto_amount_label_txt' ) : $this->cryptoAmountLabelTxt;
				$this->paymentDataErrorTxt = $this->get_option( 'payment_data_error_txt' ) && $this->get_option( 'payment_data_error_txt' ) != '' ? $this->get_option( 'payment_data_error_txt' ) : $this->paymentDataErrorTxt;
				$this->redirectBackgroundColor =  $this->get_option( 'redirect_page_background_color' ) && $this->get_option( 'redirect_page_background_color' ) != '' ? $this->get_option( 'redirect_page_background_color' ) : $this->redirectBackgroundUrl;
				$this->paymentRedirectUrl =  $this->get_option( 'payment_success_redirect_url' ) && $this->get_option( 'payment_success_redirect_url' ) != '' ? $this->get_option( 'payment_success_redirect_url' ) : $this->paymentRedirectUrl;
				$this->expiredOrderNotificationEmails = $this->get_option( 'expired_order_notification_emails' );
				
				return true;
			}

			 
			//default WC method
			public function init_form_fields()
			{
				$this->form_fields = array(
					'is_sandbox'		=> array(
						'title'   	  	=> __( 'Sandbox Mode', MIGPAYMENTSWC ),
						'type'    	  	=> 'checkbox',
						'default'	  	=> (MIGPAYMENTSWC_AFFILIATE_KEY=='migpayments'?'yes':'no'),
						'label'   	  	=> sprintf(__( "Check this option to enable Sandbox environment", MIGPAYMENTSWC ), $this->url3),
					),

					'api_token' 	=> array(
						'title'       	=> __( 'Migpayments API Key', MIGPAYMENTSWC ),
						'type'        	=> 'text',
						'default'     	=> null,
						'description' 	=> __( '', MIGPAYMENTSWC )
					),
					'public_key' 	=> array(
						'title'       	=> __( 'Migpayments Public Key', MIGPAYMENTSWC ),
						'type'        	=> 'textarea',
						'default'     	=> null,
						'description' 	=> __( '', MIGPAYMENTSWC )
					),
			  
					'available_currencies' => array(
						'title'       	=> __( 'Available Crypto Currencies', MIGPAYMENTSWC ),
						'type' => 'multiselect',
						'label'      => __( 'Available Currencies', MIGPAYMENTSWC),
						'desc_tip'      => __( 'Check currency to make it visibile on checkout page. All currencies are visible by deafult.', MIGPAYMENTSWC ),
						'required'  => false,
						'default' => $this->cryptoCurrencies,
						'class'             => 'wc-enhanced-select',
						'css'               => 'width: 400px;',
						'options' => $this->cryptoCurrencies,
						'custom_attributes' => array(
							'data-placeholder' => __( 'Select crypto currencies', MIGPAYMENTSWC ),
						  ),
					),
					'title'			=> array(
						'title'       	=> __( 'Title', MIGPAYMENTSWC ),
						'type'        	=> 'text',
						'default'     	=> __( 'Migpayments', MIGPAYMENTSWC ),
						'desc_tip' 	=> __( 'Payment method title that the customer will see on your checkout', MIGPAYMENTSWC )
					),
					'description' 	=> array(
						'title'       	=> __( 'Description', MIGPAYMENTSWC ),
						'type'        	=> 'textarea',
						'default'     	=> __( 'Secure, anonymous payment with virtual currency.', MIGPAYMENTSWC),
						'desc_tip' 	=> __( 'Payment method description that the customer will see on your checkout', MIGPAYMENTSWC )
					),
					'crypto_address_label_txt'			=> array(
						'title'       	=> __( 'Crypto Address Label', MIGPAYMENTSWC ),
						'type'        	=> 'text',
						'default'     	=> __( 'Send transaction to this address:', MIGPAYMENTSWC ),
						'desc_tip' 	=> __( 'Crypto address label text placed on payment instructions page.', MIGPAYMENTSWC )
					),
					'crypto_amount_label_txt'			=> array(
						'title'       	=> __( 'Crypto Amount Label', MIGPAYMENTSWC ),
						'type'        	=> 'text',
						'default'     	=> __( 'Send this exact amount: ', MIGPAYMENTSWC ),
						'desc_tip' 	=> __( 'Crypto amount label text placed on payment instructions page.', MIGPAYMENTSWC )
					),
					'payment_data_error_txt' 	=> array(
						'title'       	=> __( 'Payment Error Message', MIGPAYMENTSWC ),
						'type'        	=> 'textarea',
						'default'     	=> __( 'Failed to get crypto payment data.', MIGPAYMENTSWC),
						'desc_tip' 	=> __( 'Payment instructions error text.', MIGPAYMENTSWC )
					),
					'payment_success_redirect_url' 	=> array(
						'title'       	=> __( 'Payment Confirmation Redirect URL', MIGPAYMENTSWC ),
						'type'        	=> 'text',
						'default'     	=> null,
						'desc_tip' 	=> __( 'Redirect URL aftersuccessfull payment ( leave empty to use default )', MIGPAYMENTSWC )
					),
					'redirect_page_logo' 	=> array(
						'title'       	=> __( 'Logo URL', MIGPAYMENTSWC ),
						'type'        	=> 'text',
						'default'     	=> null,
						'desc_tip' 	=> __( 'Minimum Image Width: 120px', MIGPAYMENTSWC )
					),
					'redirect_page_background' 	=> array(
						'title'       	=> __( 'Background URL', MIGPAYMENTSWC ),
						'type'        	=> 'text',
						'default'     	=> null,
						'desc_tip' 	=> __( 'Minimum Image Width: 1400px', MIGPAYMENTSWC )
						
					),
					'redirect_page_background_color' 	=> array(
						'title'       	=> __( 'Background Color', MIGPAYMENTSWC ),
						'type'        	=> 'text',
						'default'     	=> null,
						'desc_tip' 	=> __( 'If Background URL is set it will override this setting.', MIGPAYMENTSWC ),
						'description' 	=> __( 'Color in hex/rgb/rgba format.', MIGPAYMENTSWC )
						
					),
					'expired_order_notification_emails' 	=> array(
						'title'       	=> __( 'Expired Order Notification Emails', MIGPAYMENTSWC ),
						'type'        	=> 'text',
						'default'     	=> null,
						'desc_tip' 	=> __( 'Comma separated email addresses to notify when expired orders are reset to pending. Leave empty to use default admin email.', MIGPAYMENTSWC ),
						'description' 	=> __( 'Example: admin@example.com, manager@example.com. If left empty, the default WordPress admin email will be used.', MIGPAYMENTSWC )
						
					),
				 
				);

				return true;
			}

			//default WC method
			public function payment_fields() {
			 
				if($this->description)
				{
					echo '<div id="wc-migpayments-payment-method-description">'. $this->description .'</div>';
				}

			}

			//default WC method
			public function process_payment( $orderId )
			{
   
				$order = wc_get_order($orderId);

				$orderId = $order->get_id();
				$userID =  $order->get_user_id();
					
				$redirectUrl = $this->get_return_url($order);

				if($this->paymentRedirectUrl && $this->paymentRedirectUrl != ' '){
					$redirectUrl = $this->paymentRedirectUrl . '?order_id='. $orderId . '&key='. $order->get_order_key();
				}

				$orderpage = $order->get_checkout_order_received_url()."&prvw=1";

				if (!$order->get_meta('_migpayments_worder_orderid', true ))
				{
 	
					$order->update_meta_data('_migpayments_worder_crypto_payment_status', 'Pending');
					$order->update_meta_data('_migpayments_worder_orderid', 	    $orderId );
					$order->update_meta_data('_migpayments_worder_userid', 	    $userID );
					$order->update_meta_data('_migpayments_worder_createtime',   gmdate("c") );
					$order->update_meta_data('_migpayments_worder_orderpage',     $orderpage );
					$order->update_meta_data('_migpayments_worder_created',      gmdate("d M Y, H:i") );
				}
			 
				// Empty cart
				WC()->cart->empty_cart();
				// $order->set_payment_method($this->id);
				$order->update_meta_data('_return_url', $redirectUrl );
				$order->save();

				return array(
					'result' => 'success',
					'redirect' => add_query_arg(
						array(
							'orderId'     => $orderId,
							'key'         => $order->get_order_key(),
							'success_url' => rawurlencode( $this->get_return_url( $order ) ),
						),
						site_url( 'migpayments-payment-instructions' )
					)
				);
			 
			}
		
			
			
		}
		// end class WcMigpaymentsGateway
 	}
}