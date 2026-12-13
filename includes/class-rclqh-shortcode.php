<?php
/**
 * Shortcode class.
 *
 * @package Quote_Harbor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles frontend shortcode rendering.
 */
class RCLQH_Shortcode {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_shortcode( 'quick_quote_form', array( $this, 'render_quote_form_shortcode' ) );
		add_shortcode( 'quote_harbor', array( $this, 'render_quote_form_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
	}

	/**
	 * Register frontend assets.
	 *
	 * @return void
	 */
	public function register_assets() {
		wp_register_style(
			'rclqh-frontend-css',
			RCLQH_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			RCLQH_PLUGIN_VERSION
		);

		wp_register_script(
			'rclqh-frontend-js',
			RCLQH_PLUGIN_URL . 'assets/js/frontend.js',
			array( 'jquery' ),
			RCLQH_PLUGIN_VERSION,
			true
		);
	}

	/**
	 * Render shortcode output.
	 *
	 * @return string
	 */
	public function render_quote_form_shortcode() {
		$settings = $this->get_settings();
		$custom_fields = $this->get_custom_fields_config();

		wp_enqueue_style( 'rclqh-frontend-css' );
		wp_enqueue_script( 'rclqh-frontend-js' );
		$custom_form_css = isset( $settings['custom_form_css'] ) ? (string) $settings['custom_form_css'] : '';
		if ( '' !== trim( $custom_form_css ) ) {
			wp_add_inline_style( 'rclqh-frontend-css', $custom_form_css );
		}
		wp_add_inline_script(
			'rclqh-frontend-js',
			'window.rclqhFrontendData = ' . wp_json_encode(
			array(
				'ajax_url'   => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'rclqh_frontend_nonce' ),
				'successMsg' => __( 'Quote request submitted successfully.', 'quote-harbor' ),
				'errorMsg'   => __( 'There was an error submitting your quote request.', 'quote-harbor' ),
			), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';',
			'before'
		);

		ob_start();
		?>
		<div class="rclqh-frontend-wrap">
			<form id="rclqh-frontend-form" class="rclqh-frontend-form" method="post">
				<div class="rclqh-field-row">
					<label for="rclqh-front-client-name"><?php echo esc_html__( 'Client Name', 'quote-harbor' ); ?> *</label>
					<input type="text" id="rclqh-front-client-name" name="client_name" required />
				</div>

				<div class="rclqh-field-row">
					<label for="rclqh-front-client-email"><?php echo esc_html__( 'Client Email', 'quote-harbor' ); ?> *</label>
					<input type="email" id="rclqh-front-client-email" name="client_email" required />
				</div>

				<div class="rclqh-field-row">
					<label for="rclqh-front-project-type"><?php echo esc_html__( 'Project Type', 'quote-harbor' ); ?> *</label>
					<select id="rclqh-front-project-type" name="project_type" required>
						<option value=""><?php echo esc_html__( 'Select project type', 'quote-harbor' ); ?></option>
						<?php foreach ( $this->get_project_types() as $project_type ) : ?>
							<option value="<?php echo esc_attr( $project_type ); ?>"><?php echo esc_html( $project_type ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>

				<?php foreach ( $custom_fields as $field ) : ?>
					<div class="rclqh-field-row">
						<label for="rclqh-front-custom-<?php echo esc_attr( $field['key'] ); ?>">
							<?php echo esc_html( $field['label'] ); ?>
							<?php if ( ! empty( $field['required'] ) ) : ?>*<?php endif; ?>
						</label>
						<?php if ( 'textarea' === $field['type'] ) : ?>
							<textarea id="rclqh-front-custom-<?php echo esc_attr( $field['key'] ); ?>" name="custom_field[<?php echo esc_attr( $field['key'] ); ?>]" rows="3" <?php echo ! empty( $field['required'] ) ? 'required' : ''; ?>></textarea>
						<?php elseif ( 'select' === $field['type'] ) : ?>
							<select id="rclqh-front-custom-<?php echo esc_attr( $field['key'] ); ?>" name="custom_field[<?php echo esc_attr( $field['key'] ); ?>]" <?php echo ! empty( $field['required'] ) ? 'required' : ''; ?>>
								<option value=""><?php echo esc_html__( 'Select an option', 'quote-harbor' ); ?></option>
								<?php foreach ( $field['options'] as $option ) : ?>
									<option value="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $option ); ?></option>
								<?php endforeach; ?>
							</select>
						<?php else : ?>
							<input type="<?php echo esc_attr( $field['type'] ); ?>" id="rclqh-front-custom-<?php echo esc_attr( $field['key'] ); ?>" name="custom_field[<?php echo esc_attr( $field['key'] ); ?>]" <?php echo ! empty( $field['required'] ) ? 'required' : ''; ?> />
						<?php endif; ?>
					</div>
				<?php endforeach; ?>

				<div class="rclqh-field-row">
					<label><?php echo esc_html__( 'Line Items', 'quote-harbor' ); ?> *</label>
					<div id="rclqh-front-line-items" class="rclqh-line-items">
						<div class="rclqh-line-item-row">
							<input type="text" name="line_description[]" placeholder="<?php echo esc_attr__( 'Description', 'quote-harbor' ); ?>" required />
							<input type="number" name="line_price[]" step="0.01" min="0" placeholder="<?php echo esc_attr__( 'Price', 'quote-harbor' ); ?>" required />
							<button type="button" class="rclqh-remove-line-item"><?php echo esc_html__( 'Remove', 'quote-harbor' ); ?></button>
						</div>
					</div>
					<button type="button" class="rclqh-add-line-item"><?php echo esc_html__( 'Add Line Item', 'quote-harbor' ); ?></button>
				</div>

				<div class="rclqh-field-row rclqh-percent-row">
					<div>
						<label for="rclqh-front-tax"><?php echo esc_html__( 'Tax %', 'quote-harbor' ); ?></label>
						<input type="number" id="rclqh-front-tax" name="tax_percent" min="0" max="100" step="0.01" value="<?php echo esc_attr( (string) $settings['default_tax_percent'] ); ?>" />
					</div>
					<div>
						<label for="rclqh-front-discount"><?php echo esc_html__( 'Discount %', 'quote-harbor' ); ?></label>
						<input type="number" id="rclqh-front-discount" name="discount_percent" min="0" max="100" step="0.01" value="<?php echo esc_attr( (string) $settings['default_discount_percent'] ); ?>" />
					</div>
				</div>

				<div class="rclqh-field-row">
					<label for="rclqh-front-notes"><?php echo esc_html__( 'Notes', 'quote-harbor' ); ?></label>
					<textarea id="rclqh-front-notes" name="notes" rows="4"></textarea>
				</div>

				<div class="rclqh-totals-box">
					<p><strong><?php echo esc_html__( 'Subtotal:', 'quote-harbor' ); ?></strong> <span id="rclqh-front-subtotal">0.00</span></p>
					<p><strong><?php echo esc_html__( 'Tax Amount:', 'quote-harbor' ); ?></strong> <span id="rclqh-front-tax-amount">0.00</span></p>
					<p><strong><?php echo esc_html__( 'Discount Amount:', 'quote-harbor' ); ?></strong> <span id="rclqh-front-discount-amount">0.00</span></p>
					<p><strong><?php echo esc_html__( 'Final Total:', 'quote-harbor' ); ?></strong> <span id="rclqh-front-final-total">0.00</span></p>
				</div>

				<div class="rclqh-field-row">
					<button type="submit" class="rclqh-submit"><?php echo esc_html__( 'Submit Quote Request', 'quote-harbor' ); ?></button>
				</div>
				<div class="rclqh-form-message" id="rclqh-front-message" aria-live="polite"></div>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Get settings.
	 *
	 * @return array<string,string>
	 */
	private function get_settings() {
		$defaults = array(
			'default_tax_percent'      => '0',
			'default_discount_percent' => '0',
		);

		$settings = get_option( RCLQH_OPTION_SETTINGS, array() );
		return wp_parse_args( $settings, $defaults );
	}

	/**
	 * Get project type options.
	 *
	 * @return array<int,string>
	 */
	private function get_project_types() {
		return array(
			'Website Design',
			'Ecommerce',
			'SEO',
			'Content Marketing',
			'Consulting',
			'Maintenance',
			'Custom',
		);
	}

	/**
	 * Get custom field configuration from form builder.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function get_custom_fields_config() {
		$fields = get_option( RCLQH_OPTION_CUSTOM_FIELDS, array() );
		if ( empty( $fields ) || ! is_array( $fields ) ) {
			return array();
		}

		$supported_types = array( 'text', 'email', 'tel', 'textarea', 'select' );
		$sanitized       = array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$key   = isset( $field['key'] ) ? sanitize_key( $field['key'] ) : '';
			$label = isset( $field['label'] ) ? sanitize_text_field( $field['label'] ) : '';
			$type  = isset( $field['type'] ) ? sanitize_key( $field['type'] ) : 'text';

			if ( '' === $key || '' === $label || ! in_array( $type, $supported_types, true ) ) {
				continue;
			}

			$options = array();
			if ( 'select' === $type && isset( $field['options'] ) && is_array( $field['options'] ) ) {
				foreach ( $field['options'] as $option ) {
					$option = sanitize_text_field( $option );
					if ( '' !== $option ) {
						$options[] = $option;
					}
				}
			}

			$sanitized[] = array(
				'key'      => $key,
				'label'    => $label,
				'type'     => $type,
				'required' => ! empty( $field['required'] ),
				'options'  => $options,
			);
		}

		return $sanitized;
	}
}
