<?php
/**
 * Pre-flight validation.
 *
 * Nothing malformed is ever sent in the hope that eMedical will accept it.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Validator.
 */
class Validator {

	public const ERR_DISABLED           = 'EMED_DISABLED';
	public const ERR_NOT_PAID           = 'EMED_NOT_PAID';
	public const ERR_NO_ITEMS           = 'EMED_NO_ELIGIBLE_ITEMS';
	public const ERR_MISSING_INTAKE     = 'EMED_MISSING_INTAKE';
	public const ERR_INVALID_PATIENT    = 'EMED_INVALID_PATIENT';
	public const ERR_INVALID_DOB        = 'EMED_INVALID_DOB';
	public const ERR_INVALID_EMAIL      = 'EMED_INVALID_EMAIL';
	public const ERR_INVALID_ADDRESS    = 'EMED_INVALID_ADDRESS';
	public const ERR_MISSING_DRUG       = 'EMED_MISSING_DRUG_CONFIG';
	public const ERR_INVALID_DRUG       = 'EMED_INVALID_DRUG_CONFIG';
	public const ERR_MISSING_PRESCRIBER = 'EMED_MISSING_PRESCRIBER';
	public const ERR_ALREADY_SUBMITTED  = 'EMED_ALREADY_SUBMITTED';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Product mapping.
	 *
	 * @var Product_Mapping
	 */
	private $mapping;

	/**
	 * Intake fields.
	 *
	 * @var Intake_Fields
	 */
	private $fields;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Settings.
	 * @param Product_Mapping $mapping  Product mapping.
	 * @param Intake_Fields   $fields   Intake fields.
	 */
	public function __construct( Settings $settings, Product_Mapping $mapping, Intake_Fields $fields ) {
		$this->settings = $settings;
		$this->mapping  = $mapping;
		$this->fields   = $fields;
	}

	/**
	 * Full eligibility and data check before a submission.
	 *
	 * @param WC_Order $order          Order.
	 * @param bool     $require_paid   Whether payment is required (admin override off).
	 * @return true|WP_Error
	 */
	public function validate_order( WC_Order $order, bool $require_paid = true ) {
		if ( ! $this->settings->is_enabled() ) {
			return new WP_Error( self::ERR_DISABLED, __( 'The eMedical integration is disabled or missing credentials.', 'woocommerce-emedical-integration' ) );
		}

		if ( '' !== Order_Meta::visit_id( $order ) ) {
			return new WP_Error(
				self::ERR_ALREADY_SUBMITTED,
				sprintf(
					/* translators: %s: eMedical visit id. */
					__( 'This order has already been sent to eMedical (Visit ID %s).', 'woocommerce-emedical-integration' ),
					Order_Meta::visit_id( $order )
				)
			);
		}

		if ( $require_paid && ! $order->is_paid() ) {
			return new WP_Error( self::ERR_NOT_PAID, __( 'The order has not been paid.', 'woocommerce-emedical-integration' ) );
		}

		if ( ! $this->mapping->order_has_eligible_items( $order ) ) {
			return new WP_Error( self::ERR_NO_ITEMS, __( 'This order does not contain any eMedical-enabled products.', 'woocommerce-emedical-integration' ) );
		}

		$drug_check = $this->validate_drug_config( $order );

		if ( is_wp_error( $drug_check ) ) {
			return $drug_check;
		}

		$identity = $this->validate_identity( $order );

		if ( is_wp_error( $identity ) ) {
			return $identity;
		}

		$intake = $this->validate_intake( $order );

		if ( is_wp_error( $intake ) ) {
			return $intake;
		}

		if ( Settings::MODE_EXTERNAL === $this->settings->mode() ) {
			$prescriber = $this->validate_prescriber();

			if ( is_wp_error( $prescriber ) ) {
				return $prescriber;
			}
		}

		return true;
	}

	/**
	 * Billing identity fields eMedical needs to identify the patient.
	 *
	 * @param WC_Order $order Order.
	 * @return true|WP_Error
	 */
	public function validate_identity( WC_Order $order ) {
		if ( '' === trim( (string) $order->get_billing_last_name() ) ) {
			return new WP_Error( self::ERR_INVALID_PATIENT, __( 'The order is missing a billing last name.', 'woocommerce-emedical-integration' ) );
		}

		$email = (string) $order->get_billing_email();

		if ( '' !== $email && ! is_email( $email ) ) {
			return new WP_Error( self::ERR_INVALID_EMAIL, __( 'The billing email address is not valid.', 'woocommerce-emedical-integration' ) );
		}

		$address = trim( (string) $order->get_shipping_address_1() );

		if ( '' === $address ) {
			$address = trim( (string) $order->get_billing_address_1() );
		}

		if ( '' === $address ) {
			return new WP_Error( self::ERR_INVALID_ADDRESS, __( 'The order has no billing or shipping street address.', 'woocommerce-emedical-integration' ) );
		}

		$postcode = trim( (string) $order->get_shipping_postcode() );

		if ( '' === $postcode ) {
			$postcode = trim( (string) $order->get_billing_postcode() );
		}

		if ( '' === $postcode ) {
			return new WP_Error( self::ERR_INVALID_ADDRESS, __( 'The order has no billing or shipping postcode.', 'woocommerce-emedical-integration' ) );
		}

		return true;
	}

