<?php
/**
 * Segmentflow admin settings registration.
 *
 * Registers settings fields using the WordPress Settings API.
 *
 * @package Segmentflow_Connect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Segmentflow_Admin_Settings
 *
 * Handles WordPress Settings API registration for the Segmentflow plugin.
 * Settings are saved via wp_options using the standard WordPress settings mechanism.
 */
class Segmentflow_Admin_Settings {

	/**
	 * Register settings with WordPress.
	 *
	 * Called during admin_init to register all settings fields.
	 */
	public static function register(): void {
		// Settings section.
		add_settings_section(
			'segmentflow_settings_section',
			__( 'General Settings', 'segmentflow-connect' ),
			[ __CLASS__, 'render_section_description' ],
			'segmentflow-settings'
		);

		// Debug mode.
		register_setting(
			'segmentflow-settings',
			'segmentflow_debug_mode',
			[
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			]
		);

		add_settings_field(
			'segmentflow_debug_mode',
			__( 'Debug Mode', 'segmentflow-connect' ),
			[ __CLASS__, 'render_checkbox_field' ],
			'segmentflow-settings',
			'segmentflow_settings_section',
			[
				'id'          => 'segmentflow_debug_mode',
				'description' => __( 'Enable debug logging for the Segmentflow SDK.', 'segmentflow-connect' ),
			]
		);

		// Consent required.
		register_setting(
			'segmentflow-settings',
			'segmentflow_consent_required',
			[
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			]
		);

		add_settings_field(
			'segmentflow_consent_required',
			__( 'Require Consent', 'segmentflow-connect' ),
			[ __CLASS__, 'render_checkbox_field' ],
			'segmentflow-settings',
			'segmentflow_settings_section',
			[
				'id'          => 'segmentflow_consent_required',
				'description' => __( 'Require user consent before tracking. Enable this for GDPR cookie consent.', 'segmentflow-connect' ),
			]
		);

		// API host override.
		register_setting(
			'segmentflow-settings',
			'segmentflow_api_host',
			[
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
				'default'           => 'https://api.segmentflow.ai',
			]
		);

		add_settings_field(
			'segmentflow_api_host',
			__( 'API Host', 'segmentflow-connect' ),
			[ __CLASS__, 'render_text_field' ],
			'segmentflow-settings',
			'segmentflow_settings_section',
			[
				'id'          => 'segmentflow_api_host',
				'description' => __( 'Override the Segmentflow API host URL. Leave default unless instructed.', 'segmentflow-connect' ),
			]
		);

		// Dashboard host override.
		register_setting(
			'segmentflow-settings',
			'segmentflow_app_host',
			[
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
				'default'           => 'https://dashboard.segmentflow.ai',
			]
		);

		add_settings_field(
			'segmentflow_app_host',
			__( 'Dashboard Host', 'segmentflow-connect' ),
			[ __CLASS__, 'render_text_field' ],
			'segmentflow-settings',
			'segmentflow_settings_section',
			[
				'id'          => 'segmentflow_app_host',
				'description' => __( 'Override the Segmentflow dashboard URL. Leave default unless instructed.', 'segmentflow-connect' ),
			]
		);
	}

	/**
	 * Register WooCommerce settings with WordPress.
	 *
	 * Called during admin_init. Registers the WooCommerce-specific settings
	 * under a separate settings group so they can be saved independently
	 * from the general settings tab.
	 */
	public static function register_woocommerce(): void {
		// WooCommerce settings section.
		add_settings_section(
			'segmentflow_wc_settings_section',
			__( 'WooCommerce Integration', 'segmentflow-connect' ),
			[ __CLASS__, 'render_wc_section_description' ],
			'segmentflow-woocommerce'
		);

		add_action( 'add_option_segmentflow_wc_sms_opt_out', [ __CLASS__, 'sms_setting_saved' ], 10, 2 );
		add_action( 'update_option_segmentflow_wc_sms_opt_out', [ __CLASS__, 'sms_setting_saved' ], 10, 2 );
		register_setting(
			'segmentflow-woocommerce',
			'segmentflow_wc_sms_opt_out',
			[
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			]
		);

		add_settings_field(
			'segmentflow_wc_sms_opt_out',
			__( 'Marketing SMS at checkout', 'segmentflow-connect' ),
			[ __CLASS__, 'render_checkbox_field' ],
			'segmentflow-woocommerce',
			'segmentflow_wc_settings_section',
			[
				'id'          => 'segmentflow_wc_sms_opt_out',
				'description' => __( 'Show “No marketing texts, please” at checkout. We record the start date automatically. This never subscribes buyers.', 'segmentflow-connect' ),
			]
		);

		// WooCommerce enabled toggle.
		register_setting(
			'segmentflow-woocommerce',
			'segmentflow_wc_enabled',
			[
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			]
		);

		add_settings_field(
			'segmentflow_wc_enabled',
			__( 'Enable WooCommerce Integration', 'segmentflow-connect' ),
			[ __CLASS__, 'render_checkbox_field' ],
			'segmentflow-woocommerce',
			'segmentflow_wc_settings_section',
			[
				'id'          => 'segmentflow_wc_enabled',
				'description' => __( 'Enable WooCommerce tracking enrichment, cart events, checkout identity stitching, and product page data.', 'segmentflow-connect' ),
			]
		);
	}

	/**
	 * Render the WooCommerce section description.
	 */
	public static function render_wc_section_description(): void {
		echo '<p>' . esc_html__( 'Control how Segmentflow integrates with your WooCommerce store.', 'segmentflow-connect' ) . '</p>';
	}

	/**
	 * Render the section description.
	 */
	public static function render_section_description(): void {
		echo '<p>' . esc_html__( 'Configure your Segmentflow integration settings.', 'segmentflow-connect' ) . '</p>';
	}

	/**
	 * A fresh activation starts a new period. Saving unchanged settings fires neither action.
	 *
	 * @param mixed $previous Option name on creation, previous value on update.
	 * @param mixed $enabled  Sanitized new value.
	 */
	public static function sms_setting_saved( $previous, $enabled ): void {
		if ( $enabled ) {
			update_option( 'segmentflow_wc_sms_since', gmdate( 'Y-m-d' ), false );
		} else {
			delete_option( 'segmentflow_wc_sms_since' );
		}
	}

	/**
	 * Render a checkbox field.
	 *
	 * @param array{id: string, description: string} $args Field arguments.
	 */
	public static function render_checkbox_field( array $args ): void {
		$value = get_option( $args['id'], false );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( $args['id'] ); ?>" value="1" <?php checked( $value ); ?> />
			<?php echo esc_html( $args['description'] ); ?>
		</label>
		<?php
		if ( 'segmentflow_wc_sms_opt_out' === $args['id'] && $value ) {
			$since = get_option( 'segmentflow_wc_sms_since' );
			if ( $since ) {
				/* translators: %s: date the store enabled its checkout opt-out. */
				echo '<p class="description">' . esc_html( sprintf( __( 'Enabled since %s', 'segmentflow-connect' ), $since ) ) . '</p>';
			}
		}
	}

	/**
	 * Render a text input field.
	 *
	 * @param array{id: string, description: string} $args Field arguments.
	 */
	public static function render_text_field( array $args ): void {
		$value = get_option( $args['id'], '' );
		?>
		<input type="text" name="<?php echo esc_attr( $args['id'] ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
		<p class="description"><?php echo esc_html( $args['description'] ); ?></p>
		<?php
	}
}
