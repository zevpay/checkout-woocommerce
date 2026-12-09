<?php

defined('ABSPATH') || exit;

/**
 * WooCommerce payment gateway for ZevPay Checkout.
 *
 * Supports two checkout modes:
 * - Inline: opens the ZevPay modal on the order-pay page.
 * - Standard: redirects the customer to the ZevPay hosted checkout page.
 */
class ZevPay_Checkout_Gateway extends WC_Payment_Gateway {

	/**
	 * API public key.
	 *
	 * @var string
	 */
	public $public_key;

	/**
	 * API secret key.
	 *
	 * @var string
	 */
	protected $secret_key;

	/**
	 * Webhook signing secret.
	 *
	 * @var string
	 */
	protected $webhook_secret;

	/**
	 * Checkout mode: 'inline' or 'standard'.
	 *
	 * @var string
	 */
	public $checkout_mode;

	/**
	 * Allowed payment methods.
	 *
	 * @var array
	 */
	public $payment_methods;

	/**
	 * Whether to pass order details in standard mode.
	 *
	 * @var bool
	 */
	protected $pass_order_details;

	/**
	 * Whether logging is enabled.
	 *
	 * @var bool
	 */
	protected $logging_enabled;

	/**
	 * Logger instance.
	 *
	 * @var WC_Logger
	 */
	protected $logger;

	/**
	 * ZevPay API client instance.
	 *
	 * @var ZevPay_Checkout_API_Client|null
	 */
	protected $zevpay_client;

