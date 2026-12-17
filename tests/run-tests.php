<?php
/**
 * Unit tests for the WooCommerce eMedical Health Integration.
 *
 * Run with:  php tests/run-tests.php
 *
 * External HTTP is mocked; no real patient data and no network access is used.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

require_once __DIR__ . '/bootstrap.php';

use WCEMed\Api_Client;
use WCEMed\Intake_Fields;
use WCEMed\Logger;
use WCEMed\Order_Meta;
use WCEMed\Patient;
use WCEMed\Payload_Builder;
use WCEMed\Product_Mapping;
use WCEMed\Redactor;
use WCEMed\Settings;
use WCEMed\Validator;
use WCEMed\Webhook_Controller;
use WCEMed\Webhook_Signature;

$GLOBALS['wc_emed_tests_passed'] = 0;
$GLOBALS['wc_emed_tests_failed'] = array();
$GLOBALS['wc_emed_current_test'] = '';

/**
 * Run one named test.
 *
 * @param string   $name Test name.
 * @param callable $body Test body.
 */
function test( string $name, callable $body ): void {
	$GLOBALS['wc_emed_current_test'] = $name;

	try {
		$body();
	} catch ( Throwable $e ) {
		$GLOBALS['wc_emed_tests_failed'][] = $name . ' — threw ' . get_class( $e ) . ': ' . $e->getMessage();
	}
}

/**
 * Assert a condition.
 *
 * @param bool   $condition Condition.
 * @param string $message   Description.
 */
function ok( bool $condition, string $message ): void {
	if ( $condition ) {
		++$GLOBALS['wc_emed_tests_passed'];
		return;
	}

	$GLOBALS['wc_emed_tests_failed'][] = $GLOBALS['wc_emed_current_test'] . ' — ' . $message;
}

/**
 * Assert equality.
 *
 * @param mixed  $expected Expected.
 * @param mixed  $actual   Actual.
 * @param string $message  Description.
 */
function is_same( $expected, $actual, string $message ): void {
	ok(
		$expected === $actual,
		$message . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')'
	);
}

/**
 * Configure the plugin settings for a test.
 *
 * @param array<string,mixed> $overrides Overrides.
 */
function configure( array $overrides = array() ): Settings {
	$GLOBALS['wc_emed_test_options']['wc_emed_settings'] = array_merge(
		Settings::defaults(),
		array(
			'enabled'      => 'yes',
			'api_username' => 'clinic_api',
			'api_password' => 's3cr3t-p4ss',
			'clinic_name'  => 'Test Clinic',
		),
		$overrides
	);

	return new Settings();
}

/**
 * Set the canned HTTP response.
 *
 * @param mixed $response Array or WP_Error.
 */
function respond_with( $response ): void {
	$GLOBALS['wc_emed_test_response'] = $response;
	$GLOBALS['wc_emed_test_requests'] = array();
}

/**
 * The most recent captured request.
 *
 * @return array<string,mixed>
 */
function last_request(): array {
	$requests = $GLOBALS['wc_emed_test_requests'];

	return array() === $requests ? array() : end( $requests );
}

/* =========================================================================
 * 1. Authentication headers
 * ====================================================================== */

test(
	'Basic auth and Customer headers are built exactly as documented',
	static function () {
		$settings = configure();
		$api      = new Api_Client( $settings, new Logger( $settings ) );

		respond_with(
			array(
				'code' => 200,
				'body' => '{"authenticated":true,"account":"clinic_api","clinic":"Test Clinic"}',
			)
		);

		$result = $api->ping();

		ok( is_array( $result ), 'ping() returns an array on success' );
		is_same( true, $result['authenticated'] ?? null, 'ping() decodes the response body' );

		$request = last_request();
		$headers = $request['args']['headers'] ?? array();

		is_same(
			'Basic ' . base64_encode( 'clinic_api:s3cr3t-p4ss' ),
			$headers['Authorization'] ?? '',
			'Authorization is Basic base64(username:password)'
		);

		is_same(
			base64_encode( 'Test Clinic' ),
			$headers['Customer'] ?? '',
			'Customer header is the Base64-encoded clinic name'
		);

		is_same(
			'https://emedical.health/api/public/ping',
			$request['url'] ?? '',
			'GET /ping targets the documented base URL'
		);

		is_same( 'GET', $request['args']['method'] ?? '', 'ping uses GET' );
	}
);

test(
	'Requests are refused when credentials are missing',
	static function () {
		$settings = configure(
			array(
				'api_password' => '',
				'clinic_name'  => '',
			)
		);
		$api      = new Api_Client( $settings, new Logger( $settings ) );

		$result = $api->ping();

		ok( is_wp_error( $result ), 'an unconfigured client returns WP_Error' );
		is_same( Api_Client::ERR_NOT_CONFIGURED, $result->get_error_code(), 'error code is EMED_NOT_CONFIGURED' );
	}
);

/* =========================================================================
 * 2. API error classification
 * ====================================================================== */

test(
	'HTTP 401 and 403 are permanent, never retried',
	static function () {
		$settings = configure();
		$api      = new Api_Client( $settings, new Logger( $settings ) );

		respond_with(
			array(
				'code' => 401,
				'body' => '{"error":"Authentication Required"}',
			)
		);

		$result = $api->create_visit( array( 'PatientId' => 'EMED-WP-x' ) );

		is_same( Api_Client::ERR_AUTH_FAILED, $result->get_error_code(), '401 maps to EMED_AUTH_FAILED' );
		is_same( false, Api_Client::is_retryable( $result ), '401 is not retryable' );
		ok( Validator::is_permanent( $result->get_error_code() ), '401 is classified permanent' );

		respond_with(
			array(
				'code' => 403,
				'body' => '{"error":"Visit cannot be updated"}',
			)
		);

		$result = $api->update_visit( 1000123, array( 'PatientId' => 'EMED-WP-x' ) );

		is_same( Api_Client::ERR_FORBIDDEN, $result->get_error_code(), '403 maps to EMED_FORBIDDEN' );
		is_same( false, Api_Client::is_retryable( $result ), '403 is not retryable' );
		ok(
			false !== strpos( $result->get_error_message(), 'Visit cannot be updated' ),
			'the API message is surfaced to the administrator'
		);
	}
);