	/**
	 * Every enabled+required intake field must be present and valid.
	 *
	 * @param WC_Order $order Order.
	 * @return true|WP_Error
	 */
	public function validate_intake( WC_Order $order ) {
		$enabled = $this->fields->enabled();

		if ( array() === $enabled ) {
			return true;
		}

		$intake = $order->get_meta( Order_Meta::INTAKE, true );
		$intake = is_array( $intake ) ? $intake : array();

		$missing = array();

		foreach ( $enabled as $id => $definition ) {
			if ( empty( $definition['required'] ) ) {
				continue;
			}

			if ( ! $this->has_value( $definition, $intake[ $id ] ?? null ) ) {
				$missing[] = (string) $definition['label'];
			}
		}

		if ( array() !== $missing ) {
			return new WP_Error(
				self::ERR_MISSING_INTAKE,
				sprintf(
					/* translators: %s: comma-separated list of field labels. */
					__( 'Required medical information is missing: %s', 'woocommerce-emedical-integration' ),
					implode( ', ', $missing )
				),
				array( 'missing' => $missing )
			);
		}

		// Validate what is present, required or not.
		if ( isset( $intake['dob'] ) && '' !== (string) $intake['dob'] && ! self::is_valid_dob( (string) $intake['dob'] ) ) {
			return new WP_Error( self::ERR_INVALID_DOB, __( 'The date of birth is not a valid past date.', 'woocommerce-emedical-integration' ) );
		}

		return true;
	}

	/**
	 * Every eligible item must carry a usable drug mapping.
	 *
	 * @param WC_Order $order Order.
	 * @return true|WP_Error
	 */
	public function validate_drug_config( WC_Order $order ) {
		$external = Settings::MODE_EXTERNAL === $this->settings->mode();

		foreach ( $this->mapping->eligible_items( $order ) as $item ) {
			$config = $this->mapping->config( $item->get_product() );
			$label  = $this->mapping->item_label( $item );

			if ( '' === $config[ Product_Mapping::META_DRUG_NAME ] ) {
				return new WP_Error(
					self::ERR_MISSING_DRUG,
					sprintf(
						/* translators: %s: product name. */
						__( 'No eMedical drug name is configured for "%s".', 'woocommerce-emedical-integration' ),
						$label
					)
				);
			}

			$refills = $config[ Product_Mapping::META_DRUG_REFILLS ];

			if ( '' !== $refills && ( ! ctype_digit( $refills ) || (int) $refills > 99 ) ) {
				return new WP_Error(
					self::ERR_INVALID_DRUG,
					sprintf(
						/* translators: %s: product name. */
						__( 'Refills for "%s" must be a whole number between 0 and 99.', 'woocommerce-emedical-integration' ),
						$label
					)
				);
			}

			$quantity = $config[ Product_Mapping::META_DRUG_QUANTITY ];

			if ( '' !== $quantity && ( ! is_numeric( $quantity ) || (float) $quantity <= 0 || (float) $quantity > 10000 ) ) {
				return new WP_Error(
					self::ERR_INVALID_DRUG,
					sprintf(
						/* translators: %s: product name. */
						__( 'Quantity for "%s" must be a positive number no greater than 10000.', 'woocommerce-emedical-integration' ),
						$label
					)
				);
			}

			if ( $external ) {
				if ( '' === $config[ Product_Mapping::META_SIG ] ) {
					return new WP_Error(
						self::ERR_INVALID_DRUG,
						sprintf(
							/* translators: %s: product name. */
							__( 'External Prescription mode requires a Sig for "%s".', 'woocommerce-emedical-integration' ),
							$label
						)
					);
				}

				if ( '' === $quantity ) {
					return new WP_Error(
						self::ERR_INVALID_DRUG,
						sprintf(
							/* translators: %s: product name. */
							__( 'External Prescription mode requires a quantity for "%s".', 'woocommerce-emedical-integration' ),
							$label
						)
					);
				}
			}
		}

		return true;
	}