	/**
	 * Supported webhook completion events.
	 *
	 * @var string[]
	 */
	protected $webhook_completion_events = array(
		'charge.success',
		'payment.virtual_payid.completed',
		'payment.checkout_payid.completed',
		'payment.virtual_account.completed',
		'payment.checkout_virtual_account.completed',
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'zevpay_checkout';
		$this->method_title       = __( 'ZevPay Checkout', 'zevpay-checkout-for-woocommerce' );
		$this->method_description = __( 'Accept bank transfer, PayID, card, PalmPay, mobile money and crypto payments with ZevPay Checkout.', 'zevpay-checkout-for-woocommerce' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->icon               = ZEVPAY_CHECKOUT_URL . '/assets/images/zevpay-icon.png';

		$this->init_form_fields();
		$this->init_settings();

		$this->title              = $this->get_option( 'title' );
		$this->description        = $this->get_option( 'description' );
		$this->enabled            = $this->get_option( 'enabled' );
		$this->public_key         = trim( $this->get_option( 'public_key' ) );
		$this->secret_key         = trim( $this->get_option( 'secret_key' ) );
		$this->webhook_secret     = trim( $this->get_option( 'webhook_secret' ) );
		$this->checkout_mode      = $this->get_option( 'checkout_mode', 'inline' );
		$this->payment_methods    = $this->get_option( 'payment_methods', array() );
		$this->pass_order_details = 'yes' === $this->get_option( 'pass_order_details', 'yes' );
		$this->logging_enabled    = 'yes' === $this->get_option( 'enable_logging', 'no' );
		$this->logger             = wc_get_logger();

		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'payment_scripts' ) );
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );
		add_action( 'woocommerce_api_zevpay_checkout_inline_callback', array( $this, 'handle_checkout_callback' ) );
		add_action( 'woocommerce_api_zevpay_checkout_webhook', array( $this, 'handle_webhook' ) );
		add_action( 'woocommerce_api_zevpay_checkout_standard_callback', array( $this, 'handle_standard_callback' ) );

		// Hide WooCommerce default order summary on pay-for-order page for our gateway.
		add_action( 'wp', array( $this, 'hide_default_order_summary' ) );
	}

	/**
	 * Render admin options page.
	 */
	public function admin_options() {
		$webhook_url = WC()->api_request_url( 'zevpay_checkout_webhook' );
		?>
		<h2>
			<?php echo esc_html( $this->get_method_title() ); ?>
			<?php
			if ( function_exists( 'wc_back_link' ) ) {
				wc_back_link( __( 'Return to payments', 'zevpay-checkout-for-woocommerce' ), admin_url( 'admin.php?page=wc-settings&tab=checkout' ) );
			}
			?>
		</h2>

		<p style="margin-top:0;">
			<a href="https://zevpay.africa" target="_blank"
				rel="noopener noreferrer"><?php esc_html_e( 'ZevPay', 'zevpay-checkout-for-woocommerce' ); ?></a>
			<span style="margin: 0 8px;">|</span>
			<a href="https://docs.zevpaycheckout.com" target="_blank"
				rel="noopener noreferrer"><?php esc_html_e( 'API Docs', 'zevpay-checkout-for-woocommerce' ); ?></a>
			<span style="margin: 0 8px;">|</span>
			<a href="https://dashboard.zevpaycheckout.com" target="_blank"
				rel="noopener noreferrer"><?php esc_html_e( 'Dashboard', 'zevpay-checkout-for-woocommerce' ); ?></a>
		</p>

		<?php if ( $this->method_description ) : ?>
			<p><?php echo wp_kses_post( $this->method_description ); ?></p>
		<?php endif; ?>

		<div class="notice notice-info" style="margin: 15px 0;">
			<p>
				<strong><?php esc_html_e( 'Webhook configuration', 'zevpay-checkout-for-woocommerce' ); ?></strong><br />
				<?php esc_html_e( 'Copy the URL below into your ZevPay Dashboard so payment notifications are delivered. Your endpoint must return HTTP 200 when the payload is accepted.', 'zevpay-checkout-for-woocommerce' ); ?>
			</p>
			<code style="display: inline-block; padding: 6px 10px; background: #fff; border: 1px solid #ccd0d4; border-radius: 3px;">
				<?php echo esc_html( $webhook_url ); ?>
			</code>
		</div>

		<table class="form-table">
			<?php $this->generate_settings_html(); ?>
		</table>
		<?php
	}

	/**
	 * Gateway settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'              => array(
				'title'       => __( 'Enable/Disable', 'zevpay-checkout-for-woocommerce' ),
				'label'       => __( 'Enable ZevPay Checkout', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'checkbox',
				'description' => __( 'Enable ZevPay Checkout as a payment option.', 'zevpay-checkout-for-woocommerce' ),
				'default'     => 'no',
			),
			'title'                => array(
				'title'       => __( 'Title', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Controls the payment method title seen during checkout.', 'zevpay-checkout-for-woocommerce' ),
				'default'     => __( 'ZevPay Checkout', 'zevpay-checkout-for-woocommerce' ),
			),
			'description'          => array(
				'title'       => __( 'Description', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Payment method description shown on checkout forms.', 'zevpay-checkout-for-woocommerce' ),
				'default'     => __( 'Pay securely using ZevPay Checkout.', 'zevpay-checkout-for-woocommerce' ),
			),
			'public_key'           => array(
				'title'       => __( 'Public API Key', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Your ZevPay public key (pk_live_* or pk_test_*).', 'zevpay-checkout-for-woocommerce' ),
				'default'     => '',
			),
			'secret_key'           => array(
				'title'       => __( 'Secret API Key', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Your ZevPay secret key (sk_live_* or sk_test_*).', 'zevpay-checkout-for-woocommerce' ),
				'default'     => '',
			),
			'webhook_secret'       => array(
				'title'       => __( 'Webhook Secret', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Your webhook signing secret from the ZevPay Dashboard. Used to verify incoming webhook events.', 'zevpay-checkout-for-woocommerce' ),
				'default'     => '',
			),
			'checkout_mode'        => array(
				'title'       => __( 'Checkout Mode', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Inline opens a payment modal on your site. Standard redirects the customer to the ZevPay hosted checkout page.', 'zevpay-checkout-for-woocommerce' ),
				'default'     => 'inline',
				'options'     => array(
					'inline'   => __( 'Inline Modal', 'zevpay-checkout-for-woocommerce' ),
					'standard' => __( 'Standard (Redirect)', 'zevpay-checkout-for-woocommerce' ),
				),
			),
			'payment_methods'      => array(
				'title'       => __( 'Payment Methods', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'multiselect',
				'description' => __( 'Select which payment methods to offer. Leave empty to use your ZevPay Dashboard settings.', 'zevpay-checkout-for-woocommerce' ),
				'default'     => array(),
				'class'       => 'wc-enhanced-select',
				'css'         => 'width: 400px;',
				'options'     => array(
					'bank_transfer' => __( 'Bank Transfer', 'zevpay-checkout-for-woocommerce' ),
					'payid'         => __( 'PayID', 'zevpay-checkout-for-woocommerce' ),
					'card'          => __( 'Card', 'zevpay-checkout-for-woocommerce' ),
					'palmpay'       => __( 'PalmPay', 'zevpay-checkout-for-woocommerce' ),
					'mobile_money'  => __( 'Mobile Money', 'zevpay-checkout-for-woocommerce' ),
					'crypto'        => __( 'Crypto (stablecoins)', 'zevpay-checkout-for-woocommerce' ),
				),
			),
			'crypto_assets'        => array(
				'title'       => __( 'Crypto Assets', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Optional. Comma-separated assets to offer when crypto is available, e.g. USDT:TRON, USDC. Leave empty to offer every asset your API key accepts.', 'zevpay-checkout-for-woocommerce' ),
				'default'     => '',
				'placeholder' => 'USDT:TRON, USDC',
			),
			'autocomplete_orders'  => array(
				'title'       => __( 'Auto-complete Orders', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Mark paid orders Completed instead of Processing. Use it for digital products, services or anything with nothing to ship. WooCommerce already completes orders that only contain virtual, downloadable products.', 'zevpay-checkout-for-woocommerce' ),
				'default'     => 'no',
				'options'     => array(
					'no'      => __( 'Off (paid orders stay Processing)', 'zevpay-checkout-for-woocommerce' ),
					'virtual' => __( 'Orders where every item is virtual', 'zevpay-checkout-for-woocommerce' ),
					'all'     => __( 'All paid orders', 'zevpay-checkout-for-woocommerce' ),
				),
			),
			'pass_order_details'   => array(
				'title'       => __( 'Pass Order Details', 'zevpay-checkout-for-woocommerce' ),
				'label'       => __( 'Send order details to ZevPay hosted checkout (Standard mode)', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'checkbox',
				'description' => __( 'When using Standard mode, forward line items, customer name, and metadata to the hosted checkout page.', 'zevpay-checkout-for-woocommerce' ),
				'default'     => 'yes',
			),
			'enable_logging'       => array(
				'title'       => __( 'Logging', 'zevpay-checkout-for-woocommerce' ),
				'label'       => __( 'Enable debug logging', 'zevpay-checkout-for-woocommerce' ),
				'type'        => 'checkbox',
				'description' => __( 'Logs ZevPay Checkout events to WooCommerce > Status > Logs.', 'zevpay-checkout-for-woocommerce' ),
				'default'     => 'no',
			),
		);
	}

	/**
	 * Display additional information on the checkout page.
	 */
	public function payment_fields() {
		if ( $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}
	}

	/**
	 * Show admin warnings.
	 *
	 * Scoped narrowly (Guideline 11: don't hijack the dashboard):
	 * only for users who can manage WooCommerce, and only on
	 * WooCommerce screens where the misconfiguration is actionable.
	 */
	public function admin_notices() {
		if ( 'yes' !== $this->enabled ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'woocommerce' ) ) {
			return;
		}

		if ( ! $this->public_key || ! $this->secret_key ) {
			printf(
				'<div class="error"><p>%s</p></div>',
				esc_html__( 'ZevPay Checkout: Enter your public and secret keys to start accepting payments.', 'zevpay-checkout-for-woocommerce' )
			);
		}

		$currency = get_woocommerce_currency();

		if ( ! self::is_supported_currency( $currency ) ) {
			printf(
				'<div class="error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: store currency code, 2: list of supported currency codes. */
						__( 'ZevPay Checkout does not support your store currency (%1$s). Supported currencies: %2$s.', 'zevpay-checkout-for-woocommerce' ),
						$currency,
						implode( ', ', array_keys( self::supported_currencies() ) )
					)
				)
			);
		} elseif ( 'NGN' !== $currency ) {
			printf(
				'<div class="notice notice-info"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: store currency code. */
						__( 'ZevPay Checkout: %s payments are collected by mobile money or crypto. Make sure the matching method is enabled on your ZevPay account.', 'zevpay-checkout-for-woocommerce' ),
						$currency
					)
				)
			);
		}
	}

	/**
	 * Currencies a checkout can be priced in, with their ISO 4217 minor-unit
	 * exponent. Amounts are sent to ZevPay in minor units, so XOF/XAF/UGX/RWF
	 * (no minor unit) are sent as whole units, never multiplied by 100.
	 *
	 * @return array<string,int>
	 */
	public static function supported_currencies() {
		return array(
			'NGN' => 2,
			'USD' => 2,
			'KES' => 2,
			'GHS' => 2,
			'TZS' => 2,
			'ZMW' => 2,
			'MWK' => 2,
			'MZN' => 2,
			'CDF' => 2,
			'XOF' => 0,
			'XAF' => 0,
			'UGX' => 0,
			'RWF' => 0,
		);
	}

	/**
	 * Whether ZevPay can price a checkout in this currency.
	 *
	 * @param string $currency ISO currency code.
	 * @return bool
	 */
	public static function is_supported_currency( $currency ) {
		return array_key_exists( strtoupper( (string) $currency ), self::supported_currencies() );
	}

	/**
	 * Convert a major-unit amount (e.g. an order total) to minor units.
	 *
	 * @param float|string $amount   Amount in major units.
	 * @param string       $currency ISO currency code.
	 * @return int
	 */
	public static function to_minor( $amount, $currency ) {
		$currencies = self::supported_currencies();
		$code       = strtoupper( (string) $currency );
		$decimals   = isset( $currencies[ $code ] ) ? $currencies[ $code ] : 2;

		return (int) round( (float) $amount * pow( 10, $decimals ) );
	}

	/**
	 * Crypto assets the merchant narrowed the checkout to, if any.
	 *
	 * @return string[]
	 */
	protected function crypto_assets() {
		$raw    = (string) $this->get_option( 'crypto_assets', '' );
		$assets = array();

		foreach ( explode( ',', $raw ) as $asset ) {
			$asset = strtoupper( trim( $asset ) );
			if ( '' !== $asset && preg_match( '/^[A-Z0-9]{2,12}(:[A-Z0-9_-]{2,24})?$/', $asset ) ) {
				$assets[] = $asset;
			}
		}

		return array_values( array_unique( $assets ) );
	}

	/**
	 * Payment methods for the inline SDK, or null to let the merchant's
	 * ZevPay settings decide.
	 *
	 * The SDK names bank transfer "bank" and can only narrow to bank, PayID,
	 * card and crypto. A selection including anything else (PalmPay, mobile
	 * money) is not narrowed, so those methods are never hidden by mistake.
	 *
	 * @return string[]|null
	 */
	protected function inline_payment_methods() {
		$selected = is_array( $this->payment_methods ) ? array_values( $this->payment_methods ) : array();

		if ( empty( $selected ) ) {
			return null;
		}

		$map    = array(
			'bank_transfer' => 'bank',
			'payid'         => 'payid',
			'card'          => 'card',
			'crypto'        => 'crypto',
		);
		$mapped = array();

		foreach ( $selected as $method ) {
			if ( ! isset( $map[ $method ] ) ) {
				return null;
			}
			$mapped[] = $map[ $method ];
		}

		return $mapped;
	}

	/**
	 * Check if gateway can be used.
	 *
	 * @return bool
	 */
	public function is_available() {
		$currency    = get_woocommerce_currency();
		$currency_ok = self::is_supported_currency( $currency );
		$keys_ok     = ! empty( $this->public_key ) && ! empty( $this->secret_key );
		$enabled     = 'yes' === $this->enabled;

		$is_available = $enabled && $currency_ok && $keys_ok;

		if ( ! $is_available ) {
			$reasons = array();
			if ( ! $enabled ) {
				$reasons[] = 'gateway disabled';
			}
			if ( ! $currency_ok ) {
				$reasons[] = sprintf( 'unsupported currency (%s)', $currency );
			}
			if ( ! $keys_ok ) {
				$reasons[] = 'missing keys';
			}
			$this->log( 'Gateway unavailable: ' . implode( ', ', $reasons ) );
		}

		return $is_available;
	}

	/**
	 * Process the payment.
	 *
	 * Inline mode: redirect to pay-for-order page where the modal opens.
	 * Standard mode: initialize a session via SDK and redirect to ZevPay hosted page.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		$this->log( sprintf( 'process_payment called for order %d. checkout_mode=%s', $order_id, $this->checkout_mode ) );

		if ( 'standard' === $this->checkout_mode ) {
			return $this->process_standard_payment( $order );
		}

		return $this->process_inline_payment( $order );
	}

	/**
	 * Inline mode: redirect to pay-for-order page.
	 *
	 * @param WC_Order $order Order instance.
	 * @return array
	 */
	protected function process_inline_payment( WC_Order $order ) {
		$this->ensure_order_reference( $order );
		$order->save();

		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_payment_url( true ),
		);
	}

	/**
	 * Standard mode: initialize session via PHP SDK and redirect.
	 *
	 * @param WC_Order $order Order instance.
	 * @return array
	 */
	protected function process_standard_payment( WC_Order $order ) {
		$this->log( sprintf( 'process_standard_payment: order %d', $order->get_id() ) );

		$reference = $this->ensure_order_reference( $order );
		$order->save();

		$callback_url = WC()->api_request_url( 'zevpay_checkout_standard_callback' );

		$currency     = $order->get_currency();
		$amount_minor = self::to_minor( $order->get_total(), $currency );

		$params = array(
			'amount'       => $amount_minor,
			'email'        => $order->get_billing_email(),
			'currency'     => $currency,
			'reference'    => $reference,
			'callback_url' => add_query_arg(
				array(
					'order_id'  => $order->get_id(),
					'order_key' => $order->get_order_key(),
				),
				$callback_url
			),
		);

		if ( ! empty( $this->payment_methods ) ) {
			$params['payment_methods'] = array_values( $this->payment_methods );
		}

		$crypto_assets = $this->crypto_assets();
		if ( ! empty( $crypto_assets ) ) {
			$params['crypto_assets'] = $crypto_assets;
		}

		if ( $this->pass_order_details ) {
			$params['customer_name'] = $order->get_formatted_billing_full_name();
			$params['metadata']      = array(
				'order_id'  => $order->get_id(),
				'order_key' => $order->get_order_key(),
				'source'    => 'woocommerce',
			);

			// Extract order line items for detailed checkout layout
			$line_items = array();
			foreach ( $order->get_items() as $item ) {
				$product    = $item->get_product();
				$line_items[] = array(
					'name'        => $item->get_name(),
					'description' => $product ? wp_strip_all_tags( $product->get_short_description() ) : '',
					'quantity'    => $item->get_quantity(),
					'amount'      => self::to_minor( $item->get_total() / max( $item->get_quantity(), 1 ), $currency ), // unit price in minor units
				);
			}
			if ( ! empty( $line_items ) ) {
				$params['line_items'] = $line_items;
			}
		}

		try {
			$client  = $this->get_zevpay_client();
			$session = $client->initialize_session( $params );

			$this->log( 'Standard session initialized: ' . wp_json_encode( $session ) );

			$checkout_url = isset( $session['checkout_url'] ) ? $session['checkout_url'] : '';
			$session_id   = isset( $session['session_id'] ) ? $session['session_id'] : '';

			if ( ! $checkout_url ) {
				wc_add_notice( __( 'Unable to initialize checkout session. Please try again.', 'zevpay-checkout-for-woocommerce' ), 'error' );
				return array( 'result' => 'fail' );
			}

			$order->update_meta_data( '_zevpay_checkout_session_id', sanitize_text_field( $session_id ) );
			$order->save();

			return array(
				'result'   => 'success',
				'redirect' => $checkout_url,
			);
		} catch ( \Exception $e ) {
			$this->log( 'Standard session initialization failed: ' . $e->getMessage() );
			wc_add_notice( __( 'Payment initialization failed. Please try again.', 'zevpay-checkout-for-woocommerce' ), 'error' );
			return array( 'result' => 'fail' );
		}
	}

	/**
	 * Enqueue scripts on the pay-for-order page.
	 */
	public function payment_scripts() {
		if ( ! $this->public_key || 'yes' !== $this->enabled ) {
			return;
		}

		// Only enqueue for inline mode.
		if ( 'inline' !== $this->checkout_mode ) {
			return;
		}

		if ( is_checkout_pay_page() ) {
			$this->enqueue_order_pay_scripts();
		}
	}

	/**
	 * Enqueue scripts for pay-for-order page (inline mode).
	 */
	protected function enqueue_order_pay_scripts() {
		$order_id = absint( get_query_var( 'order-pay' ) );

		if ( ! $order_id ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order || $order->get_payment_method() !== $this->id ) {
			return;
		}

		// Only the order's owner (who holds the order key from the
		// order-pay link) gets the verification nonce and payment params.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order key is the credential here.
		$order_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';

		if ( ! $order_key || ! hash_equals( $order->get_order_key(), $order_key ) ) {
			return;
		}

		$reference  = $this->ensure_order_reference( $order );
		$order->save();

		$amount_minor = self::to_minor( $order->get_total(), $order->get_currency() );

		$metadata = array(
			'order_id'  => $order->get_id(),
			'order_key' => $order->get_order_key(),
			'source'    => 'woocommerce',
			'reference' => $reference,
		);

		$params = array(
			'publicKey'      => $this->public_key,
			'amount'         => $amount_minor,
			'currency'       => $order->get_currency(),
			'reference'      => $reference,
			'email'          => $order->get_billing_email(),
			'firstName'      => $order->get_billing_first_name(),
			'lastName'       => $order->get_billing_last_name(),
			'orderId'        => $order->get_id(),
			'nonce'          => wp_create_nonce( 'zevpay_checkout_verify_' . $order->get_id() ),
			'metadata'       => wp_json_encode( $metadata ),
			'logoUrl'        => ZEVPAY_CHECKOUT_URL . '/assets/images/zevpay-icon.png',
			'ajaxUrl'        => WC()->api_request_url( 'zevpay_checkout_inline_callback' ),
			'orderUrl'       => $this->get_return_url( $order ),
			'cancelUrl'      => $order->get_cancel_order_url(),
			'payButtonText'  => __( 'Pay with ZevPay', 'zevpay-checkout-for-woocommerce' ),
			'paymentMethods' => $this->inline_payment_methods(),
			'cryptoAssets'   => $this->crypto_assets(),
			'amountText'     => wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ),
		);

		wp_enqueue_script( 'jquery' );
		wp_enqueue_script(
			'zevpay-checkout',
			ZEVPAY_CHECKOUT_URL . '/assets/js/zevpay-checkout.js',
			array( 'jquery' ),
			ZEVPAY_CHECKOUT_VERSION,
			true
		);
		wp_localize_script( 'zevpay-checkout', 'zevpay_checkout_params', $params );
	}

	/**
	 * Output the payment button on the order pay page (inline mode).
	 *
	 * @param int $order_id Order ID.
	 */
	public function receipt_page( $order_id ) {
		$order = wc_get_order( $order_id );

		// Standard mode: redirect to ZevPay hosted checkout instead of showing the pay button.
		if ( 'standard' === $this->checkout_mode ) {
			try {
				$result = $this->process_standard_payment( $order );
				if ( 'success' === $result['result'] && ! empty( $result['redirect'] ) ) {
					wp_redirect( $result['redirect'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Intentional redirect to the external ZevPay hosted checkout page.
					exit;
				}
			} catch ( \Exception $e ) {
				$this->log( 'Receipt page standard redirect failed: ' . $e->getMessage() );
			}
			// If redirect failed, show a message.
			echo '<p>' . esc_html__( 'Unable to redirect to payment page. Please try placing your order again.', 'zevpay-checkout-for-woocommerce' ) . '</p>';
			echo '<p><a href="' . esc_url( wc_get_checkout_url() ) . '">' . esc_html__( 'Return to checkout', 'zevpay-checkout-for-woocommerce' ) . '</a></p>';
			return;
		}

		wp_enqueue_style(
			'zevpay-checkout-style',
			ZEVPAY_CHECKOUT_URL . '/assets/css/zevpay-checkout.css',
			array(),
			ZEVPAY_CHECKOUT_VERSION
		);

		?>
		<div class="zevpay-checkout-container">
			<div class="zevpay-order-summary">
				<h3><?php esc_html_e( 'Order Summary', 'zevpay-checkout-for-woocommerce' ); ?></h3>
				<div class="zevpay-order-details">
					<div class="zevpay-order-item">
						<span class="zevpay-order-item-label"><?php esc_html_e( 'Order Number', 'zevpay-checkout-for-woocommerce' ); ?></span>
						<span class="zevpay-order-item-value">#<?php echo esc_html( $order->get_order_number() ); ?></span>
					</div>
					<div class="zevpay-order-item">
						<span class="zevpay-order-item-label"><?php esc_html_e( 'Date', 'zevpay-checkout-for-woocommerce' ); ?></span>
						<span class="zevpay-order-item-value"><?php echo esc_html( wc_format_datetime( $order->get_date_created() ) ); ?></span>
					</div>
					<div class="zevpay-order-item">
						<span class="zevpay-order-item-label"><?php esc_html_e( 'Total', 'zevpay-checkout-for-woocommerce' ); ?></span>
						<span class="zevpay-order-item-value zevpay-amount"><?php echo wp_kses_post( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ); ?></span>
					</div>
					<div class="zevpay-order-item">
						<span class="zevpay-order-item-label"><?php esc_html_e( 'Payment Method', 'zevpay-checkout-for-woocommerce' ); ?></span>
						<span class="zevpay-order-item-value"><?php esc_html_e( 'ZevPay Checkout', 'zevpay-checkout-for-woocommerce' ); ?></span>
					</div>
				</div>
			</div>

			<div class="zevpay-payment-instructions">
				<img src="<?php echo esc_url( ZEVPAY_CHECKOUT_URL . '/assets/images/zevpay-icon.png' ); ?>" alt="ZevPay" />
				<p><?php esc_html_e( 'Click the button below to complete your payment with ZevPay Checkout.', 'zevpay-checkout-for-woocommerce' ); ?></p>
			</div>

			<div class="zevpay-action-buttons">
				<button class="zevpay-pay-button" id="zevpay-checkout-button">
					<span class="zevpay-loading"></span>
					<?php esc_html_e( 'Pay with ZevPay', 'zevpay-checkout-for-woocommerce' ); ?>
				</button>
				<a class="zevpay-cancel-button" href="<?php echo esc_url( $order->get_cancel_order_url() ); ?>">
					<?php esc_html_e( 'Cancel order & restore cart', 'zevpay-checkout-for-woocommerce' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * Handle AJAX verification from inline checkout.
	 */
	public function handle_checkout_callback() {
		$payload = file_get_contents( 'php://input' );
		$data    = json_decode( $payload, true );

		if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $data ) ) {
			$data = wp_unslash( $_REQUEST );
		}

		$order_id = isset( $data['order_id'] ) ? absint( $data['order_id'] ) : 0;
		$nonce    = isset( $data['nonce'] ) ? sanitize_text_field( $data['nonce'] ) : '';

		if ( ! $order_id || ! wp_verify_nonce( $nonce, 'zevpay_checkout_verify_' . $order_id ) ) {
			$this->log( 'Inline callback rejected: invalid nonce.' );
			wp_send_json_error( array( 'message' => __( 'Invalid verification request.', 'zevpay-checkout-for-woocommerce' ) ), 400 );
		}

		$order = wc_get_order( $order_id );

		if ( ! $order || $order->get_payment_method() !== $this->id ) {
			$this->log( 'Inline callback rejected: order mismatch.' );
			wp_send_json_error( array( 'message' => __( 'Unable to verify this payment.', 'zevpay-checkout-for-woocommerce' ) ), 404 );
		}

		// Already paid (e.g. the webhook got there first): nothing to verify.
		if ( in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			wp_send_json_success( array( 'redirect' => $this->get_return_url( $order ) ) );
		}

		// Verify by the reference THIS order was given, never by a session id
		// or reference from the browser: a client-supplied id could point at a
		// session paid for a different order.
		$order_reference = $order->get_meta( '_zevpay_checkout_reference' );

		if ( ! $order_reference ) {
			$this->log( sprintf( 'Inline callback rejected: order %d has no ZevPay reference.', $order_id ) );
			wp_send_json_error( array( 'message' => __( 'Unable to verify this payment.', 'zevpay-checkout-for-woocommerce' ) ), 400 );
		}

		try {
			$client   = $this->get_zevpay_client();
			$response = $client->verify_session( $order_reference );

			$this->log( 'Inline verification response: ' . wp_json_encode( $response ) );

			$session_data = $response;
			$status       = isset( $session_data['status'] ) ? $session_data['status'] : '';

			if ( 'completed' !== $status ) {
				$this->log( sprintf( 'Inline verification: session not completed. status=%s', $status ) );
				wp_send_json_error( array( 'message' => __( 'Payment not completed. Please try again.', 'zevpay-checkout-for-woocommerce' ) ), 402 );
			}

			$finalize = $this->finalize_order_payment( $order, $session_data );

			if ( is_wp_error( $finalize ) ) {
				$this->log( 'Order finalization error: ' . $finalize->get_error_message() );

				if ( 'zevpay_reference_mismatch' === $finalize->get_error_code() ) {
					wp_send_json_error( array( 'message' => __( 'Unable to verify this payment.', 'zevpay-checkout-for-woocommerce' ) ), 409 );
				}

				wp_send_json_error( array( 'message' => __( 'Payment verified but the order could not be updated. Contact support.', 'zevpay-checkout-for-woocommerce' ) ), 500 );
			}

			$this->log( sprintf( 'Payment verified for order %d via inline callback.', $order_id ) );

			wp_send_json_success( array( 'redirect' => $this->get_return_url( $order ) ) );
		} catch ( \Exception $e ) {
			$this->log( 'Inline verification error: ' . $e->getMessage() );
			wp_send_json_error( array( 'message' => __( 'We could not verify the payment. Please try again.', 'zevpay-checkout-for-woocommerce' ) ), 502 );
		}
	}

	/**
	 * Handle standard checkout callback (customer returning from hosted page).
	 */
	public function handle_standard_callback() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Redirect from external payment provider; nonce not applicable.
		$order_id  = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$order_key = isset( $_GET['order_key'] ) ? sanitize_text_field( wp_unslash( $_GET['order_key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $order_id || ! $order_key ) {
			$this->log( 'Standard callback: missing order_id or order_key.' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order || $order->get_order_key() !== $order_key ) {
			$this->log( 'Standard callback: order key mismatch.' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// If order is already processed, redirect to thank you page.
		if ( in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			wp_safe_redirect( $this->get_return_url( $order ) );
			exit;
		}

		$session_id = $order->get_meta( '_zevpay_checkout_session_id' );

		if ( $session_id ) {
			try {
				$client   = $this->get_zevpay_client();
				$response = $client->verify_session( $session_id );

				$this->log( 'Standard callback verification: ' . wp_json_encode( $response ) );

				$session_data = $response;
				$status       = isset( $session_data['status'] ) ? $session_data['status'] : '';

				if ( 'completed' === $status ) {
					$this->finalize_order_payment( $order, $session_data );
					$this->log( sprintf( 'Payment verified for order %d via standard callback.', $order_id ) );
				} else {
					$this->log( sprintf( 'Standard callback: session not completed. status=%s', $status ) );
					$order->add_order_note(
						/* translators: %s: session status. */
						sprintf( __( 'ZevPay standard checkout returned with status: %s. Awaiting webhook confirmation.', 'zevpay-checkout-for-woocommerce' ), $status )
					);
					$order->save();
				}
			} catch ( \Exception $e ) {
				$this->log( 'Standard callback verification failed: ' . $e->getMessage() );
			}
		}

		wp_safe_redirect( $this->get_return_url( $order ) );
		exit;
	}

	/**
	 * Handle incoming webhook requests.
	 */
	public function handle_webhook() {
		$payload   = file_get_contents( 'php://input' );
		$signature = isset( $_SERVER['HTTP_X_ZEVPAY_SIGNATURE'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_ZEVPAY_SIGNATURE'] ) )
			: '';

		if ( ! $this->webhook_secret ) {
			$this->log( 'Webhook rejected: no webhook secret configured.' );
			http_response_code( 401 );
			exit;
		}

		// Verify the HMAC signature before trusting the payload.
		try {
			$event = ZevPay_Checkout_API_Client::construct_webhook_event( $payload, $signature, $this->webhook_secret );
		} catch ( \Exception $e ) {
			$this->log( 'Webhook rejected: ' . $e->getMessage() );
			http_response_code( 401 );
			exit;
		}

		$this->log( 'Webhook event received: ' . wp_json_encode( $event ) );

		$event_type = isset( $event['event'] ) ? sanitize_text_field( $event['event'] ) : '';

		if ( ! in_array( $event_type, $this->webhook_completion_events, true ) ) {
			$this->log( sprintf( 'Webhook: ignoring event "%s".', $event_type ) );
			http_response_code( 200 );
			echo 'Ignored event';
			exit;
		}

		$transaction = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
		$metadata    = $this->parse_metadata( isset( $transaction['metadata'] ) ? $transaction['metadata'] : array() );

		$order_id = isset( $metadata['order_id'] ) ? absint( $metadata['order_id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;

		if ( ! $order || $order->get_payment_method() !== $this->id ) {
			$this->log( sprintf( 'Webhook: order %d not found or payment method mismatch.', $order_id ) );
			http_response_code( 200 );
			echo 'Order not found';
			exit;
		}

		// Confirm with the ZevPay API, by the session or reference stored on
		// THIS order (inline orders only have the reference).
		$lookup = $order->get_meta( '_zevpay_checkout_session_id' );

		if ( ! $lookup ) {
			$lookup = $order->get_meta( '_zevpay_checkout_reference' );
		}

		if ( $lookup ) {
			try {
				$client   = $this->get_zevpay_client();
				$response = $client->verify_session( $lookup );

				$session_data = $response;
				$status       = isset( $session_data['status'] ) ? $session_data['status'] : '';

				if ( 'completed' !== $status ) {
					$this->log( sprintf( 'Webhook: session verification returned status=%s for order %d.', $status, $order_id ) );
					http_response_code( 200 );
					echo 'Session not completed';
					exit;
				}

				$transaction = $session_data;
			} catch ( \Exception $e ) {
				$this->log( 'Webhook: session verification failed: ' . $e->getMessage() );
				// Fall back to the webhook payload.
			}
		}

		$finalize = $this->finalize_order_payment( $order, $transaction );

		if ( is_wp_error( $finalize ) ) {
			$this->log( 'Webhook: order update failed: ' . $finalize->get_error_message() );

			// A payment for another order never becomes valid: don't ask for retries.
			if ( 'zevpay_reference_mismatch' === $finalize->get_error_code() ) {
				http_response_code( 200 );
				echo 'Payment does not belong to this order';
				exit;
			}

			http_response_code( 500 );
			echo 'Order update failed';
			exit;
		}

		$this->log( sprintf( 'Payment verified for order %d via webhook.', $order->get_id() ) );

		http_response_code( 200 );
		echo 'OK';
		exit;
	}

	/**
	 * Ensure the order has a unique reference stored.
	 *
	 * @param WC_Order $order Order instance.
	 * @return string
	 */
	protected function ensure_order_reference( WC_Order $order ) {
		$reference = $order->get_meta( '_zevpay_checkout_reference' );

		if ( $reference ) {
			return $reference;
		}

		$merchant_id = '';
		if ( ! empty( $this->public_key ) ) {
			$merchant_id = substr( md5( $this->public_key ), 0, 8 );
		} else {
			$site_url    = function_exists( 'home_url' ) ? home_url() : 'default';
			$merchant_id = substr( md5( $site_url ), 0, 8 );
		}

		$microtime_int = (int) ( microtime( true ) * 10000 );
		$unique_id     = str_replace( '.', '', uniqid( '', true ) );
		$random_string = strtolower( wp_generate_password( 10, false, false ) );

		$reference = sprintf( '%s_%d_%d_%s_%s', $merchant_id, $order->get_id(), $microtime_int, $unique_id, $random_string );

		$order->update_meta_data( '_zevpay_checkout_reference', $reference );

		return $reference;
	}

	/**
	 * Move a just-paid order from Processing to Completed when the merchant
	 * turned auto-complete on. Runs only after a verified payment, so an
	 * on-hold or mismatched order is never completed.
	 *
	 * @param WC_Order $order Order instance.
	 */
	protected function maybe_autocomplete_order( WC_Order $order ) {
		$mode = $this->get_option( 'autocomplete_orders', 'no' );
		if ( 'no' === $mode || 'processing' !== $order->get_status() ) {
			return;
		}

		if ( 'virtual' === $mode ) {
			foreach ( $order->get_items() as $item ) {
				$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
				if ( ! $product || ! $product->is_virtual() ) {
					return;
				}
			}
		}

		$order->update_status( 'completed', __( 'Order auto-completed after ZevPay payment.', 'zevpay-checkout-for-woocommerce' ) );
	}

	/**
	 * Finalize the WooCommerce order after a successful payment.
	 *
	 * @param WC_Order $order       Order instance.
	 * @param array    $transaction Transaction or session data.
	 * @return true|WP_Error
	 */
	protected function finalize_order_payment( WC_Order $order, $transaction ) {
		// Idempotent — skip if already processed.
		if ( in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			return true;
		}

		$reference = isset( $transaction['reference'] ) ? sanitize_text_field( $transaction['reference'] ) : '';

		// The payment must belong to THIS order: its merchant_reference is
		// the unique reference this order was given at checkout. Without
		// this, one paid session could be replayed onto other orders.
		$order_reference   = (string) $order->get_meta( '_zevpay_checkout_reference' );
		$payment_reference = isset( $transaction['merchant_reference'] ) ? (string) $transaction['merchant_reference'] : '';

		if ( '' === $order_reference || '' === $payment_reference || ! hash_equals( $order_reference, $payment_reference ) ) {
			$this->log( sprintf( 'Reference mismatch for order %d. payment=%s expected=%s', $order->get_id(), $payment_reference, $order_reference ) );
			return new WP_Error( 'zevpay_reference_mismatch', __( 'Payment does not belong to this order.', 'zevpay-checkout-for-woocommerce' ) );
		}

		$metadata = $this->parse_metadata( isset( $transaction['metadata'] ) ? $transaction['metadata'] : array() );

		if ( isset( $metadata['order_id'] ) && absint( $metadata['order_id'] ) !== $order->get_id() ) {
			$this->log( sprintf( 'Order id mismatch for order %d. metadata.order_id=%s', $order->get_id(), $metadata['order_id'] ) );
			return new WP_Error( 'zevpay_reference_mismatch', __( 'Payment does not belong to this order.', 'zevpay-checkout-for-woocommerce' ) );
		}

		// ZevPay reports amounts in kobo. No amount means we can't confirm
		// what was paid, so refuse rather than assume the order total.
		if ( ! isset( $transaction['amount'] ) || ! is_numeric( $transaction['amount'] ) ) {
			$this->log( sprintf( 'No amount returned for order %d; not marking paid.', $order->get_id() ) );
			return new WP_Error( 'zevpay_amount_missing', __( 'Payment amount could not be confirmed.', 'zevpay-checkout-for-woocommerce' ) );
		}

		$paid_amount  = (int) $transaction['amount'];
		$order_amount = self::to_minor( $order->get_total(), $order->get_currency() );

		$paid_currency = isset( $transaction['currency'] ) ? strtoupper( (string) $transaction['currency'] ) : '';

		if ( '' !== $paid_currency && $paid_currency !== $order->get_currency() ) {
			$order->update_status( 'on-hold', __( 'ZevPay payment currency differs from the order currency.', 'zevpay-checkout-for-woocommerce' ) );
			$order->save();
			return new WP_Error( 'zevpay_currency_mismatch', __( 'Payment currency mismatch.', 'zevpay-checkout-for-woocommerce' ) );
		}

		$order->set_transaction_id( $reference );

		if ( $paid_amount < $order_amount ) {
			$this->log( sprintf( 'Amount mismatch for order %d. paid=%d expected=%d', $order->get_id(), $paid_amount, $order_amount ) );
			$order->update_status( 'on-hold', __( 'ZevPay payment completed with a lower amount than expected.', 'zevpay-checkout-for-woocommerce' ) );
			$order->save();
			return new WP_Error( 'zevpay_amount_mismatch', __( 'Payment amount mismatch.', 'zevpay-checkout-for-woocommerce' ) );
		}

		if ( ! self::is_supported_currency( $order->get_currency() ) ) {
			$order->update_status( 'on-hold', __( 'ZevPay payment currency differs from the order currency.', 'zevpay-checkout-for-woocommerce' ) );
			$order->save();
			return new WP_Error( 'zevpay_currency_mismatch', __( 'Payment currency mismatch.', 'zevpay-checkout-for-woocommerce' ) );
		}

		if ( ! empty( $transaction['session_id'] ) && ! $order->get_meta( '_zevpay_checkout_session_id' ) ) {
			$order->update_meta_data( '_zevpay_checkout_session_id', sanitize_text_field( $transaction['session_id'] ) );
		}

		$order->update_meta_data( '_zevpay_checkout_transaction', wp_json_encode( $transaction ) );
		/* translators: %s: ZevPay transaction reference. */
		$order->add_order_note( sprintf( __( 'ZevPay Checkout payment completed. Reference: %s', 'zevpay-checkout-for-woocommerce' ), $reference ) );
		$order->payment_complete( $reference );
		$this->maybe_autocomplete_order( $order );

		if ( function_exists( 'WC' ) && isset( WC()->cart ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return true;
	}

	/**
	 * Get or create a ZevPay API client instance.
	 *
	 * @return ZevPay_Checkout_API_Client
	 * @throws \Exception If secret key is missing.
	 */
	protected function get_zevpay_client() {
		if ( null === $this->zevpay_client ) {
			if ( empty( $this->secret_key ) ) {
				throw new \Exception( esc_html__( 'Missing ZevPay secret key.', 'zevpay-checkout-for-woocommerce' ) );
			}

			$this->zevpay_client = new ZevPay_Checkout_API_Client( $this->secret_key );
		}

		return $this->zevpay_client;
	}

	/**
	 * Parse metadata field.
	 *
	 * @param mixed $metadata Raw metadata.
	 * @return array
	 */
	protected function parse_metadata( $metadata ) {
		if ( is_array( $metadata ) ) {
			return $metadata;
		}

		if ( is_string( $metadata ) ) {
			$decoded = json_decode( $metadata, true );
			if ( json_last_error() === JSON_ERROR_NONE && is_array( $decoded ) ) {
				return $decoded;
			}
		}

		return array();
	}

	/**
	 * Log data when enabled.
	 *
	 * @param string $message Log message.
	 */
	protected function log( $message ) {
		if ( ! $this->logging_enabled ) {
			return;
		}

		$this->logger->info( $message, array( 'source' => $this->id ) );
	}

	/**
	 * Hide WooCommerce default order summary on pay-for-order page for our gateway.
	 */
	public function hide_default_order_summary() {
		if ( ! is_checkout_pay_page() ) {
			return;
		}

		$order_id = absint( get_query_var( 'order-pay' ) );
		if ( ! $order_id ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_payment_method() !== $this->id ) {
			return;
		}

		remove_action( 'woocommerce_pay_order_before_payment', 'woocommerce_order_details_table', 10 );
		remove_action( 'woocommerce_pay_order_before_payment', 'woocommerce_order_details_table', 20 );
	}
}