test(
	'HTTP 429 is retryable and honours Retry-After',
	static function () {
		$settings = configure();
		$api      = new Api_Client( $settings, new Logger( $settings ) );

		respond_with(
			array(
				'code'    => 429,
				'body'    => '{"error":"Rate limit exceeded"}',
				'headers' => array( 'retry-after' => '42' ),
			)
		);

		$result = $api->create_visit( array( 'PatientId' => 'EMED-WP-x' ) );

		is_same( Api_Client::ERR_RATE_LIMIT, $result->get_error_code(), '429 maps to EMED_RATE_LIMIT' );
		is_same( true, Api_Client::is_retryable( $result ), '429 is retryable' );
		is_same( 42, Api_Client::retry_after( $result ), 'Retry-After is read when present' );
	}
);

test(
	'HTTP 500 is retryable and invalid JSON is rejected',
	static function () {
		$settings = configure();
		$api      = new Api_Client( $settings, new Logger( $settings ) );

		respond_with(
			array(
				'code' => 500,
				'body' => '{"error":"Internal Server Error"}',
			)
		);

		$result = $api->create_visit( array() );

		is_same( Api_Client::ERR_SERVER, $result->get_error_code(), '500 maps to EMED_SERVER_ERROR' );
		is_same( true, Api_Client::is_retryable( $result ), '500 is retryable' );

		respond_with(
			array(
				'code' => 200,
				'body' => '<html>not json</html>',
			)
		);

		$result = $api->create_visit( array() );

		is_same( Api_Client::ERR_INVALID_RESPONSE, $result->get_error_code(), 'a non-JSON 200 body is an invalid response' );
	}
);

