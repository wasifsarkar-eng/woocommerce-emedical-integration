<?php
/**
 * Medical intake form.
 *
 * Override by copying to yourtheme/wc-emed/medical-intake.php.
 * The plugin works without any theme involvement; this override is optional.
 *
 * @package WCEMed
 * @var array $args Template arguments supplied by WCEMed\Intake::render_shortcode().
 */

defined( 'ABSPATH' ) || exit;

$wc_emed_fields    = isset( $args['fields'] ) && is_array( $args['fields'] ) ? $args['fields'] : array();
$wc_emed_questions = isset( $args['questions'] ) && is_array( $args['questions'] ) ? $args['questions'] : array();
$wc_emed_values    = isset( $args['values'] ) && is_array( $args['values'] ) ? $args['values'] : array();
$wc_emed_notices   = isset( $args['notices'] ) && is_array( $args['notices'] ) ? $args['notices'] : array();
$wc_emed_order     = isset( $args['order'] ) ? $args['order'] : null;
$wc_emed_intro     = isset( $args['intro'] ) ? (string) $args['intro'] : '';
$wc_emed_action    = isset( $args['form_action'] ) ? (string) $args['form_action'] : '';
$wc_emed_nonce     = isset( $args['nonce_field'] ) ? (string) $args['nonce_field'] : '';
?>
<div class="wc-emed-intake">

	<?php foreach ( $wc_emed_notices as $wc_emed_notice ) : ?>
		<div class="wc-emed-notice wc-emed-notice--<?php echo esc_attr( (string) $wc_emed_notice['type'] ); ?>">
			<?php echo esc_html( (string) $wc_emed_notice['text'] ); ?>
		</div>
	<?php endforeach; ?>

	<?php if ( '' !== $wc_emed_intro ) : ?>
		<div class="wc-emed-intake__intro"><?php echo wp_kses_post( wpautop( $wc_emed_intro ) ); ?></div>
	<?php endif; ?>

	<?php if ( $wc_emed_order instanceof WC_Order ) : ?>
		<p class="wc-emed-intake__order">
			<?php
			printf(
				/* translators: %s: order number. */
				esc_html__( 'Order %s', 'woocommerce-emedical-integration' ),
				esc_html( (string) $wc_emed_order->get_order_number() )
			);
			?>
		</p>
	<?php endif; ?>

	<form class="wc-emed-intake__form" method="post" action="<?php echo esc_url( $wc_emed_action ); ?>" enctype="multipart/form-data">
		<?php
		echo $wc_emed_nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field() output is already escaped markup.
		?>

		<?php foreach ( $wc_emed_fields as $wc_emed_id => $wc_emed_field ) : ?>
			<?php
			$wc_emed_input    = 'wc_emed_' . $wc_emed_id;
			$wc_emed_type     = (string) $wc_emed_field['type'];
			$wc_emed_required = ! empty( $wc_emed_field['required'] );
			$wc_emed_value    = $wc_emed_values[ $wc_emed_id ] ?? '';
			$wc_emed_desc     = isset( $wc_emed_field['description'] ) ? (string) $wc_emed_field['description'] : '';
			?>
			<div class="wc-emed-field wc-emed-field--<?php echo esc_attr( $wc_emed_type ); ?>">

				<?php if ( 'consent' !== $wc_emed_type ) : ?>
					<label class="wc-emed-field__label" for="<?php echo esc_attr( $wc_emed_input ); ?>">
						<?php echo esc_html( (string) $wc_emed_field['label'] ); ?>
						<?php if ( $wc_emed_required ) : ?>
							<abbr class="required" title="<?php esc_attr_e( 'required', 'woocommerce-emedical-integration' ); ?>">*</abbr>
						<?php endif; ?>
					</label>
				<?php endif; ?>

				<?php if ( '' !== $wc_emed_desc ) : ?>
					<p class="wc-emed-field__description"><?php echo esc_html( $wc_emed_desc ); ?></p>
				<?php endif; ?>

				<?php
				switch ( $wc_emed_type ) :
					case 'date':
						?>
						<input
							type="date"
							id="<?php echo esc_attr( $wc_emed_input ); ?>"
							name="<?php echo esc_attr( $wc_emed_input ); ?>"
							value="<?php echo esc_attr( is_scalar( $wc_emed_value ) ? (string) $wc_emed_value : '' ); ?>"
							max="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>"
							<?php echo $wc_emed_required ? 'required' : ''; ?>
						/>
						<?php
						break;

					case 'select':
						$wc_emed_options = isset( $wc_emed_field['options'] ) && is_array( $wc_emed_field['options'] ) ? $wc_emed_field['options'] : array();
						?>
						<select
							id="<?php echo esc_attr( $wc_emed_input ); ?>"
							name="<?php echo esc_attr( $wc_emed_input ); ?>"
							<?php echo $wc_emed_required ? 'required' : ''; ?>
						>
							<option value=""><?php esc_html_e( 'Please choose…', 'woocommerce-emedical-integration' ); ?></option>
							<?php foreach ( $wc_emed_options as $wc_emed_option_value => $wc_emed_option_label ) : ?>
								<option
									value="<?php echo esc_attr( (string) $wc_emed_option_value ); ?>"
									<?php selected( (string) $wc_emed_value, (string) $wc_emed_option_value ); ?>
								>
									<?php echo esc_html( (string) $wc_emed_option_label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php
						break;

					case 'textarea':
						?>
						<textarea
							id="<?php echo esc_attr( $wc_emed_input ); ?>"
							name="<?php echo esc_attr( $wc_emed_input ); ?>"
							rows="3"
							maxlength="2000"
							placeholder="<?php echo esc_attr( isset( $wc_emed_field['placeholder'] ) ? (string) $wc_emed_field['placeholder'] : '' ); ?>"
							<?php echo $wc_emed_required ? 'required' : ''; ?>
						><?php echo esc_textarea( is_scalar( $wc_emed_value ) ? (string) $wc_emed_value : '' ); ?></textarea>
						<?php
						break;

					case 'consent':
						?>
						<label class="wc-emed-field__consent" for="<?php echo esc_attr( $wc_emed_input ); ?>">
							<input
								type="checkbox"
								id="<?php echo esc_attr( $wc_emed_input ); ?>"
								name="<?php echo esc_attr( $wc_emed_input ); ?>"
								value="1"
								<?php checked( true, (bool) $wc_emed_value ); ?>
								<?php echo $wc_emed_required ? 'required' : ''; ?>
							/>
							<span>
								<?php echo esc_html( isset( $wc_emed_field['text'] ) ? (string) $wc_emed_field['text'] : (string) $wc_emed_field['label'] ); ?>
								<?php if ( $wc_emed_required ) : ?>
									<abbr class="required" title="<?php esc_attr_e( 'required', 'woocommerce-emedical-integration' ); ?>">*</abbr>
								<?php endif; ?>
							</span>
						</label>
						<?php
						break;

					case 'questions':
						$wc_emed_answers = is_array( $wc_emed_value ) ? $wc_emed_value : array();

						foreach ( $wc_emed_questions as $wc_emed_index => $wc_emed_question ) :
							?>
							<div class="wc-emed-question">
								<label for="<?php echo esc_attr( $wc_emed_input . '_' . $wc_emed_index ); ?>">
									<?php echo esc_html( (string) $wc_emed_question ); ?>
								</label>
								<textarea
									id="<?php echo esc_attr( $wc_emed_input . '_' . $wc_emed_index ); ?>"
									name="<?php echo esc_attr( $wc_emed_input ); ?>[<?php echo esc_attr( (string) $wc_emed_index ); ?>]"
									rows="2"
									maxlength="1000"
									<?php echo $wc_emed_required ? 'required' : ''; ?>
								><?php echo esc_textarea( isset( $wc_emed_answers[ $wc_emed_index ] ) && is_scalar( $wc_emed_answers[ $wc_emed_index ] ) ? (string) $wc_emed_answers[ $wc_emed_index ] : '' ); ?></textarea>
							</div>
							<?php
						endforeach;
						break;

					case 'image':
					case 'files':
						$wc_emed_multiple = 'files' === $wc_emed_type;
						$wc_emed_accept   = isset( $wc_emed_field['mimes'] ) && is_array( $wc_emed_field['mimes'] ) ? implode( ',', $wc_emed_field['mimes'] ) : 'image/jpeg,image/png,application/pdf';
						$wc_emed_has_file = $wc_emed_multiple
							? ( is_array( $wc_emed_value ) && array() !== $wc_emed_value )
							: ( is_array( $wc_emed_value ) && ! empty( $wc_emed_value['name'] ) );
						?>
						<input
							type="file"
							id="<?php echo esc_attr( $wc_emed_input ); ?>"
							name="<?php echo esc_attr( $wc_emed_input . ( $wc_emed_multiple ? '[]' : '' ) ); ?>"
							accept="<?php echo esc_attr( $wc_emed_accept ); ?>"
							<?php echo $wc_emed_multiple ? 'multiple' : ''; ?>
							<?php echo ( $wc_emed_required && ! $wc_emed_has_file ) ? 'required' : ''; ?>
						/>
						<?php if ( $wc_emed_has_file ) : ?>
							<p class="wc-emed-field__uploaded">
								<?php esc_html_e( 'A file has already been uploaded. Choosing a new file replaces it.', 'woocommerce-emedical-integration' ); ?>
							</p>
						<?php endif; ?>
						<?php
						break;

					default:
						?>
						<input
							type="text"
							id="<?php echo esc_attr( $wc_emed_input ); ?>"
							name="<?php echo esc_attr( $wc_emed_input ); ?>"
							value="<?php echo esc_attr( is_scalar( $wc_emed_value ) ? (string) $wc_emed_value : '' ); ?>"
							maxlength="255"
							placeholder="<?php echo esc_attr( isset( $wc_emed_field['placeholder'] ) ? (string) $wc_emed_field['placeholder'] : '' ); ?>"
							<?php echo $wc_emed_required ? 'required' : ''; ?>
						/>
						<?php
						break;
				endswitch;
				?>
			</div>
		<?php endforeach; ?>

		<p class="wc-emed-intake__privacy">
			<?php esc_html_e( 'Your medical information is transmitted securely to the reviewing clinic and is not shown in your order confirmation or emails.', 'woocommerce-emedical-integration' ); ?>
		</p>

		<p class="wc-emed-intake__actions">
			<button type="submit" class="button wc-emed-intake__submit" name="wc_emed_intake_submit" value="1">
				<?php esc_html_e( 'Submit medical information', 'woocommerce-emedical-integration' ); ?>
			</button>
		</p>
	</form>
</div>
