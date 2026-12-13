<?php
// Quote records are stored in the plugin-owned quotes table.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
/**
 * AJAX handler class.
 *
 * @package Quote_Harbor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles frontend AJAX requests.
 */
class RCLQH_Ajax {
	private static $instance = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		self::$instance = $this;
		add_action( 'wp_ajax_rclqh_submit_quote', array( $this, 'handle_frontend_quote_submission' ) );
		add_action( 'wp_ajax_nopriv_rclqh_submit_quote', array( $this, 'handle_frontend_quote_submission' ) );
		add_action( 'template_redirect', array( $this, 'maybe_render_public_invoice' ) );
        add_filter( 'rclfh_submission_redirect', array( $this, 'form_harbor_redirect' ), 10, 4 );
	}

	public static function instance() {
		return self::$instance;
	}

	/**
	 * Handle frontend quote submission.
	 *
	 * @return void
	 */
	public function handle_frontend_quote_submission() {
		check_ajax_referer( 'rclqh_frontend_nonce', 'nonce' );

        $ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
        $rate_key = 'rclqh_request_' . hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) );
        $attempts = (int) get_transient( $rate_key );
        if ( $attempts >= 5 ) {
            wp_send_json_error( array( 'message' => __( 'Please wait before sending another quote request.', 'quote-harbor' ) ), 429 );
        }
        set_transient( $rate_key, $attempts + 1, MINUTE_IN_SECONDS );

		$client_name      = isset( $_POST['client_name'] ) ? sanitize_text_field( wp_unslash( $_POST['client_name'] ) ) : '';
		$client_email     = isset( $_POST['client_email'] ) ? sanitize_email( wp_unslash( $_POST['client_email'] ) ) : '';
		$project_type     = isset( $_POST['project_type'] ) ? sanitize_text_field( wp_unslash( $_POST['project_type'] ) ) : '';
		$tax_percent      = isset( $_POST['tax_percent'] ) ? $this->sanitize_percentage( sanitize_text_field( wp_unslash( $_POST['tax_percent'] ) ) ) : 0;
		$discount_percent = isset( $_POST['discount_percent'] ) ? $this->sanitize_percentage( sanitize_text_field( wp_unslash( $_POST['discount_percent'] ) ) ) : 0;
		$notes            = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';
		// Values in this structured form field are validated individually below.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_custom       = isset( $_POST['custom_field'] ) && is_array( $_POST['custom_field'] ) ? wp_unslash( $_POST['custom_field'] ) : array();

		// Values in this structured form field are validated individually below.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$line_descriptions = isset( $_POST['line_description'] ) ? (array) wp_unslash( $_POST['line_description'] ) : array();
		// Values in this structured form field are validated individually below.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$line_prices       = isset( $_POST['line_price'] ) ? (array) wp_unslash( $_POST['line_price'] ) : array();

		if ( empty( $client_name ) || empty( $client_email ) || empty( $project_type ) || ! is_email( $client_email ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Please complete all required fields with valid values.', 'quote-harbor' ),
				),
				400
			);
		}

		$line_items = array();
		$subtotal   = 0.0;

		foreach ( $line_descriptions as $index => $description ) {
			$clean_description = sanitize_text_field( $description );
			$price             = isset( $line_prices[ $index ] ) ? ( is_numeric( $line_prices[ $index ] ) ? (float) $line_prices[ $index ] : 0 ) : 0;
			$price             = max( 0, round( $price, 2 ) );

			if ( '' === $clean_description ) {
				continue;
			}

			$line_items[] = array(
				'description' => $clean_description,
				'price'       => $price,
			);
			$subtotal    += $price;
		}

		if ( empty( $line_items ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Please add at least one valid line item.', 'quote-harbor' ),
				),
				400
			);
		}

		$custom_fields = $this->sanitize_custom_fields( $raw_custom );
		if ( is_wp_error( $custom_fields ) ) {
			wp_send_json_error(
				array(
					'message' => $custom_fields->get_error_message(),
				),
				400
			);
		}

		$compiled_notes = $notes;
		if ( ! empty( $custom_fields ) ) {
			$compiled_notes = $this->append_custom_fields_to_notes( $notes, $custom_fields );
		}

		$totals = $this->calculate_totals( $subtotal, $tax_percent, $discount_percent );

		global $wpdb;
		$table_name = $wpdb->prefix . 'quick_quotes';
		$now        = current_time( 'mysql' );
		$encoded    = wp_json_encode( $line_items );
		$status     = 'pending';

		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT INTO %i
			(client_name, client_email, project_type, line_items, subtotal, tax_percent, discount_percent, total, due_today, payment_mode, payment_percent, stripe_payment_url, notes, status, created_at)
			VALUES (%s, %s, %s, %s, %f, %f, %f, %f, %f, %s, %f, %s, %s, %s, %s)",
			$table_name, $client_name,
			$client_email,
			$project_type,
			$encoded,
			$totals['subtotal'],
			$tax_percent,
			$discount_percent,
			$totals['final_total'],
			$totals['final_total'],
			'full',
			100,
			'',
			$compiled_notes,
			$status,
			$now
		) );

		if ( false === $inserted ) {
			wp_send_json_error(
				array(
					'message' => __( 'Could not save your quote request. Please try again.', 'quote-harbor' ),
				),
				500
			);
		}

		$quote_id = absint( $wpdb->insert_id );
		$this->maybe_send_notification_email( $client_name, $client_email, $project_type, $totals['final_total'], $custom_fields );

		wp_send_json_success(
			array(
				'message' => __( 'Quote request submitted successfully.', 'quote-harbor' ),
				'total'   => number_format( $totals['final_total'], 2, '.', '' ),
			)
		);
	}

    public function form_harbor_redirect( $redirect, $form, $submission_id, $data ) {
        $result = $this->create_quote_from_quick_forms_event( array(
            'form_id' => $form['id'],
            'submission_id' => $submission_id,
            'submitted_data' => $data,
            'form' => $form,
        ) );

        return $result['invoice_url'] ?: $redirect;
    }

	public function create_quote_from_quick_forms_event( $event ) {
		$result = array(
			'quote_id'    => 0,
			'invoice_url' => '',
		);

		if ( ! is_array( $event ) ) {
			return $result;
		}

		$settings = $this->get_quote_settings();
		if ( '1' !== $settings['qf_to_quote_enabled'] ) {
			return $result;
		}

		$form_id        = isset( $event['form_id'] ) ? absint( $event['form_id'] ) : 0;
		$submission_id  = isset( $event['submission_id'] ) ? absint( $event['submission_id'] ) : 0;
		$submitted_data = isset( $event['submitted_data'] ) && is_array( $event['submitted_data'] ) ? $event['submitted_data'] : array();
		$form           = isset( $event['form'] ) && is_array( $event['form'] ) ? $event['form'] : array();
		if ( $submission_id < 1 || empty( $submitted_data ) || empty( $this->get_quick_forms_form_invoice_config( $form_id )['enabled'] ) ) {
			return $result;
		}

		if ( $submission_id > 0 && $this->get_quote_id_for_form_submission( $submission_id ) > 0 ) {
			$existing_quote_id = $this->get_quote_id_for_form_submission( $submission_id );
			$result['quote_id'] = $existing_quote_id;
			$result['invoice_url'] = $this->get_or_create_public_invoice_url( $existing_quote_id );
			return $result;
		}

		$client_name  = $this->extract_client_name( $submitted_data );
		$client_email = $this->extract_client_email( $submitted_data );
		$project_type = $this->extract_project_type( $submitted_data, $form );

		if ( '' === $client_name ) {
			$client_name = __( 'Form Submission', 'quote-harbor' );
		}
		if ( ! is_email( $client_email ) ) {
			$client_email = '';
		}
		if ( '' === $project_type ) {
			$project_type = __( 'General', 'quote-harbor' );
		}

		$line_items = $this->build_line_items_from_form_submission( $form_id, $submitted_data, $form, $submission_id );
		if ( empty( $line_items ) ) {
			$line_items = array(
				array(
					'description' => sprintf(
					    /* translators: %d: Form submission ID. */
					    __( 'Submission #%d', 'quote-harbor' ), max( 1, $submission_id ) ),
					'qty'         => 1,
					'unit_price'  => 0,
					'price'       => 0,
				),
			);
		}

		$subtotal = 0.0;
		foreach ( $line_items as $item ) {
			$subtotal += isset( $item['price'] ) ? (float) $item['price'] : 0;
		}
		$subtotal = round( $subtotal, 2 );
        if ( $subtotal > 99999999.99 ) {
            return $result;
        }
		$form_invoice_config = $this->get_quick_forms_form_invoice_config( $form_id );
		$payment_percent = isset( $form_invoice_config['due_percent'] ) ? max( 0, min( 100, (float) $form_invoice_config['due_percent'] ) ) : 100.0;
		$due_today = round( $subtotal * ( $payment_percent / 100 ), 2 );
		$payment_action = isset( $form_invoice_config['payment_action'] ) ? sanitize_key( (string) $form_invoice_config['payment_action'] ) : 'pay_at_invoice';
		$payment_mode = 'book_consultation' === $payment_action ? 'consultation' : ( ( $payment_percent > 0 && $payment_percent < 100 ) ? 'percentage' : 'full' );
		$stripe_payment_url = '';

		$notes = sprintf(
            /* translators: %d: Form Harbor submission ID. */
            __( 'Created from Form Harbor submission #%d.', 'quote-harbor' ),
            $submission_id
        );

		global $wpdb;
		$table_name = $wpdb->prefix . 'quick_quotes';
		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT INTO %i
			(client_name, client_email, project_type, line_items, subtotal, tax_percent, discount_percent, total, due_today, payment_mode, payment_percent, stripe_payment_url, notes, status, created_at, source_submission_id)
			VALUES (%s, %s, %s, %s, %f, %f, %f, %f, %f, %s, %f, %s, %s, %s, %s, %d)",
			$table_name, $client_name,
			$client_email,
			$project_type,
			wp_json_encode( $line_items ),
			$subtotal,
			0,
			0,
			$subtotal,
			$due_today,
			$payment_mode,
			$payment_percent,
			$stripe_payment_url,
			$notes,
			'pending',
			current_time( 'mysql' ),
            $submission_id
		) );
        if ( ! $inserted ) {
            $existing = $this->get_quote_id_for_form_submission( $submission_id );
            if ( $existing ) {
                $result['quote_id'] = $existing;
                $result['invoice_url'] = $this->get_or_create_public_invoice_url( $existing );
            }
            return $result;
        }

        $quote_id = absint( $wpdb->insert_id );
        if ( 'consultation' !== $payment_mode && $due_today > 0 && is_email( $client_email ) ) {
            $order = $this->create_woocommerce_payment_order( $quote_id, $due_today, $client_name, $client_email );
            if ( $order ) {
                $linked = $wpdb->update( $table_name, array( 'payment_order_id' => $order->get_id() ), array( 'id' => $quote_id ), array( '%d' ), array( '%d' ) );
                if ( ! $linked ) {
                    $order->delete( true );
                }
            }
        }

		$result['quote_id'] = $quote_id;
		$result['invoice_url'] = $this->get_or_create_public_invoice_url( $quote_id );

		return $result;
	}

	/**
	 * Maybe send email notification.
	 *
	 * @param string $client_name Client name.
	 * @param string $client_email Client email.
	 * @param string $project_type Project type.
	 * @param float  $final_total Final total.
	 * @param array<int,array<string,string>> $custom_fields Additional custom fields.
	 * @return void
	 */
	private function maybe_send_notification_email( $client_name, $client_email, $project_type, $final_total, $custom_fields ) {

		$settings = get_option( RCLQH_OPTION_SETTINGS, array() );

		$enabled = isset( $settings['email_notifications'] ) && '1' === $settings['email_notifications'];
		$email   = isset( $settings['notification_email'] ) ? sanitize_email( $settings['notification_email'] ) : '';

		if ( ! $enabled || ! is_email( $email ) ) {
			return;
		}

		$subject = __( 'New Quote Harbor Request', 'quote-harbor' );
        $message = implode(
            "\n",
            array(
                __( 'A new quote request has been submitted.', 'quote-harbor' ),
                __( 'Client:', 'quote-harbor' ) . ' ' . $client_name,
                __( 'Email:', 'quote-harbor' ) . ' ' . $client_email,
                __( 'Project type:', 'quote-harbor' ) . ' ' . $project_type,
                __( 'Estimated total:', 'quote-harbor' ) . ' ' . number_format_i18n( $final_total, 2 ),
            )
        );

		if ( ! empty( $custom_fields ) ) {
			$message .= "\n\n" . __( 'Additional Fields:', 'quote-harbor' );
			foreach ( $custom_fields as $field ) {
				$message .= "\n" . $field['label'] . ': ' . $field['value'];
			}
		}

		wp_mail( $email, $subject, $message );
	}

	/**
	 * Get supported custom field configuration.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function get_custom_fields_config() {
		$fields = get_option( RCLQH_OPTION_CUSTOM_FIELDS, array() );
		if ( empty( $fields ) || ! is_array( $fields ) ) {
			return array();
		}

		$supported = array( 'text', 'email', 'tel', 'textarea', 'select' );
		$result    = array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$key   = isset( $field['key'] ) ? sanitize_key( $field['key'] ) : '';
			$label = isset( $field['label'] ) ? sanitize_text_field( $field['label'] ) : '';
			$type  = isset( $field['type'] ) ? sanitize_key( $field['type'] ) : 'text';

			if ( '' === $key || '' === $label || ! in_array( $type, $supported, true ) ) {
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

			$result[] = array(
				'key'      => $key,
				'label'    => $label,
				'type'     => $type,
				'required' => ! empty( $field['required'] ),
				'options'  => $options,
			);
		}

		return $result;
	}

	/**
	 * Sanitize and validate custom field payload from frontend.
	 *
	 * @param array<string,mixed> $raw_custom Raw custom field values.
	 * @return array<int,array<string,string>>|\WP_Error
	 */
	private function sanitize_custom_fields( $raw_custom ) {
		$config = $this->get_custom_fields_config();
		if ( empty( $config ) ) {
			return array();
		}

		$sanitized = array();
		foreach ( $config as $field ) {
			$key      = $field['key'];
			$value    = is_string( $raw_custom[ $key ] ?? null ) ? sanitize_text_field( $raw_custom[ $key ] ) : '';
			$required = ! empty( $field['required'] );

			if ( $required && '' === $value ) {
				return new \WP_Error( 'rclqh_required_custom_field', sprintf(
				    /* translators: %s: Field label. */
				    __( '%s is required.', 'quote-harbor' ), $field['label'] ) );
			}

			if ( '' === $value ) {
				continue;
			}

			if ( 'email' === $field['type'] && ! is_email( $value ) ) {
				return new \WP_Error( 'rclqh_invalid_custom_field', sprintf(
				    /* translators: %s: Field label. */
				    __( '%s must be a valid email.', 'quote-harbor' ), $field['label'] ) );
			}

			if ( 'select' === $field['type'] && ! empty( $field['options'] ) && ! in_array( $value, $field['options'], true ) ) {
				return new \WP_Error( 'rclqh_invalid_custom_field', sprintf(
				    /* translators: %s: Field label. */
				    __( '%s has an invalid value.', 'quote-harbor' ), $field['label'] ) );
			}

			$sanitized[] = array(
				'key'   => $key,
				'label' => $field['label'],
				'value' => $value,
			);
		}

		return $sanitized;
	}

	/**
	 * Append custom field values to saved notes.
	 *
	 * @param string                               $notes Base notes.
	 * @param array<int,array<string,string>> $custom_fields Additional fields.
	 * @return string
	 */
	private function append_custom_fields_to_notes( $notes, $custom_fields ) {
		$custom_lines = array( __( 'Additional Fields:', 'quote-harbor' ) );
		foreach ( $custom_fields as $field ) {
			$custom_lines[] = $field['label'] . ': ' . $field['value'];
		}

		$custom_text = implode( "\n", $custom_lines );
		if ( '' === trim( $notes ) ) {
			return $custom_text;
		}

		return $notes . "\n\n" . $custom_text;
	}

	/**
	 * Build line items from configured Form Harbor field pricing.
	 *
	 * @param int                 $form_id Form ID.
	 * @param array<string,mixed> $submitted_data Form data.
	 * @param array<string,mixed> $form Form payload.
	 * @param int                 $submission_id Submission ID.
	 * @return array<int,array<string,mixed>>
	 */
	private function build_line_items_from_form_submission( $form_id, $submitted_data, $form, $submission_id ) {
		$form_id      = absint( $form_id );
		$pricing_map  = $this->get_quick_forms_pricing_for_form( $form_id );
		$field_labels = $this->get_form_field_label_map( $form );
		$line_items   = array();

		foreach ( $pricing_map as $field_key => $field_config ) {
			$field_key = sanitize_key( $field_key );
			if ( '' === $field_key || ! isset( $submitted_data[ $field_key ] ) ) {
				continue;
			}

			$base_amount    = 0.0;
			$option_amounts = array();

			if ( is_array( $field_config ) ) {
				$base_amount = isset( $field_config['amount'] ) ? $this->parse_amount( $field_config['amount'] ) : 0.0;
				if ( isset( $field_config['options'] ) && is_array( $field_config['options'] ) ) {
					foreach ( $field_config['options'] as $option_label => $option_amount ) {
						$option_label = sanitize_text_field( (string) $option_label );
						if ( '' === $option_label ) {
							continue;
						}

						$clean_option_amount = $this->parse_amount( $option_amount );
						if ( $clean_option_amount <= 0 ) {
							continue;
						}

						$option_amounts[ $this->normalize_option_key( $option_label ) ] = $clean_option_amount;
					}
				}
			} else {
				$base_amount = $this->parse_amount( $field_config );
			}

			$value = $submitted_data[ $field_key ];
			if ( ! $this->has_billable_submission_value( $value ) ) {
				continue;
			}

			$line_amount = 0.0;
			if ( ! empty( $option_amounts ) ) {
				$selected_values = $this->extract_selected_option_values( $value );
				foreach ( $selected_values as $selected_value ) {
					$selected_key = $this->normalize_option_key( $selected_value );
					if ( isset( $option_amounts[ $selected_key ] ) ) {
						$line_amount += (float) $option_amounts[ $selected_key ];
					}
				}
			}

			if ( $line_amount <= 0 && $base_amount > 0 ) {
				$line_amount = $base_amount;
			}

			if ( $line_amount <= 0 ) {
				continue;
			}

			$label      = isset( $field_labels[ $field_key ] ) ? $field_labels[ $field_key ] : $field_key;
			$value_text = $this->normalize_field_value_for_label( $value );
			$desc       = '' !== $value_text ? $label . ': ' . $value_text : $label;

			$line_items[] = array(
				'description' => $desc,
				'qty'         => 1.0,
				'unit_price'  => round( $line_amount, 2 ),
				'price'       => round( $line_amount, 2 ),
			);
		}

		if ( ! empty( $line_items ) ) {
			return $line_items;
		}

		return array(
			array(
				'description' => sprintf(
				    /* translators: %d: Form submission ID. */
				    __( 'Submission #%d', 'quote-harbor' ), max( 1, $submission_id ) ),
				'qty'         => 1.0,
				'unit_price'  => 0.0,
				'price'       => 0.0,
			),
		);
	}

	/**
	 * Get quote settings.
	 *
	 * @return array<string,string>
	 */
	private function get_quote_settings() {
		$defaults = array(
			'qf_to_quote_enabled' => '0',
			'qf_integration_enabled' => '0',
		);

		$settings = get_option( RCLQH_OPTION_SETTINGS, array() );
		if ( ! is_array( $settings ) || ! isset( $settings['qf_to_quote_enabled'] ) ) {
			$legacy = get_option( 'qquo_settings', array() );
			if ( is_array( $legacy ) && isset( $legacy['qf_to_quote_enabled'] ) ) {
				$settings = $legacy;
				update_option( RCLQH_OPTION_SETTINGS, $settings );
			}
		}
		$settings = wp_parse_args( is_array( $settings ) ? $settings : array(), $defaults );
		if ( ! isset( $settings['qf_to_quote_enabled'] ) && isset( $settings['qf_integration_enabled'] ) ) {
			$settings['qf_to_quote_enabled'] = '1' === (string) $settings['qf_integration_enabled'] ? '1' : '0';
		}
		$settings['qf_integration_enabled'] = '1' === (string) $settings['qf_to_quote_enabled'] ? '1' : '0';

		return $settings;
	}

	/**
	 * Get field pricing map for a Quick Form.
	 *
	 * @param int $form_id Form Harbor form ID.
	 * @return array<string,mixed>
	 */
	private function get_quick_forms_pricing_for_form( $form_id ) {
		$form_id = absint( $form_id );
		if ( $form_id < 1 ) {
			return array();
		}

		$map = get_option( RCLQH_OPTION_QF_FIELD_PRICING, array() );
		if ( ! is_array( $map ) || empty( $map ) ) {
			$legacy_map = get_option( 'qquo_qf_field_pricing', array() );
			if ( is_array( $legacy_map ) && ! empty( $legacy_map ) ) {
				$map = $legacy_map;
				update_option( RCLQH_OPTION_QF_FIELD_PRICING, $map );
			}
		}
		if ( ! is_array( $map ) || empty( $map[ $form_id ] ) || ! is_array( $map[ $form_id ] ) ) {
			return array();
		}

		$form_map = $map[ $form_id ];
		$output   = array();

		foreach ( $form_map as $field_key => $field_config ) {
			$field_key = sanitize_key( (string) $field_key );
			if ( '' === $field_key ) {
				continue;
			}

			$output[ $field_key ] = array(
				'amount'  => '',
				'options' => array(),
			);

			if ( is_array( $field_config ) ) {
				$output[ $field_key ]['amount'] = isset( $field_config['amount'] ) ? sanitize_text_field( (string) $field_config['amount'] ) : '';
				if ( isset( $field_config['options'] ) && is_array( $field_config['options'] ) ) {
					foreach ( $field_config['options'] as $option_name => $option_amount ) {
						$option_name = sanitize_text_field( (string) $option_name );
						if ( '' === $option_name ) {
							continue;
						}
						$output[ $field_key ]['options'][ $option_name ] = sanitize_text_field( (string) $option_amount );
					}
				}
			} else {
				$output[ $field_key ]['amount'] = sanitize_text_field( (string) $field_config );
			}
		}

		return $output;
	}

	/**
	 * Get per-form invoice config for Form Harbor generated quotes.
	 *
	 * @param int $form_id Form Harbor form ID.
	 * @return array<string,mixed>
	 */
	private function get_quick_forms_form_invoice_config( $form_id ) {
		$form_id = absint( $form_id );
		if ( $form_id < 1 ) {
			return array(
				'due_percent'    => 100,
				'payment_action' => 'pay_at_invoice',
			);
		}

		$config_map = get_option( RCLQH_OPTION_QF_FORM_CONFIG, array() );
		if ( ! is_array( $config_map ) || empty( $config_map[ $form_id ] ) || ! is_array( $config_map[ $form_id ] ) ) {
			return array(
				'due_percent'    => 100,
				'payment_action' => 'pay_at_invoice',
			);
		}

		$raw = $config_map[ $form_id ];
		$due_percent = isset( $raw['due_percent'] ) ? max( 0, min( 100, round( (float) $raw['due_percent'], 2 ) ) ) : 100;
		$payment_action = isset( $raw['payment_action'] ) ? sanitize_key( (string) $raw['payment_action'] ) : 'pay_at_invoice';
		if ( ! in_array( $payment_action, array( 'pay_at_invoice', 'book_consultation' ), true ) ) {
			$payment_action = 'pay_at_invoice';
		}

		return array(
			'due_percent'    => $due_percent,
            'enabled'        => ! empty( $raw['enabled'] ) ? 1 : 0,
			'payment_action' => $payment_action,
		);
	}

    private function create_woocommerce_payment_order( $quote_id, $amount, $name, $email ) {
        if ( ! function_exists( 'wc_create_order' ) ) {
            return null;
        }

        $order = wc_create_order( array( 'created_via' => 'quote-harbor', 'status' => 'pending' ) );
        if ( is_wp_error( $order ) ) {
            return null;
        }

        try {
            $order->set_billing_first_name( $name );
            $order->set_billing_email( $email );
            $order->update_meta_data( '_rclqh_quote_id', $quote_id );
            $fee = new WC_Order_Item_Fee();
            $fee->set_name( __( 'Quote payment', 'quote-harbor' ) );
            $fee->set_tax_status( 'none' );
            $fee->set_total( $amount );
            $order->add_item( $fee );
            $order->calculate_totals( false );
            $order->save();
            return $order;
        } catch ( Exception $exception ) {
            $order->delete( true );
            return null;
        }
    }

	/**
	 * Build field label map from Form Harbor payload.
	 *
	 * @param array<string,mixed> $form Form payload.
	 * @return array<string,string>
	 */
	private function get_form_field_label_map( $form ) {
		$labels = array();
		$raw_fields = isset( $form['fields_json'] ) ? json_decode( (string) $form['fields_json'], true ) : array();
		if ( ! is_array( $raw_fields ) ) {
			return $labels;
		}

		foreach ( $raw_fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$name = isset( $field['name'] ) ? sanitize_key( (string) $field['name'] ) : '';
			if ( '' === $name ) {
				continue;
			}

			$labels[ $name ] = isset( $field['label'] ) ? sanitize_text_field( (string) $field['label'] ) : $name;
		}

		return $labels;
	}

	/**
	 * Whether a submitted field has a billable value.
	 *
	 * @param mixed $value Submitted value.
	 * @return bool
	 */
	private function has_billable_submission_value( $value ) {
		if ( is_array( $value ) ) {
			return ! empty( $value );
		}

		$value = trim( (string) $value );
		return '' !== $value && '0' !== $value;
	}

	/**
	 * Convert submitted value into label-safe display text.
	 *
	 * @param mixed $value Submitted field value.
	 * @return string
	 */
	private function normalize_field_value_for_label( $value ) {
		if ( is_array( $value ) ) {
			$clean = array();
			foreach ( $value as $part ) {
				$part = sanitize_text_field( (string) $part );
				if ( '' !== $part ) {
					$clean[] = $part;
				}
			}
			return implode( ', ', $clean );
		}

		return sanitize_text_field( (string) $value );
	}

	/**
	 * Normalize submitted value(s) for option price matching.
	 *
	 * @param mixed $value Submitted value.
	 * @return array<int,string>
	 */
	private function extract_selected_option_values( $value ) {
		$values = array();
		if ( is_array( $value ) ) {
			$values = $value;
		} else {
			$raw = sanitize_text_field( (string) $value );
			if ( false !== strpos( $raw, ',' ) ) {
				$values = explode( ',', $raw );
			} else {
				$values = array( $raw );
			}
		}

		$output = array();
		foreach ( $values as $item ) {
			$item = sanitize_text_field( trim( (string) $item ) );
			if ( '' !== $item ) {
				$output[] = $item;
			}
		}

		return $output;
	}

	/**
	 * Normalize option text for tolerant matching.
	 *
	 * @param string $raw_option Option text.
	 * @return string
	 */
	private function normalize_option_key( $raw_option ) {
		$normalized = strtolower( trim( sanitize_text_field( (string) $raw_option ) ) );
		return preg_replace( '/\s+/', ' ', $normalized );
	}

	/**
	 * Extract best-effort client name.
	 *
	 * @param array<string,mixed> $submitted_data Form submission payload.
	 * @return string
	 */
	private function extract_client_name( $submitted_data ) {
		$candidate_keys = array( 'client_name', 'full_name', 'name', 'your_name', 'first_name', 'last_name' );
		$value          = $this->pick_first_matching_field_value( $submitted_data, $candidate_keys );
		return sanitize_text_field( $value );
	}

	/**
	 * Extract best-effort client email.
	 *
	 * @param array<string,mixed> $submitted_data Form submission payload.
	 * @return string
	 */
	private function extract_client_email( $submitted_data ) {
		$candidate_keys = array( 'client_email', 'email', 'your_email', 'contact_email' );
		$value          = $this->pick_first_matching_field_value( $submitted_data, $candidate_keys );
		$value          = sanitize_email( $value );

		if ( is_email( $value ) ) {
			return $value;
		}

		foreach ( $submitted_data as $field_value ) {
			$maybe_email = sanitize_email( (string) $field_value );
			if ( is_email( $maybe_email ) ) {
				return $maybe_email;
			}
		}

		return '';
	}

	/**
	 * Extract best-effort project type.
	 *
	 * @param array<string,mixed> $submitted_data Form submission payload.
	 * @param array<string,mixed> $form Form payload.
	 * @return string
	 */
	private function extract_project_type( $submitted_data, $form ) {
		$candidate_keys = array( 'project_type', 'quote_type', 'service', 'subject' );
		$value          = $this->pick_first_matching_field_value( $submitted_data, $candidate_keys );
		if ( '' !== $value ) {
			return sanitize_text_field( $value );
		}

		return isset( $form['name'] ) ? sanitize_text_field( (string) $form['name'] ) : '';
	}

	/**
	 * Pick first non-empty value by key priority.
	 *
	 * @param array<string,mixed> $submitted_data Form submission payload.
	 * @param array<int,string>   $candidate_keys Candidate field keys.
	 * @return string
	 */
	private function pick_first_matching_field_value( $submitted_data, $candidate_keys ) {
		if ( ! is_array( $submitted_data ) ) {
			return '';
		}

		foreach ( $candidate_keys as $key ) {
			$key = sanitize_key( $key );
			if ( '' === $key || ! array_key_exists( $key, $submitted_data ) ) {
				continue;
			}

			$value = $this->normalize_field_value_for_label( $submitted_data[ $key ] );
			if ( '' !== trim( $value ) ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * Parse amount.
	 *
	 * @param mixed $raw_value Raw value.
	 * @return float
	 */
	private function parse_amount( $raw_value ) {
		$value = preg_replace( '/[^0-9.\-]/', '', (string) $raw_value );
		if ( '' === $value || ! is_numeric( $value ) ) {
			return 0.0;
		}

		return max( 0, round( (float) $value, 2 ) );
	}

	/**
	 * Get mapped quote id by form submission id.
	 *
	 * @param int $submission_id Submission ID.
	 * @return int
	 */
	private function get_quote_id_for_form_submission( $submission_id ) {
		$submission_id = absint( $submission_id );
		if ( $submission_id < 1 ) {
			return 0;
		}

        global $wpdb;
        $id = (int) $wpdb->get_var(
            $wpdb->prepare( 'SELECT id FROM %i WHERE source_submission_id = %d', $wpdb->prefix . 'quick_quotes', $submission_id )
        );
        if ( $id ) {
            return $id;
        }

		$map = get_option( RCLQH_OPTION_QF_SUBMISSION_QUOTE_MAP, array() );
		$map = is_array( $map ) ? $map : array();
		return isset( $map[ $submission_id ] ) ? absint( $map[ $submission_id ] ) : 0;
	}


	/**
	 * Render a public invoice view by token.
	 *
	 * @return void
	 */
	public function maybe_render_public_invoice() {
		$quote_id = isset( $_GET['rclqh_invoice'] ) ? absint( wp_unslash( $_GET['rclqh_invoice'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token    = isset( $_GET['rclqh_token'] ) ? sanitize_text_field( wp_unslash( $_GET['rclqh_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// Previously issued quote links retain their original query keys and tokens.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if ( ! $quote_id && isset( $_GET['qquo_invoice'] ) ) {
            $quote_id = absint( wp_unslash( $_GET['qquo_invoice'] ) );
            $token = isset( $_GET['qquo_token'] ) ? sanitize_text_field( wp_unslash( $_GET['qquo_token'] ) ) : '';
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( $quote_id < 1 ) {
			return;
		}

		$expected = $this->get_invoice_token_for_quote( $quote_id ) ?: hash_hmac( 'sha256', 'quote-harbor:' . $quote_id, wp_salt( 'auth' ) );
		if ( '' === $expected || ! hash_equals( $expected, $token ) ) {
			status_header( 403 );
			wp_die( esc_html__( 'Invalid invoice token.', 'quote-harbor' ), '', array( 'response' => 403 ) );
		}

		$quote = $this->get_quote_by_id( $quote_id );
		if ( ! $quote ) {
			status_header( 404 );
			wp_die( esc_html__( 'Invoice not found.', 'quote-harbor' ) );
		}

		$template = get_option( RCLQH_OPTION_INVOICE_TEMPLATE, array() );
		$template = wp_parse_args(
			is_array( $template ) ? $template : array(),
			array(
				'company_name'  => get_bloginfo( 'name' ),
				'accent_color'  => '#1d4ed8',
				'invoice_title' => __( 'Quote Invoice', 'quote-harbor' ),
				'footer_text'   => __( 'Thank you for your business.', 'quote-harbor' ),
			)
		);

		$line_items = json_decode( (string) $quote->line_items, true );
		if ( ! is_array( $line_items ) ) {
			$line_items = array();
		}

		$tax_amount      = round( (float) $quote->subtotal * ( (float) $quote->tax_percent / 100 ), 2 );
		$discount_amount = round( (float) $quote->subtotal * ( (float) $quote->discount_percent / 100 ), 2 );
		$payment_mode    = isset( $quote->payment_mode ) ? sanitize_key( (string) $quote->payment_mode ) : 'full';
		$payment_percent = isset( $quote->payment_percent ) ? max( 0, min( 100, (float) $quote->payment_percent ) ) : 100;
		$due_today       = isset( $quote->due_today ) ? max( 0, (float) $quote->due_today ) : (float) $quote->total;
		$stripe_url      = isset( $quote->stripe_payment_url ) ? esc_url_raw( (string) $quote->stripe_payment_url ) : '';
		$settings        = get_option( RCLQH_OPTION_SETTINGS, array() );
		$quick_schedule_integration_enabled = isset( $settings['quick_schedule_integration_enabled'] ) && '1' === (string) $settings['quick_schedule_integration_enabled'];
		$schedule_url    = isset( $settings['quick_schedule_page_url'] ) ? esc_url_raw( (string) $settings['quick_schedule_page_url'] ) : '';
		if ( ! $quick_schedule_integration_enabled ) {
			$schedule_url = '';
		}
        $schedule_link = 'pending' === $quote->status && 'consultation' === $payment_mode && '' !== $schedule_url
            ? rclqh_get_consultation_link( $schedule_url, $quote->id )
            : '';

        if ( ! empty( $quote->payment_order_id ) && function_exists( 'wc_get_order' ) ) {
            $order = wc_get_order( $quote->payment_order_id );
            $stripe_url = $order && $order->needs_payment() && 'pending' === $quote->status ? $order->get_checkout_payment_url() : '';
        }
        $payment_query = wp_parse_url( $stripe_url, PHP_URL_QUERY );
        parse_str( is_string( $payment_query ) ? $payment_query : '', $payment_args );
        if ( 'pending' !== $quote->status || isset( $payment_args['add-to-cart'] ) ) {
            $stripe_url = '';
        }

		nocache_headers();
        header( 'Referrer-Policy: no-referrer' );
        header( 'X-Robots-Tag: noindex, nofollow' );
		$custom_invoice_css = isset( $settings['custom_invoice_css'] ) ? (string) $settings['custom_invoice_css'] : '';
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>" />
			<meta name="viewport" content="width=device-width, initial-scale=1" />
			<title><?php echo esc_html( (string) $template['invoice_title'] ); ?></title>
			<?php
            wp_enqueue_style( 'rclqh-public-invoice', RCLQH_PLUGIN_URL . 'assets/css/invoice.css', array(), RCLQH_PLUGIN_VERSION );
            $accent = sanitize_hex_color( $template['accent_color'] ) ?: '#1d4ed8';
            wp_add_inline_style( 'rclqh-public-invoice', '.rclqh-head{border-color:' . $accent . '}' . wp_strip_all_tags( str_replace( array( '.qq-', '#qq-' ), array( '.rclqh-', '#rclqh-' ), $custom_invoice_css ) ) );
            wp_print_styles( 'rclqh-public-invoice' );
            ?>
		</head>
		<body>
			<div class="rclqh-invoice">
				<div class="rclqh-head">
					<div>
						<h1><?php echo esc_html( (string) $template['invoice_title'] ); ?></h1>
						<p><?php echo esc_html( (string) $template['company_name'] ); ?></p>
					</div>
					<div class="rclqh-meta">
						<p><strong><?php echo esc_html__( 'Invoice #', 'quote-harbor' ); ?></strong> <?php echo esc_html( (string) $quote->id ); ?></p>
						<p><strong><?php echo esc_html__( 'Date', 'quote-harbor' ); ?></strong> <?php echo esc_html( (string) $quote->created_at ); ?></p>
						<p><strong><?php echo esc_html__( 'Status', 'quote-harbor' ); ?></strong> <?php echo esc_html( ucfirst( (string) $quote->status ) ); ?></p>
					</div>
				</div>
				<p><strong><?php echo esc_html__( 'Bill To:', 'quote-harbor' ); ?></strong> <?php echo esc_html( (string) $quote->client_name ); ?> (<?php echo esc_html( (string) $quote->client_email ); ?>)</p>
				<table>
					<thead><tr><th><?php echo esc_html__( 'Description', 'quote-harbor' ); ?></th><th><?php echo esc_html__( 'Qty', 'quote-harbor' ); ?></th><th><?php echo esc_html__( 'Unit', 'quote-harbor' ); ?></th><th><?php echo esc_html__( 'Amount', 'quote-harbor' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $line_items as $item ) : ?>
							<tr>
								<td><?php echo esc_html( isset( $item['description'] ) ? (string) $item['description'] : '' ); ?></td>
								<td><?php echo esc_html( isset( $item['qty'] ) ? (string) $item['qty'] : '1' ); ?></td>
								<td><?php echo esc_html( number_format_i18n( isset( $item['unit_price'] ) ? (float) $item['unit_price'] : ( isset( $item['price'] ) ? (float) $item['price'] : 0 ), 2 ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( isset( $item['price'] ) ? (float) $item['price'] : 0, 2 ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p><strong><?php echo esc_html__( 'Subtotal:', 'quote-harbor' ); ?></strong> <?php echo esc_html( number_format_i18n( (float) $quote->subtotal, 2 ) ); ?></p>
				<p><strong><?php echo esc_html__( 'Tax:', 'quote-harbor' ); ?></strong> <?php echo esc_html( number_format_i18n( $tax_amount, 2 ) ); ?></p>
				<p><strong><?php echo esc_html__( 'Discount:', 'quote-harbor' ); ?></strong> <?php echo esc_html( number_format_i18n( $discount_amount, 2 ) ); ?></p>
				<p class="rclqh-total"><strong><?php echo esc_html__( 'Total Estimate:', 'quote-harbor' ); ?></strong> <?php echo esc_html( number_format_i18n( (float) $quote->total, 2 ) ); ?></p>
				<p><strong><?php echo esc_html__( 'Due Today:', 'quote-harbor' ); ?></strong> <?php echo esc_html( number_format_i18n( $due_today, 2 ) ); ?></p>
				<p><strong><?php echo esc_html__( 'Payment Mode:', 'quote-harbor' ); ?></strong> <?php echo esc_html( ucfirst( $payment_mode ) ); ?><?php echo 'percentage' === $payment_mode ? esc_html( ' (' . number_format_i18n( $payment_percent, 2 ) . '%)' ) : ''; ?></p>
				<?php if ( 'consultation' === $payment_mode ) : ?>
					<?php if ( '' === $schedule_link ) : ?>
						<p><?php echo esc_html__( 'Follow-up consultation is required. Please contact us to schedule.', 'quote-harbor' ); ?></p>
					<?php endif; ?>
				<?php elseif ( '' !== $stripe_url ) : ?>
					<p><a href="<?php echo esc_url( $stripe_url ); ?>"><?php echo esc_html__( 'Pay Now', 'quote-harbor' ); ?></a></p>
				<?php else : ?>
					<p><?php echo esc_html__( 'Payment link will be provided by your service provider.', 'quote-harbor' ); ?></p>
				<?php endif; ?>
				<p><?php echo esc_html( (string) $template['footer_text'] ); ?></p>
				<?php if ( '' !== $schedule_link ) : ?>
					<div class="rclqh-actions">
						<a class="rclqh-btn" href="<?php echo esc_url( $schedule_link ); ?>"><?php echo esc_html__( 'Book Consultation', 'quote-harbor' ); ?></a>
					</div>
				<?php endif; ?>
			</div>
		</body>
		</html>
		<?php
		exit;
	}

	/**
	 * Get quote by ID.
	 *
	 * @param int $quote_id Quote ID.
	 * @return object|null
	 */
	private function get_quote_by_id( $quote_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'quick_quotes';
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d LIMIT 1", $table_name, absint( $quote_id ) ) );
	}

	/**
	 * Get or create invoice URL.
	 *
	 * @param int $quote_id Quote ID.
	 * @return string
	 */
	private function get_or_create_public_invoice_url( $quote_id ) {
		$quote_id = absint( $quote_id );
		if ( $quote_id < 1 ) {
			return '';
		}

		$token = $this->get_invoice_token_for_quote( $quote_id );
		if ( '' === $token ) {
			$token = hash_hmac( 'sha256', 'quote-harbor:' . $quote_id, wp_salt( 'auth' ) );
		}

		return add_query_arg(
			array(
				'rclqh_invoice' => $quote_id,
				'rclqh_token'   => $token,
			),
			home_url( '/' )
		);
	}

	public function get_public_invoice_url( $quote_id ) {
		return $this->get_or_create_public_invoice_url( $quote_id );
	}

	/**
	 * Get invoice token for quote.
	 *
	 * @param int $quote_id Quote ID.
	 * @return string
	 */
	private function get_invoice_token_for_quote( $quote_id ) {
		$tokens = get_option( RCLQH_OPTION_INVOICE_TOKENS, array() );
		if ( ! is_array( $tokens ) ) {
			return '';
		}

		return isset( $tokens[ absint( $quote_id ) ] ) ? sanitize_text_field( (string) $tokens[ absint( $quote_id ) ] ) : '';
	}

	/**
	 * Sanitize percentage value.
	 *
	 * @param mixed $value Raw value.
	 * @return float
	 */
	private function sanitize_percentage( $value ) {
		$percent = (float) $value;
		$percent = max( 0, min( 100, $percent ) );
		return round( $percent, 2 );
	}

	/**
	 * Calculate totals.
	 *
	 * @param float $subtotal Subtotal.
	 * @param float $tax_percent Tax percent.
	 * @param float $discount_percent Discount percent.
	 * @return array<string,float>
	 */
	private function calculate_totals( $subtotal, $tax_percent, $discount_percent ) {
		$subtotal        = round( (float) $subtotal, 2 );
		$tax_amount      = round( $subtotal * ( (float) $tax_percent / 100 ), 2 );
		$discount_amount = round( $subtotal * ( (float) $discount_percent / 100 ), 2 );
		$final_total     = max( 0, round( $subtotal + $tax_amount - $discount_amount, 2 ) );

		return array(
			'subtotal'        => $subtotal,
			'tax_amount'      => $tax_amount,
			'discount_amount' => $discount_amount,
			'final_total'     => $final_total,
		);
	}
}