	/**
	 * External Prescription mode requires real, configured prescriber credentials.
	 *
	 * The plugin never generates an NPI, DEA or signature.
	 *
	 * @return true|WP_Error
	 */
	public function validate_prescriber() {
		$prescriber = $this->settings->prescriber();

		$required = array(
			'first_name'    => __( 'first name', 'woocommerce-emedical-integration' ),
			'last_name'     => __( 'last name', 'woocommerce-emedical-integration' ),
			'phone'         => __( 'phone', 'woocommerce-emedical-integration' ),
			'address'       => __( 'address', 'woocommerce-emedical-integration' ),
			'city'          => __( 'city', 'woocommerce-emedical-integration' ),
			'state'         => __( 'state', 'woocommerce-emedical-integration' ),
			'zip'           => __( 'ZIP', 'woocommerce-emedical-integration' ),
			'npi'           => __( 'NPI', 'woocommerce-emedical-integration' ),
			'signature_jpg' => __( 'signature image', 'woocommerce-emedical-integration' ),
		);

		$missing = array();

		foreach ( $required as $key => $label ) {
			if ( '' === trim( (string) ( $prescriber[ $key ] ?? '' ) ) ) {
				$missing[] = $label;
			}
		}

		if ( array() !== $missing ) {
			return new WP_Error(
				self::ERR_MISSING_PRESCRIBER,
				sprintf(
					/* translators: %s: comma-separated list of missing prescriber fields. */
					__( 'External Prescription mode is missing authorised prescriber details: %s. These must be supplied by the clinic; the plugin will not generate them.', 'woocommerce-emedical-integration' ),
					implode( ', ', $missing )
				)
			);
		}

		if ( ! preg_match( '/^\d{10}$/', trim( (string) $prescriber['npi'] ) ) ) {
			return new WP_Error( self::ERR_MISSING_PRESCRIBER, __( 'The prescriber NPI must be exactly 10 digits.', 'woocommerce-emedical-integration' ) );
		}

		return true;
	}

	/**
	 * Whether a stored intake value counts as supplied.
	 *
	 * @param array<string,mixed> $definition Field definition.
	 * @param mixed               $value      Stored value.
	 */
	public function has_value( array $definition, $value ): bool {
		$type = isset( $definition['type'] ) ? (string) $definition['type'] : Intake_Fields::TYPE_TEXT;

		switch ( $type ) {
			case Intake_Fields::TYPE_CONSENT:
				// A required consent must be an explicit true.
				return true === $value || 1 === $value || '1' === $value;

			case Intake_Fields::TYPE_IMAGE:
				return is_array( $value ) && ! empty( $value['path'] );

			case Intake_Fields::TYPE_FILES:
				return is_array( $value ) && array() !== $value;

			case Intake_Fields::TYPE_QUESTIONS:
				if ( ! is_array( $value ) ) {
					return false;
				}
				foreach ( $value as $answer ) {
					if ( is_scalar( $answer ) && '' !== trim( (string) $answer ) ) {
						return true;
					}
				}
				return false;

			default:
				return is_scalar( $value ) && '' !== trim( (string) $value );
		}
	}

	/**
	 * A date of birth must parse, be in the past, and be plausible.
	 *
	 * @param string $value Y-m-d date.
	 */
	public static function is_valid_dob( string $value ): bool {
		$value = trim( $value );

		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches ) ) {
			return false;
		}

		if ( ! checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] ) ) {
			return false;
		}

		$year = (int) $matches[1];
		$now  = (int) gmdate( 'Y' );

		if ( $year < ( $now - 120 ) ) {
			return false;
		}

		return strtotime( $value . ' 00:00:00 UTC' ) < time();
	}

	/**
	 * Whether an eMed error code represents a permanent failure.
	 *
	 * @param string $code Error code.
	 */
	public static function is_permanent( string $code ): bool {
		return in_array(
			$code,
			array(
				Api_Client::ERR_AUTH_FAILED,
				Api_Client::ERR_FORBIDDEN,
				Api_Client::ERR_NOT_CONFIGURED,
				Api_Client::ERR_PAYLOAD_TOO_LARGE,
				self::ERR_DISABLED,
				self::ERR_NOT_PAID,
				self::ERR_NO_ITEMS,
				self::ERR_INVALID_PATIENT,
				self::ERR_INVALID_DOB,
				self::ERR_INVALID_EMAIL,
				self::ERR_INVALID_ADDRESS,
				self::ERR_MISSING_DRUG,
				self::ERR_INVALID_DRUG,
				self::ERR_MISSING_PRESCRIBER,
				self::ERR_ALREADY_SUBMITTED,
			),
			true
		);
	}
}
