<?php
/**
 * Medical intake field registry.
 *
 * Every field can be enabled/disabled and required/optional independently,
 * because no two clinics collect the same set.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

defined( 'ABSPATH' ) || exit;

/**
 * Intake_Fields.
 */
class Intake_Fields {

	public const TYPE_DATE     = 'date';
	public const TYPE_TEXT     = 'text';
	public const TYPE_TEXTAREA = 'textarea';
	public const TYPE_SELECT   = 'select';
	public const TYPE_CONSENT  = 'consent';
	public const TYPE_IMAGE    = 'image';
	public const TYPE_FILES    = 'files';
	public const TYPE_QUESTIONS = 'questions';

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Field definitions, keyed by field id.
	 *
	 * `payload` names the eMed request field the value maps to.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function definitions(): array {
		$fields = array(
			'dob'                  => array(
				'label'       => __( 'Date of birth', 'woocommerce-emedical-integration' ),
				'type'        => self::TYPE_DATE,
				'payload'     => 'DateOfBirth',
				'description' => __( 'Used by the prescriber to confirm identity and eligibility.', 'woocommerce-emedical-integration' ),
			),
			'sex'                  => array(
				'label'   => __( 'Sex', 'woocommerce-emedical-integration' ),
				'type'    => self::TYPE_SELECT,
				'payload' => 'Sex',
				'options' => array(
					'Male'   => __( 'Male', 'woocommerce-emedical-integration' ),
					'Female' => __( 'Female', 'woocommerce-emedical-integration' ),
					'Other'  => __( 'Other / prefer to self-describe', 'woocommerce-emedical-integration' ),
				),
			),
			'height'               => array(
				'label'       => __( 'Height', 'woocommerce-emedical-integration' ),
				'type'        => self::TYPE_TEXT,
				'payload'     => 'Height',
				'placeholder' => __( 'e.g. 74 inches or 6\'2"', 'woocommerce-emedical-integration' ),
			),
			'weight'               => array(
				'label'       => __( 'Weight', 'woocommerce-emedical-integration' ),
				'type'        => self::TYPE_TEXT,
				'payload'     => 'Weight',
				'placeholder' => __( 'e.g. 190 lbs', 'woocommerce-emedical-integration' ),
			),
			'allergies'            => array(
				'label'       => __( 'Allergies', 'woocommerce-emedical-integration' ),
				'type'        => self::TYPE_TEXTAREA,
				'payload'     => 'Allergies',
				'placeholder' => __( 'Enter "None" if you have no known allergies.', 'woocommerce-emedical-integration' ),
			),
			'medical_conditions'   => array(
				'label'       => __( 'Medical conditions', 'woocommerce-emedical-integration' ),
				'type'        => self::TYPE_TEXTAREA,
				'payload'     => 'MedicalConditions',
				'placeholder' => __( 'Enter "None" if this does not apply.', 'woocommerce-emedical-integration' ),
			),
			'current_medications'  => array(
				'label'       => __( 'Current medications', 'woocommerce-emedical-integration' ),
				'type'        => self::TYPE_TEXTAREA,
				'payload'     => 'CurrentMedications',
				'placeholder' => __( 'Include dose and frequency where known.', 'woocommerce-emedical-integration' ),
			),
			'drug_history_consent' => array(
				'label'   => __( 'Medication history consent', 'woocommerce-emedical-integration' ),
				'type'    => self::TYPE_CONSENT,
				'payload' => 'DrugHistoryConsent',
				'text'    => __( 'I consent to the reviewing prescriber accessing my medication history.', 'woocommerce-emedical-integration' ),
			),
			'questionnaire'        => array(
				'label'   => __( 'Medical questionnaire', 'woocommerce-emedical-integration' ),
				'type'    => self::TYPE_QUESTIONS,
				'payload' => 'Questionnaire',
			),
			'id_photo'             => array(
				'label'       => __( 'Photo ID', 'woocommerce-emedical-integration' ),
				'type'        => self::TYPE_IMAGE,
				'payload'     => 'IdJpg',
				'mimes'       => array( 'image/jpeg', 'image/png' ),
				'description' => __( 'A clear photo of a government-issued ID.', 'woocommerce-emedical-integration' ),
			),
			'full_body_photo'      => array(
				'label'   => __( 'Full-body photo', 'woocommerce-emedical-integration' ),
				'type'    => self::TYPE_IMAGE,
				'payload' => 'FullBodyJpg',
				'mimes'   => array( 'image/jpeg', 'image/png' ),
			),
			'attachments'          => array(
				'label'    => __( 'Additional documents', 'woocommerce-emedical-integration' ),
				'type'     => self::TYPE_FILES,
				'payload'  => 'Attachments',
				'mimes'    => array( 'image/jpeg', 'image/png', 'application/pdf' ),
				'multiple' => true,
			),
		);

		/**
		 * Filter the medical intake field registry.
		 *
		 * @param array $fields Field definitions keyed by id.
		 */
		$fields = apply_filters( 'wc_emed_intake_fields', $fields );

		return is_array( $fields ) ? $fields : array();
	}