test(
	'A timeout after transmitting a body is ambiguous, not retryable',
	static function () {
		$settings = configure();
		$api      = new Api_Client( $settings, new Logger( $settings ) );

		respond_with( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30000 milliseconds' ) );

		$post = $api->create_visit( array( 'PatientId' => 'EMED-WP-x' ) );

		is_same( Api_Client::ERR_TIMEOUT, $post->get_error_code(), 'a timeout maps to EMED_TIMEOUT' );
		is_same( true, Api_Client::is_ambiguous( $post ), 'a POST timeout is ambiguous' );
		is_same( false, Api_Client::is_retryable( $post ), 'an ambiguous POST is never auto-retried' );

		$get = $api->get_visit( 1000123 );

		is_same( false, Api_Client::is_ambiguous( $get ), 'a GET timeout is not ambiguous' );
		is_same( true, Api_Client::is_retryable( $get ), 'a GET timeout is retryable' );
	}
);

test(
	'An explicit retryable flag from eMedical overrides the status heuristic',
	static function () {
		$settings = configure();
		$api      = new Api_Client( $settings, new Logger( $settings ) );

		respond_with(
			array(
				'code' => 400,
				'body' => '{"error":"Error: ScriptNumber not yet assigned","reason":"script_number_not_yet_assigned","retryable":true}',
			)
		);

		$result = $api->script_refill(
			array(
				'VisitId'  => 1234567,
				'DrugName' => 'Test Kit',
				'Quantity' => 30,
			)
		);

		is_same( true, Api_Client::is_retryable( $result ), 'the documented retryable flag is honoured' );
	}
);

test(
	'A create_visit response returns the VisitId, and update_visit sends one',
	static function () {
		$settings = configure();
		$api      = new Api_Client( $settings, new Logger( $settings ) );

		respond_with(
			array(
				'code' => 200,
				'body' => '{"VisitId":1000123}',
			)
		);

		$result = $api->create_visit(
			array(
				'PatientId' => 'EMED-WP-x',
				'VisitId'   => 999,
			)
		);

		is_same( 1000123, $result['VisitId'] ?? null, 'the VisitId is decoded' );

		$body = json_decode( (string) ( last_request()['args']['body'] ?? '{}' ), true );

		ok( ! array_key_exists( 'VisitId', $body ), 'create_visit strips any VisitId so it can only create' );

		$api->update_visit( 1000123, array( 'PatientId' => 'EMED-WP-x' ) );

		$body = json_decode( (string) ( last_request()['args']['body'] ?? '{}' ), true );

		is_same( 1000123, $body['VisitId'] ?? null, 'update_visit posts the VisitId to /moct/visit' );
		is_same(
			'https://emedical.health/api/public/moct/visit',
			last_request()['url'] ?? '',
			'updates use the same documented endpoint as creates'
		);
	}
);

test(
	'An oversized payload is refused locally rather than sent',
	static function () {
		$settings = configure( array( 'max_payload_mb' => 1 ) );
		$api      = new Api_Client( $settings, new Logger( $settings ) );

		respond_with(
			array(
				'code' => 200,
				'body' => '{"VisitId":1}',
			)
		);

		$result = $api->create_visit(
			array(
				'PatientId' => 'EMED-WP-x',
				'IdJpg'     => str_repeat( 'A', 2 * MB_IN_BYTES ),
			)
		);

		is_same( Api_Client::ERR_PAYLOAD_TOO_LARGE, $result->get_error_code(), 'the payload cap is enforced' );
		is_same( 0, count( $GLOBALS['wc_emed_test_requests'] ), 'no HTTP request is made for an oversized payload' );
	}
);

/* =========================================================================
 * 3. Product mapping and payload building
 * ====================================================================== */

/**
 * Build a payload builder wired to test doubles.
 *
 * @param Settings $settings Settings.
 */
function make_builder( Settings $settings ): Payload_Builder {
	$logger = new Logger( $settings );

	return new Payload_Builder(
		$settings,
		new Product_Mapping(),
		new Patient(),
		new Intake_Fields( $settings ),
		new WCEMed\File_Store( $settings, $logger )
	);
}

/**
 * A configured eMedical product.
 *
 * @param int   $id        Product id.
 * @param array $overrides Meta overrides.
 */
function make_product( int $id, array $overrides = array() ): WC_Product {
	return new WC_Product(
		$id,
		'Semaglutide Program',
		array_merge(
			array(
				Product_Mapping::META_ENABLED       => 'yes',
				Product_Mapping::META_VISIT_TYPE    => 'Weightloss',
				Product_Mapping::META_DRUG_NAME     => 'Semaglutide',
				Product_Mapping::META_DRUG_STRENGTH => '2.5mg/mL',
				Product_Mapping::META_DRUG_QUANTITY => '3',
				Product_Mapping::META_DRUG_METRIC   => 'mL',
				Product_Mapping::META_DRUG_REFILLS  => '2',
				Product_Mapping::META_DRUG_NOTES    => 'For weight loss management',
			),
			$overrides
		)
	);
}

/**
 * An order carrying intake data and one eligible item.
 *
 * @param WC_Product $product Product.
 */
function make_order( WC_Product $product ): WC_Order {
	$order        = new WC_Order( 123 );
	$order->items = array( new WC_Order_Item_Product( $product, 1 ) );

	$order->meta[ Order_Meta::PATIENT_ID ] = 'EMED-WP-11111111-2222-4333-8444-555555555555';
	$order->meta[ Order_Meta::INTAKE ]     = array(
		'dob'                  => '1982-02-11',
		'sex'                  => 'Female',
		'height'               => '65 inches',
		'weight'               => '150 lbs',
		'allergies'            => 'Penicillin',
		'medical_conditions'   => '',
		'current_medications'  => 'None',
		'drug_history_consent' => true,
	);

	$GLOBALS['wc_emed_test_orders'][ $order->get_id() ] = $order;

	return $order;
}

test(
	'The MOCT payload uses documented field names and drops empty optionals',
	static function () {
		$settings = configure();
		$builder  = make_builder( $settings );
		$order    = make_order( make_product( 501 ) );

		$payload = $builder->build_moct_payload( $order );

		is_same( 'EMED-WP-11111111-2222-4333-8444-555555555555', $payload['PatientId'], 'PatientId is sent' );
		is_same( 'WC-123', $payload['OrderId'], 'OrderId uses the WC- reference format' );
		is_same( 'Weightloss', $payload['VisitType'], 'VisitType comes from the product mapping' );
		is_same( '1982-02-11', $payload['DateOfBirth'], 'DateOfBirth is mapped from intake' );
		is_same( 'Female', $payload['Sex'], 'Sex is mapped from intake' );
		is_same( '65 inches', $payload['Height'], 'Height is mapped from intake' );
		is_same( 'Penicillin', $payload['Allergies'], 'Allergies is mapped from intake' );
		is_same( true, $payload['DrugHistoryConsent'], 'consent is sent as an explicit boolean' );
		is_same( '123 Main Street Apt 4', $payload['Address'], 'address lines are joined' );

		ok( ! array_key_exists( 'MedicalConditions', $payload ), 'an empty optional field is omitted entirely' );
		ok( ! array_key_exists( 'PrescriptionOnly', $payload ), 'PrescriptionOnly is omitted unless configured' );
		ok( ! array_key_exists( 'IdJpg', $payload ), 'disabled upload fields are never sent' );

		is_same( 'Jane Doe', $payload['ShippingName'], 'shipping falls back to billing when absent' );
		is_same( '33128', $payload['ShippingZip'], 'shipping ZIP falls back to billing' );
	}
);

test(
	'The Drug array is built from configuration, never from cart quantity',
	static function () {
		$settings = configure();
		$builder  = make_builder( $settings );

		$order        = make_order( make_product( 502 ) );
		$order->items = array( new WC_Order_Item_Product( make_product( 502 ), 7 ) );

		$payload = $builder->build_moct_payload( $order );

		is_same( 1, count( $payload['Drug'] ), 'one Drug entry per eligible line item' );

		$drug = $payload['Drug'][0];

		is_same( 'Semaglutide', $drug['Name'], 'Drug.Name comes from the mapping' );
		is_same( '2.5mg/mL', $drug['Strength'], 'Drug.Strength comes from the mapping' );
		is_same( '3', $drug['Quantity'], 'Drug.Quantity is the configured value, not the cart quantity of 7' );
		is_same( 'mL', $drug['Metric'], 'Drug.Metric comes from the mapping' );
		is_same( 2, $drug['Refills'], 'Drug.Refills is sent as an integer' );
	}
);

test(
	'Multiple eligible treatments produce a multi-entry Drug array',
	static function () {
		$settings = configure();
		$builder  = make_builder( $settings );

		$order        = make_order( make_product( 503 ) );
		$order->items = array(
			new WC_Order_Item_Product( make_product( 503 ), 1 ),
			new WC_Order_Item_Product(
				make_product(
					504,
					array(
						Product_Mapping::META_DRUG_NAME     => 'Tirzepatide',
						Product_Mapping::META_DRUG_STRENGTH => '10mg/mL',
					)
				),
				1
			),
			// An ordinary product with no eMedical configuration.
			new WC_Order_Item_Product( new WC_Product( 505, 'T-shirt', array() ), 1 ),
		);

		$payload = $builder->build_moct_payload( $order );

		is_same( 2, count( $payload['Drug'] ), 'only eMedical-enabled items reach the Drug array' );
		is_same( 'Semaglutide', $payload['Drug'][0]['Name'], 'first treatment is mapped' );
		is_same( 'Tirzepatide', $payload['Drug'][1]['Name'], 'second treatment is mapped' );
	}
);

test(
	'Variation values override the parent product',
	static function () {
		$settings = configure();
		$mapping  = new Product_Mapping();

		make_product(
			600,
			array(
				Product_Mapping::META_DRUG_NAME     => 'Semaglutide',
				Product_Mapping::META_DRUG_QUANTITY => '3',
			)
		);

		$variation = new WC_Product(
			601,
			'Semaglutide Program — 3 month',
			array(
				Product_Mapping::META_DRUG_QUANTITY => '9',
				Product_Mapping::META_DRUG_REFILLS  => '',
			),
			'variation',
			600
		);

		$config = $mapping->config( $variation );

		is_same( 'Semaglutide', $config[ Product_Mapping::META_DRUG_NAME ], 'unset variation values inherit the parent' );
		is_same( '9', $config[ Product_Mapping::META_DRUG_QUANTITY ], 'a set variation value overrides the parent' );
		is_same( '2', $config[ Product_Mapping::META_DRUG_REFILLS ], 'an empty variation value falls back to the parent' );
		is_same( true, $mapping->is_enabled( $variation ), 'enablement is inherited from the parent' );
	}
);

test(
	'PrescriptionOnly and test mode behave as documented',
	static function () {
		$settings = configure( array( 'test_mode' => 'yes' ) );
		$builder  = make_builder( $settings );

		$order = make_order( make_product( 700, array( Product_Mapping::META_PRESCRIPTION_ONLY => 'yes' ) ) );

		$payload = $builder->build_moct_payload( $order );

		is_same( true, $payload['PrescriptionOnly'], 'PrescriptionOnly is sent when a product is flagged' );
		is_same( 'Test', $payload['FirstName'], 'test mode sends FirstName "Test" as eMedical documents' );
	}
);

test(
	'The questionnaire is encoded as the documented Q1/A1 object',
	static function () {
		$settings = configure(
			array(
				'questionnaire' => array( 'Are you healthy?', 'Do you smoke?' ),
				'intake_fields' => array_merge(
					Intake_Fields::default_config(),
					array(
						'questionnaire' => array(
							'enabled'  => 'yes',
							'required' => 'no',
						),
					)
				),
			)
		);

		$builder = make_builder( $settings );
		$order   = make_order( make_product( 800 ) );

		$order->meta[ Order_Meta::INTAKE ]['questionnaire'] = array( 'Yes', 'No' );

		$payload = $builder->build_moct_payload( $order );

		ok( isset( $payload['Questionnaire'][0] ), 'Questionnaire is an array containing one object' );

		$object = $payload['Questionnaire'][0];

		is_same( 'Are you healthy?', $object['Q1'], 'Q1 is the first question' );
		is_same( 'Yes', $object['A1'], 'A1 is the first answer' );
		is_same( 'Do you smoke?', $object['Q2'], 'Q2 is the second question' );
		is_same( 'No', $object['A2'], 'A2 is the second answer' );
	}
);

test(
	'The order reference and patient id are filterable',
	static function () {
		$settings = configure();
		$builder  = make_builder( $settings );
		$order    = make_order( make_product( 900 ) );

		add_filter( 'wc_emed_order_reference', static fn( $ref, $o ) => 'CLINIC-' . $o->get_id(), 10, 2 );
		add_filter( 'wc_emed_patient_id', static fn( $id ) => 'CUSTOM-' . $id, 10, 2 );

		$payload = $builder->build_moct_payload( $order );

		is_same( 'CLINIC-123', $payload['OrderId'], 'wc_emed_order_reference is applied' );
		ok( 0 === strpos( $payload['PatientId'], 'CUSTOM-' ), 'wc_emed_patient_id is applied' );

		wc_emed_test_reset_hook( 'wc_emed_order_reference' );
		wc_emed_test_reset_hook( 'wc_emed_patient_id' );
	}
);

test(
	'A registered customer keeps one stable PatientId',
	static function () {
		$patient = new Patient();

		$first  = $patient->mint();
		$second = $patient->mint();

		ok( 1 === preg_match( '/^EMED-WP-[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first ), 'minted ids use the EMED-WP-{uuid4} format' );
		ok( $first !== $second, 'each mint produces a distinct identifier' );

		// An order that already carries an identifier never mints a new one.
		$order                                 = new WC_Order( 321 );
		$order->meta[ Order_Meta::PATIENT_ID ] = 'EMED-WP-stable';

		is_same( 'EMED-WP-stable', $patient->get_for_order( $order ), 'an existing PatientId is reused' );
		is_same( 'EMED-WP-stable', $patient->get_for_order( $order ), 'and stays stable across repeat submissions' );
	}
);

/* =========================================================================
 * 4. Validation
 * ====================================================================== */

test(
	'Date-of-birth validation rejects malformed, future and implausible dates',
	static function () {
		is_same( true, Validator::is_valid_dob( '1982-02-11' ), 'a valid past date passes' );
		is_same( false, Validator::is_valid_dob( '02/11/1982' ), 'a non ISO format is rejected' );
		is_same( false, Validator::is_valid_dob( '1982-02-30' ), 'an impossible calendar date is rejected' );
		is_same( false, Validator::is_valid_dob( gmdate( 'Y-m-d', time() + 86400 ) ), 'a future date is rejected' );
		is_same( false, Validator::is_valid_dob( '1820-01-01' ), 'an implausibly old date is rejected' );
		is_same( false, Validator::is_valid_dob( '' ), 'an empty value is rejected' );
	}
);

test(
	'Required intake fields are enforced before submission',
	static function () {
		$settings  = configure();
		$fields    = new Intake_Fields( $settings );
		$validator = new Validator( $settings, new Product_Mapping(), $fields );

		$order = make_order( make_product( 1000 ) );

		is_same( true, $validator->validate_intake( $order ), 'a complete intake validates' );

		unset( $order->meta[ Order_Meta::INTAKE ]['dob'] );

		$result = $validator->validate_intake( $order );

		ok( is_wp_error( $result ), 'a missing required field fails validation' );
		is_same( Validator::ERR_MISSING_INTAKE, $result->get_error_code(), 'the error code is EMED_MISSING_INTAKE' );

		$data = $result->get_error_data();

		ok( in_array( 'Date of birth', $data['missing'] ?? array(), true ), 'the missing field is named for the admin' );

		// A required consent must be explicitly true, not merely present.
		$order->meta[ Order_Meta::INTAKE ]['dob']                  = '1982-02-11';
		$order->meta[ Order_Meta::INTAKE ]['drug_history_consent'] = false;

		$result = $validator->validate_intake( $order );

		ok( is_wp_error( $result ), 'an unchecked required consent fails validation' );
	}
);

test(
	'Drug configuration is validated before anything is transmitted',
	static function () {
		$settings  = configure();
		$validator = new Validator( $settings, new Product_Mapping(), new Intake_Fields( $settings ) );

		$order = make_order( make_product( 1100 ) );

		is_same( true, $validator->validate_drug_config( $order ), 'a complete mapping validates' );

		$order->items = array(
			new WC_Order_Item_Product( make_product( 1101, array( Product_Mapping::META_DRUG_NAME => '' ) ), 1 ),
		);

		$result = $validator->validate_drug_config( $order );

		is_same( Validator::ERR_MISSING_DRUG, $result->get_error_code(), 'a missing drug name is caught' );

		$order->items = array(
			new WC_Order_Item_Product( make_product( 1102, array( Product_Mapping::META_DRUG_REFILLS => '2.5' ) ), 1 ),
		);

		$result = $validator->validate_drug_config( $order );

		is_same( Validator::ERR_INVALID_DRUG, $result->get_error_code(), 'a non-integer Refills value is caught' );

		$order->items = array(
			new WC_Order_Item_Product( make_product( 1103, array( Product_Mapping::META_DRUG_QUANTITY => '-4' ) ), 1 ),
		);

		$result = $validator->validate_drug_config( $order );

		is_same( Validator::ERR_INVALID_DRUG, $result->get_error_code(), 'a negative quantity is caught' );
	}
);

test(
	'External Prescription mode refuses to invent prescriber credentials',
	static function () {
		$settings  = configure( array( 'integration_mode' => Settings::MODE_EXTERNAL ) );
		$validator = new Validator( $settings, new Product_Mapping(), new Intake_Fields( $settings ) );

		$result = $validator->validate_prescriber();

		is_same( Validator::ERR_MISSING_PRESCRIBER, $result->get_error_code(), 'an unconfigured prescriber blocks submission' );

		$settings = configure(
			array(
				'integration_mode' => Settings::MODE_EXTERNAL,
				'prescriber'       => array(
					'first_name'    => 'Maria',
					'middle_name'   => '',
					'last_name'     => 'Johnson',
					'phone'         => '555-555-5555',
					'address'       => '456 Medical Plaza',
					'city'          => 'Miami',
					'state'         => 'FL',
					'zip'           => '33148',
					'npi'           => '12345',
					'dea'           => '',
					'signature_jpg' => 'abcdef12/' . str_repeat( 'a', 32 ) . '.jpg',
				),
			)
		);

		$validator = new Validator( $settings, new Product_Mapping(), new Intake_Fields( $settings ) );
		$result    = $validator->validate_prescriber();

		is_same( Validator::ERR_MISSING_PRESCRIBER, $result->get_error_code(), 'a malformed NPI is rejected' );
	}
);

test(
	'An already-submitted order is never sent twice',
	static function () {
		$settings  = configure();
		$validator = new Validator( $settings, new Product_Mapping(), new Intake_Fields( $settings ) );

		$order                               = make_order( make_product( 1200 ) );
		$order->meta[ Order_Meta::VISIT_ID ] = '1000123';

		$result = $validator->validate_order( $order );

		is_same( Validator::ERR_ALREADY_SUBMITTED, $result->get_error_code(), 'a stored VisitId blocks resubmission' );
		ok( Validator::is_permanent( $result->get_error_code() ), 'EMED_ALREADY_SUBMITTED is permanent' );
	}
);

test(
	'An unpaid order is not submitted unless an administrator overrides',
	static function () {
		$settings  = configure();
		$validator = new Validator( $settings, new Product_Mapping(), new Intake_Fields( $settings ) );

		$order       = make_order( make_product( 1300 ) );
		$order->paid = false;

		$result = $validator->validate_order( $order, true );

		is_same( Validator::ERR_NOT_PAID, $result->get_error_code(), 'an unpaid order is refused by default' );
		is_same( true, $validator->validate_order( $order, false ), 'the admin override bypasses the payment check only' );
	}
);

/* =========================================================================
 * 5. Webhook signature verification
 * ====================================================================== */

test(
	'A correctly signed webhook is accepted',
	static function () {
		$secret = 'whsec_test_secret';
		$body   = '{"event_id":"550e8400-e29b-41d4-a716-446655440000","event_type":"moct.visit.status_changed","data":{"VisitId":1000123}}';
		$now    = time();
		$header = Webhook_Signature::sign( $body, $secret, $now );

		is_same( true, Webhook_Signature::verify( $body, $header, $secret, $now ), 'a valid signature verifies' );

		$parsed = Webhook_Signature::parse( $header );

		is_same( $now, $parsed['t'], 'the timestamp is parsed from the header' );
		ok( 1 === preg_match( '/^[0-9a-f]{64}$/', $parsed['v1'] ), 'v1 is a hex SHA-256 digest' );

		// The digest must be over "t.body", exactly as documented.
		is_same(
			hash_hmac( 'sha256', $now . '.' . $body, $secret ),
			$parsed['v1'],
			'the digest is HMAC_SHA256(secret, t + "." + raw body)'
		);
	}
);

test(
	'A tampered body or wrong secret is rejected',
	static function () {
		$secret = 'whsec_test_secret';
		$body   = '{"event_id":"a","event_type":"moct.visit.created","data":{"VisitId":1}}';
		$now    = time();
		$header = Webhook_Signature::sign( $body, $secret, $now );

		$tampered = str_replace( '"VisitId":1', '"VisitId":999', $body );
		$result   = Webhook_Signature::verify( $tampered, $header, $secret, $now );

		is_same( Webhook_Signature::ERR_SIGNATURE, $result->get_error_code(), 'a modified body fails verification' );

		$result = Webhook_Signature::verify( $body, $header, 'wrong_secret', $now );

		is_same( Webhook_Signature::ERR_SIGNATURE, $result->get_error_code(), 'the wrong secret fails verification' );
	}
);

test(
	'Re-encoding the JSON before verifying would break the signature',
	static function () {
		$secret = 'whsec_test_secret';
		$body   = "{\n  \"event_id\": \"a\",\n  \"event_type\": \"moct.visit.created\"\n}";
		$now    = time();
		$header = Webhook_Signature::sign( $body, $secret, $now );

		is_same( true, Webhook_Signature::verify( $body, $header, $secret, $now ), 'the raw body verifies' );

		$reencoded = (string) json_encode( json_decode( $body, true ) );
		$result    = Webhook_Signature::verify( $reencoded, $header, $secret, $now );

		is_same(
			Webhook_Signature::ERR_SIGNATURE,
			$result->get_error_code(),
			'a re-encoded body does not verify — this is why the raw body is used'
		);
	}
);

test(
	'Stale and future timestamps are rejected (replay protection)',
	static function () {
		$secret = 'whsec_test_secret';
		$body   = '{"event_id":"a","event_type":"moct.visit.created"}';
		$now    = time();

		$old    = Webhook_Signature::sign( $body, $secret, $now - 301 );
		$result = Webhook_Signature::verify( $body, $old, $secret, $now );

		is_same( Webhook_Signature::ERR_STALE, $result->get_error_code(), 'a delivery older than 300 seconds is rejected' );

		$edge = Webhook_Signature::sign( $body, $secret, $now - 299 );

		is_same( true, Webhook_Signature::verify( $body, $edge, $secret, $now ), 'a delivery inside the window is accepted' );

		$future = Webhook_Signature::sign( $body, $secret, $now + 400 );
		$result = Webhook_Signature::verify( $body, $future, $secret, $now );

		is_same( Webhook_Signature::ERR_STALE, $result->get_error_code(), 'a far-future timestamp is rejected' );
	}
);

test(
	'Malformed headers and a missing secret are rejected before processing',
	static function () {
		$body = '{"event_id":"a"}';

		$result = Webhook_Signature::verify( $body, 'garbage', 'secret' );
		is_same( Webhook_Signature::ERR_MALFORMED, $result->get_error_code(), 'a malformed header is rejected' );

		$result = Webhook_Signature::verify( $body, '', 'secret' );
		is_same( Webhook_Signature::ERR_MALFORMED, $result->get_error_code(), 'a missing header is rejected' );

		$result = Webhook_Signature::verify( $body, Webhook_Signature::sign( $body, 'secret' ), '' );
		is_same( Webhook_Signature::ERR_NO_SECRET, $result->get_error_code(), 'no configured secret means no processing' );
	}
);

/* =========================================================================
 * 6. Webhook routing
 * ====================================================================== */

test(
	'Visit ids are extracted from every documented envelope shape',
	static function () {
		is_same(
			'1000123',
			Webhook_Controller::extract_visit_id(
				array(
					'event_type' => 'moct.visit.status_changed',
					'data'       => array( 'VisitId' => 1000123 ),
				)
			),
			'MOCT events use data.VisitId'
		);

		is_same(
			'1000931',
			Webhook_Controller::extract_visit_id(
				array(
					'event_type' => 'moct.visit.created',
					'data'       => array( 'OrderId' => 1000931 ),
				)
			),
			'External Prescription orders reuse the returned OrderId as the VisitId'
		);

		is_same(
			'1000123',
			Webhook_Controller::extract_visit_id(
				array(
					'event_type' => 'pharmacy.script.status_changed',
					'data'       => array(),
					'change'     => array( 'visit_id' => 1000123 ),
				)
			),
			'clinic-wide pharmacy events carry change.visit_id'
		);

		is_same(
			'',
			Webhook_Controller::extract_visit_id( array( 'event_type' => 'something.new' ) ),
			'an unrecognised envelope yields no visit id rather than an error'
		);
	}
);

/* =========================================================================
 * 7. Redaction
 * ====================================================================== */

test(
	'Secrets and PHI never survive redaction',
	static function () {
		$redacted = Redactor::redact(
			array(
				'PatientId'          => 'EMED-WP-1',
				'FirstName'          => 'Jane',
				'Email'              => 'jane@example.test',
				'Allergies'          => 'Penicillin',
				'IdJpg'              => str_repeat( 'A', 4096 ),
				'DateOfBirth'        => '1982-02-11',
				'password'           => 'hunter2',
				'webhook_secret'     => 'whsec_abc',
				'Attachments'        => array( array( 'FileName' => 'x.pdf' ) ),
				'nested'             => array( 'Authorization' => 'Basic abcdef' ),
			)
		);

		is_same( 'EMED-WP-1', $redacted['PatientId'], 'a non-identifying integration key is kept for support' );
		is_same( '***present***', $redacted['FirstName'], 'names are reduced to a presence flag' );
		is_same( '***present***', $redacted['Email'], 'emails are reduced to a presence flag' );
		is_same( Redactor::MASK, $redacted['password'], 'passwords are masked' );
		is_same( Redactor::MASK, $redacted['webhook_secret'], 'the webhook secret is masked' );
		is_same( Redactor::MASK, $redacted['nested']['Authorization'], 'nested credentials are masked' );

		ok( false === strpos( (string) $redacted['IdJpg'], 'AAAA' ), 'a base64 image never reaches a log' );
		ok( false !== strpos( (string) $redacted['Allergies'], 'redacted' ), 'clinical free text is redacted' );
		ok( false !== strpos( (string) $redacted['DateOfBirth'], 'redacted' ), 'date of birth is redacted' );
		ok( false !== strpos( (string) $redacted['Attachments'], 'redacted' ), 'attachment arrays are summarised' );

		$json = Redactor::to_json( array( 'api_password' => 'hunter2' ) );

		ok( false === strpos( $json, 'hunter2' ), 'the JSON log form contains no credential' );
	}
);

test(
	'Free-text error messages are scrubbed before display',
	static function () {
		$message = Redactor::message( 'Failed: Authorization Basic YWJjOmRlZg== and blob ' . str_repeat( 'Q', 80 ) );

		ok( false === strpos( $message, 'YWJjOmRlZg==' ), 'a credential inside a message is removed' );
		ok( false !== strpos( $message, '[blob]' ), 'a long base64 run is replaced' );

		$long = Redactor::message( str_repeat( 'detail ', 300 ), 100 );

		is_same( 100, strlen( $long ), 'messages are truncated to the requested length' );

		// A long unbroken token is itself treated as a possible blob.
		is_same( '[blob]', Redactor::message( str_repeat( 'x', 200 ) ), 'an unbroken 200-character token is treated as a blob' );
	}
);

test(
	'HTTP request args are logged without credentials',
	static function () {
		$safe = Redactor::request_args(
			array(
				'body'    => '{"PatientId":"EMED-WP-1"}',
				'headers' => array(
					'Authorization' => 'Basic abcdef',
					'Customer'      => 'VGVzdCBDbGluaWM=',
					'Accept'        => 'application/json',
				),
			)
		);

		ok( ! array_key_exists( 'body', $safe ), 'the request body is never logged' );
		is_same( Redactor::MASK, $safe['headers']['Authorization'], 'the Authorization header is masked' );
		is_same( Redactor::MASK, $safe['headers']['Customer'], 'the Customer header is masked' );
		is_same( 'application/json', $safe['headers']['Accept'], 'harmless headers are preserved' );
	}
);

/* =========================================================================
 * 8. Order state
 * ====================================================================== */

test(
	'State transitions are recorded and capped, with no PHI',
	static function () {
		$order = new WC_Order( 999 );

		for ( $i = 0; $i < 25; $i++ ) {
			Order_Meta::set_state( $order, Order_Meta::STATE_RETRYING, 'attempt ' . $i );
		}

		$history = $order->get_meta( Order_Meta::STATE_HISTORY );

		is_same( 20, count( $history ), 'the history is capped at 20 entries' );
		is_same( 'attempt 24', $history[19]['note'], 'the newest entry is kept' );
		is_same( Order_Meta::STATE_RETRYING, Order_Meta::state( $order ), 'the current state is readable' );

		Order_Meta::set_state( $order, Order_Meta::STATE_SENT, 'created' );

		is_same( 'Sent', Order_Meta::state_label( Order_Meta::state( $order ) ), 'states have human labels' );
		ok( '' !== (string) $order->get_meta( Order_Meta::SYNC_DATE ), 'a transition timestamps the order' );
	}
);

test(
	'Visit id storage is shared by both integration modes',
	static function () {
		$order = new WC_Order( 998 );

		is_same( '', Order_Meta::visit_id( $order ), 'an unsent order has no visit id' );

		$order->update_meta_data( Order_Meta::VISIT_ID, ' 1000931 ' );

		is_same( '1000931', Order_Meta::visit_id( $order ), 'the visit id is trimmed on read' );
	}
);

/* =========================================================================
 * 9. Payload hygiene
 * ====================================================================== */

test(
	'prune() drops empty values but keeps false and zero',
	static function () {
		$pruned = Payload_Builder::prune(
			array(
				'A' => 'value',
				'B' => '',
				'C' => '   ',
				'D' => null,
				'E' => array(),
				'F' => false,
				'G' => 0,
				'H' => array( 'x' ),
			)
		);

		is_same( array( 'A', 'F', 'G', 'H' ), array_keys( $pruned ), 'only meaningless values are removed' );
	}
);

/* =========================================================================
 * 10. Gravity Forms bridge
 * ====================================================================== */

/**
 * A Gravity Forms field double.
 *
 * @param string|int $id     Field id.
 * @param string     $type   Field type.
 * @param string     $format Date format, for date fields.
 */
function gf_field( $id, string $type = 'text', string $format = '' ): stdClass {
	$field       = new stdClass();
	$field->id   = $id;
	$field->type = $type;

	if ( '' !== $format ) {
		$field->dateFormat = $format; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	return $field;
}

test(
	'Gravity Forms consent values are read as explicit booleans',
	static function () {
		is_same( true, WCEMed\Gravity_Forms::to_bool( '1' ), 'a checked box is true' );
		is_same( true, WCEMed\Gravity_Forms::to_bool( 'I consent' ), 'a choice label is true' );
		is_same( true, WCEMed\Gravity_Forms::to_bool( array( '', 'Yes' ) ), 'any checked choice in a group is true' );
		is_same( false, WCEMed\Gravity_Forms::to_bool( '' ), 'an unchecked box is false' );
		is_same( false, WCEMed\Gravity_Forms::to_bool( '0' ), 'an explicit zero is false' );
		is_same( false, WCEMed\Gravity_Forms::to_bool( 'No' ), 'an explicit no is false' );
		is_same( false, WCEMed\Gravity_Forms::to_bool( array() ), 'an empty group is false' );
	}
);

test(
	'Gravity Forms dates are normalised using the field\'s own format',
	static function () {
		is_same(
			'1982-02-11',
			WCEMed\Gravity_Forms::normalise_date( '1982-02-11' ),
			'an ISO date passes through'
		);

		is_same(
			'1982-02-11',
			WCEMed\Gravity_Forms::normalise_date( '02/11/1982', gf_field( 3, 'date', 'mdy' ) ),
			'an mdy field is read month-first'
		);

		is_same(
			'1982-11-02',
			WCEMed\Gravity_Forms::normalise_date( '02/11/1982', gf_field( 3, 'date', 'dmy' ) ),
			'a dmy field is read day-first — not silently treated as mdy'
		);

		is_same(
			'1982-02-11',
			WCEMed\Gravity_Forms::normalise_date( '1982/02/11', gf_field( 3, 'date', 'ymd' ) ),
			'a ymd field is read year-first'
		);

		is_same( '', WCEMed\Gravity_Forms::normalise_date( 'not a date' ), 'unparseable input yields nothing' );
		is_same( '', WCEMed\Gravity_Forms::normalise_date( '02/30/1982', gf_field( 3, 'date', 'mdy' ) ), 'an impossible date is rejected' );
		is_same( '', WCEMed\Gravity_Forms::normalise_date( '' ), 'an empty value yields nothing' );
	}
);

test(
	'Entry upload values are normalised, and paths outside uploads are refused',
	static function () {
		$uploads = wp_get_upload_dir();

		is_same(
			array( 'https://example.test/uploads/gravity_forms/1-abc/2026/09/id.jpg' ),
			WCEMed\Gravity_Forms::upload_urls( 'https://example.test/uploads/gravity_forms/1-abc/2026/09/id.jpg' ),
			'a single upload is wrapped in an array'
		);

		is_same(
			2,
			count( WCEMed\Gravity_Forms::upload_urls( '["https://example.test/uploads/a.jpg","https://example.test/uploads/b.pdf"]' ) ),
			'a multi-file JSON value is decoded'
		);

		is_same( array(), WCEMed\Gravity_Forms::upload_urls( '' ), 'an empty value yields no urls' );

		// A real file inside the uploads directory resolves.
		$dir = $uploads['basedir'] . '/gf-test';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/sample.txt', 'x' );

		ok(
			'' !== WCEMed\Gravity_Forms::url_to_path( 'https://example.test/uploads/gf-test/sample.txt' ),
			'a file inside the uploads directory resolves to a path'
		);

		ok(
			'' !== WCEMed\Gravity_Forms::url_to_path( 'http://example.test/uploads/gf-test/sample.txt' ),
			'the scheme is ignored when matching the uploads base url'
		);

		is_same(
			'',
			WCEMed\Gravity_Forms::url_to_path( 'https://example.test/uploads/../../wp-config.php' ),
			'a traversal attempt is refused'
		);

		is_same(
			'',
			WCEMed\Gravity_Forms::url_to_path( 'https://evil.test/uploads/gf-test/sample.txt' ),
			'a url outside the uploads directory is refused'
		);

		is_same( '', WCEMed\Gravity_Forms::url_to_path( '' ), 'an empty url is refused' );

		@unlink( $dir . '/sample.txt' );
		@rmdir( $dir );
	}
);

test(
	'A Gravity Forms entry maps onto the plugin\'s intake array',
	static function () {
		$settings = configure(
			array(
				'gf_enabled'    => 'yes',
				'gf_form_id'    => 7,
				'questionnaire' => array( 'Are you healthy?', 'Do you smoke?' ),
				'intake_fields' => array_merge(
					Intake_Fields::default_config(),
					array(
						'questionnaire' => array(
							'enabled'  => 'yes',
							'required' => 'no',
						),
					)
				),
				'gf_field_map'  => array(
					'dob'                  => '3',
					'sex'                  => '4',
					'height'               => '5',
					'weight'               => '6',
					'allergies'            => '7',
					'medical_conditions'   => '8',
					'current_medications'  => '9',
					'drug_history_consent' => '10.1',
					'questionnaire.0'      => '11',
					'questionnaire.1'      => '12',
				),
			)
		);

		$fields    = new Intake_Fields( $settings );
		$logger    = new Logger( $settings );
		$files     = new WCEMed\File_Store( $settings, $logger );
		$validator = new Validator( $settings, new Product_Mapping(), $fields );
		$intake    = new WCEMed\Intake( $settings, $fields, $validator, $files, new Product_Mapping(), $logger );
		$bridge    = new WCEMed\Gravity_Forms( $settings, $intake, $fields, $files, $logger );

		$order = new WC_Order( 4242 );

		$form = array(
			'id'     => 7,
			'fields' => array(
				gf_field( 3, 'date', 'dmy' ),
				gf_field( 4, 'select' ),
				gf_field( 10, 'consent' ),
			),
		);

		$entry = array(
			'id'      => '55',
			'form_id' => '7',
			'3'       => '11/02/1982',
			'4'       => 'Female',
			'5'       => '65 inches',
			'6'       => '150 lbs',
			'7'       => 'Penicillin',
			'8'       => '',
			'9'       => 'None',
			'10.1'    => '1',
			'11'      => 'Yes',
			'12'      => 'No',
		);

		$data = $bridge->map_entry( $entry, $form, $order );

		is_same( '1982-02-11', $data['dob'], 'the date is normalised using the field\'s dmy format' );
		is_same( 'Female', $data['sex'], 'a select value maps across' );
		is_same( '65 inches', $data['height'], 'a text value maps across' );
		is_same( 'Penicillin', $data['allergies'], 'clinical free text maps across' );
		is_same( true, $data['drug_history_consent'], 'a consent input maps to an explicit boolean' );
		is_same( array( 0 => 'Yes', 1 => 'No' ), $data['questionnaire'], 'questionnaire answers map by index' );

		ok( ! isset( $data['medical_conditions'] ) || '' === $data['medical_conditions'], 'an empty answer is not invented' );

		// The mapped result must satisfy the plugin's own validator.
		$order->meta[ Order_Meta::INTAKE ] = $data;

		is_same( true, $validator->validate_intake( $order ), 'a mapped entry passes the normal intake validation' );
	}
);

test(
	'An unmapped or unchecked required field still blocks submission',
	static function () {
		$settings = configure(
			array(
				'gf_enabled'   => 'yes',
				'gf_form_id'   => 7,
				// Date of birth is deliberately left unmapped.
				'gf_field_map' => array(
					'sex'                  => '4',
					'drug_history_consent' => '10.1',
				),
			)
		);

		$fields    = new Intake_Fields( $settings );
		$logger    = new Logger( $settings );
		$files     = new WCEMed\File_Store( $settings, $logger );
		$validator = new Validator( $settings, new Product_Mapping(), $fields );
		$intake    = new WCEMed\Intake( $settings, $fields, $validator, $files, new Product_Mapping(), $logger );
		$bridge    = new WCEMed\Gravity_Forms( $settings, $intake, $fields, $files, $logger );

		$order = new WC_Order( 4343 );

		$data = $bridge->map_entry(
			array(
				'id'      => '56',
				'form_id' => '7',
				'4'       => 'Male',
				'10.1'    => '',
			),
			array(
				'id'     => 7,
				'fields' => array( gf_field( 4, 'select' ), gf_field( 10, 'consent' ) ),
			),
			$order
		);

		$missing = $intake->missing_required( $data );

		ok( in_array( 'Date of birth', $missing, true ), 'an unmapped required field is reported missing' );
		ok( in_array( 'Medication history consent', $missing, true ), 'an unchecked required consent is reported missing' );
		is_same( false, $data['drug_history_consent'], 'unchecked consent is stored as an explicit false, never assumed' );
	}
);

test(
	'The bridge stays inert when Gravity Forms is absent',
	static function () {
		$settings = configure(
			array(
				'gf_enabled' => 'yes',
				'gf_form_id' => 7,
			)
		);

		is_same( false, class_exists( 'GFAPI' ), 'Gravity Forms is not loaded in the test environment' );
		is_same( false, $settings->gf_enabled(), 'gf_enabled() is false without Gravity Forms, so the built-in form is used' );
		is_same( false, WCEMed\Gravity_Forms::is_available(), 'availability is detected, not assumed' );
	}
);

test(
	'The field map is sanitised on save',
	static function () {
		$settings = configure();
		$fields   = new Intake_Fields( $settings );
		$logger   = new Logger( $settings );
		$files    = new WCEMed\File_Store( $settings, $logger );
		$intake   = new WCEMed\Intake( $settings, $fields, new Validator( $settings, new Product_Mapping(), $fields ), $files, new Product_Mapping(), $logger );
		$bridge   = new WCEMed\Gravity_Forms( $settings, $intake, $fields, $files, $logger );

		$saved = $bridge->save_section(
			array(),
			WCEMed\Gravity_Forms::SECTION,
			array(
				'gf_enabled'   => 'yes',
				'gf_form_id'   => '7abc',
				'gf_field_map' => array(
					'dob'        => '3.1',
					'sex'        => 'not-an-id',
					'height'     => '  5  ',
					'evil<script>' => '9',
					'weight'     => '',
				),
			)
		);

		is_same( 'yes', $saved['gf_enabled'], 'the enable flag is stored' );
		is_same( 7, $saved['gf_form_id'], 'the form id is cast to an integer' );
		is_same( '3.1', $saved['gf_field_map']['dob'], 'a composite input id is kept' );
		is_same( '5', $saved['gf_field_map']['height'], 'a padded id is trimmed' );

		ok( ! isset( $saved['gf_field_map']['sex'] ), 'a non-numeric Gravity Forms id is dropped' );
		ok( ! isset( $saved['gf_field_map']['weight'] ), 'an unmapped field is dropped' );
		ok( ! isset( $saved['gf_field_map']['evil<script>'] ), 'a malformed intake key is dropped' );

		is_same( 'no', $saved['gf_delete_entry'], 'entry deletion stays off unless explicitly enabled' );
	}
);

/* =========================================================================
 * Results
 * ====================================================================== */

$failed = $GLOBALS['wc_emed_tests_failed'];
$passed = $GLOBALS['wc_emed_tests_passed'];

echo PHP_EOL;

if ( array() === $failed ) {
	echo sprintf( "All %d assertions passed.%s", $passed, PHP_EOL );
	exit( 0 );
}

echo sprintf( "%d assertions passed, %d failed:%s%s", $passed, count( $failed ), PHP_EOL, PHP_EOL );

foreach ( $failed as $failure ) {
	echo '  FAIL  ' . $failure . PHP_EOL;
}

echo PHP_EOL;
exit( 1 );