	/**
	 * Default enabled/required configuration.
	 *
	 * Conservative: identity and consent on, imaging off until a clinic asks.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function default_config(): array {
		return array(
			'dob'                  => array(
				'enabled'  => 'yes',
				'required' => 'yes',
			),
			'sex'                  => array(
				'enabled'  => 'yes',
				'required' => 'yes',
			),
			'height'               => array(
				'enabled'  => 'yes',
				'required' => 'no',
			),
			'weight'               => array(
				'enabled'  => 'yes',
				'required' => 'no',
			),
			'allergies'            => array(
				'enabled'  => 'yes',
				'required' => 'no',
			),
			'medical_conditions'   => array(
				'enabled'  => 'yes',
				'required' => 'no',
			),
			'current_medications'  => array(
				'enabled'  => 'yes',
				'required' => 'no',
			),
			'drug_history_consent' => array(
				'enabled'  => 'yes',
				'required' => 'yes',
			),
			'questionnaire'        => array(
				'enabled'  => 'no',
				'required' => 'no',
			),
			'id_photo'             => array(
				'enabled'  => 'no',
				'required' => 'no',
			),
			'full_body_photo'      => array(
				'enabled'  => 'no',
				'required' => 'no',
			),
			'attachments'          => array(
				'enabled'  => 'no',
				'required' => 'no',
			),
		);
	}

	/**
	 * Stored per-field configuration merged over defaults.
	 *
	 * @return array<string,array<string,string>>
	 */
	public function config(): array {
		$stored = $this->settings->get( 'intake_fields', array() );
		$stored = is_array( $stored ) ? $stored : array();

		$config = self::default_config();

		foreach ( $this->definitions() as $id => $definition ) {
			$config[ $id ] = array(
				'enabled'  => isset( $stored[ $id ]['enabled'] ) && 'yes' === $stored[ $id ]['enabled'] ? 'yes' : 'no',
				'required' => isset( $stored[ $id ]['required'] ) && 'yes' === $stored[ $id ]['required'] ? 'yes' : 'no',
			);

			if ( ! isset( $stored[ $id ] ) && isset( self::default_config()[ $id ] ) ) {
				$config[ $id ] = self::default_config()[ $id ];
			}
		}

		return $config;
	}

	/**
	 * Definitions for the fields an administrator has enabled.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function enabled(): array {
		$config  = $this->config();
		$enabled = array();

		foreach ( $this->definitions() as $id => $definition ) {
			if ( isset( $config[ $id ]['enabled'] ) && 'yes' === $config[ $id ]['enabled'] ) {
				$definition['required'] = isset( $config[ $id ]['required'] ) && 'yes' === $config[ $id ]['required'];
				$definition['id']       = $id;
				$enabled[ $id ]         = $definition;
			}
		}

		// A questionnaire with no configured questions is nothing to ask.
		if ( isset( $enabled['questionnaire'] ) && array() === $this->questions() ) {
			unset( $enabled['questionnaire'] );
		}

		return $enabled;
	}

	/**
	 * Ids of enabled fields that are also required.
	 *
	 * @return string[]
	 */
	public function required_ids(): array {
		$ids = array();

		foreach ( $this->enabled() as $id => $definition ) {
			if ( ! empty( $definition['required'] ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Whether any intake field is enabled at all.
	 */
	public function has_enabled_fields(): bool {
		return array() !== $this->enabled();
	}

	/**
	 * Configured questionnaire questions.
	 *
	 * @return string[]
	 */
	public function questions(): array {
		$questions = $this->settings->get( 'questionnaire', array() );
		$questions = is_array( $questions ) ? $questions : array();

		$clean = array();

		foreach ( $questions as $question ) {
			$question = trim( (string) $question );
			if ( '' !== $question ) {
				$clean[] = $question;
			}
		}

		return $clean;
	}
}
