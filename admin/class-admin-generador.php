<?php

/**
 * Convoca Gateway
 *
 * @package    Convoca\Gateway
 * @subpackage Admin
 *
 * @copyright  Copyright (C) 2026 Jose Carlos Nieto Ramos
 * @license    GPL-2.0-or-later
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 */

/**
 * Admin page: Generador de enlaces de pago.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin_Generador {


	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// `admin-post.php` no ejecuta `admin_menu`, así que el listado de enlaces nunca llegaba a
		// construirse y su manejador de guardado no existía: el formulario de edición no guardaba
		// nada (gateway#69). Se engancha aquí, que sí corre en `plugins_loaded`.
		add_action( 'admin_post_convoca_gateway_save_link', array( $this, 'handle_save_link' ) );
	}

	/**
	 * Guarda un enlace de pago editado.
	 *
	 * El listado se construye aquí, en el momento del POST: `WP_List_Table` necesita `wp-admin`
	 * cargado y no conviene instanciarlo en todas las peticiones.
	 *
	 * @return void
	 */
	public function handle_save_link(): void {
		( new Admin_Links() )->handle_save();
	}

	public function add_menu(): void {
		add_submenu_page(
			'conv-gateway-payments',
			__( 'Generador de Enlaces de Pago', 'convoca-gateway' ),
			__( 'Generador de Enlaces de Pago', 'convoca-gateway' ),
			'convoca_manage_payments',
			'conv-gateway-generador',
			array( $this, 'render_page' )
		);

		add_submenu_page(
			'conv-gateway-payments',
			__( 'Enlaces de Pago Generados', 'convoca-gateway' ),
			__( 'Enlaces de Pago Generados', 'convoca-gateway' ),
			'convoca_manage_payments',
			'conv-gateway-links',
			array( new Admin_Links(), 'render_page' )
		);
	}

	public function enqueue_assets( string $hook ): void {
		if ( strpos( $hook, 'conv-gateway-generador' ) === false && strpos( $hook, 'conv-gateway-links' ) === false ) {
			return;
		}

		// La hoja común ya la sirve el núcleo con el handle `convoca-core` (y aquí se
		// encolaba otra vez con otro handle: el mismo fichero dos veces). Se declara la
		// dependencia en el script, que es lo que de verdad se necesita.
		wp_enqueue_script(
			'conv-gateway-generador',
			\CONVOCA_GATEWAY_URL . 'assets/js/generador.js',
			array( 'convoca-common-admin-js' ),
			\CONVOCA_GATEWAY_VERSION,
			true
		);
	}

	public function render_page(): void {
		$message        = '';
		$generated_link = '';
		$error_code     = '';
		$valores        = array();

		if ( isset( $_POST['convoca_gateway_generate_link'] ) && check_admin_referer( 'convoca_gateway_generate_link_nonce', 'convoca_gateway_generate_link_nonce' ) ) {
			$result = $this->process_generation( $_POST );

			if ( is_wp_error( $result ) ) {
				$error_code = $result->get_error_code();
				$message    = '<div class="convoca-alert convoca-alert--danger" style="display:block;margin-bottom:20px;"><p>' . esc_html( $result->get_error_message() ) . '</p></div>';
				// Lo tecleado se conserva al repintar tras un error (#109).
				$valores = $_POST;
			} else {
				$message        = '<div class="convoca-alert convoca-alert--success" style="display:block;margin-bottom:20px;"><p>Enlace generado correctamente. Copia el enlace y envíaselo al cliente.</p></div>';
				$generated_link = ! empty( $result['url'] ) ? $result['url'] : '';
			}
		}

		$valor = static function ( string $clave, string $defecto = '' ) use ( $valores ): string {
			return isset( $valores[ $clave ] ) ? (string) $valores[ $clave ] : $defecto;
		};

		// El foco va al campo que ha fallado.
		$foco = match ( $error_code ) {
			'invalid_amount'     => 'convoca_gateway_amount',
			'missing_concept',
			'long_concept'       => 'convoca_gateway_concepto',
			'invalid_method'     => 'convoca_gateway_method',
			'confirmar_donativo' => 'convoca_gateway_confirmar_donativo',
			default              => '',
		};
		$autofocus = static fn( string $id ): string => $id === $foco ? ' autofocus' : '';

		$offline_methods = $this->get_offline_methods();
		$metodo_actual   = $valor( 'convoca_gateway_method', \Convoca\Gateway\Redsys_Client::default_method() );
		$dias_defecto    = \Convoca\Gateway\Link_Expiry::default_expiry_days();
		?>
		<div class="wrap conv-gateway-generador">
			<h1><?php esc_html_e( 'Generador de Enlaces de Pago', 'convoca-gateway' ); ?></h1>

			<?php echo wp_kses_post( $message ); ?>

			<div class="conv-gateway-generador-card">
				<form method="post" action="">
					<?php wp_nonce_field( 'convoca_gateway_generate_link_nonce', 'convoca_gateway_generate_link_nonce' ); ?>

					<table class="form-table">
						<tr>
							<th scope="row">
								<label for="convoca_gateway_amount"><?php esc_html_e( 'Importe (€)', 'convoca-gateway' ); ?></label>
							</th>
							<td>
								<input type="number" name="convoca_gateway_amount" id="convoca_gateway_amount"
										class="regular-text" step="0.01" min="0.50"
										value="<?php echo esc_attr( $valor( 'convoca_gateway_amount' ) ); ?>"<?php echo $autofocus( 'convoca_gateway_amount' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- atributo fijo. ?>
										placeholder="Ej: 50.00">
								<p class="description"><?php esc_html_e( 'Importe en euros (mínimo 0,50 €). Déjalo vacío para crear un enlace de donativo de importe libre: quien aporte decidirá cuánto.', 'convoca-gateway' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="convoca_gateway_concepto"><?php esc_html_e( 'Concepto', 'convoca-gateway' ); ?></label>
							</th>
							<td>
								<input type="text" name="convoca_gateway_concepto" id="convoca_gateway_concepto"
										class="regular-text" maxlength="125"
										value="<?php echo esc_attr( $valor( 'convoca_gateway_concepto' ) ); ?>"<?php echo $autofocus( 'convoca_gateway_concepto' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- atributo fijo. ?>
										placeholder="Ej: Cuota mensual de socio">
								<p class="description"><?php esc_html_e( 'Descripción del pago (máx. 125 caracteres). Obligatorio salvo en enlaces de donativo, donde se usa «Donativo».', 'convoca-gateway' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="convoca_gateway_method"><?php esc_html_e( 'Método de pago', 'convoca-gateway' ); ?></label>
							</th>
							<td>
								<select name="convoca_gateway_method" id="convoca_gateway_method"<?php echo $autofocus( 'convoca_gateway_method' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- atributo fijo. ?>>
									<option value="any" <?php selected( $metodo_actual, 'any' ); ?>><?php esc_html_e( 'Cualquier método (lo elige quien paga)', 'convoca-gateway' ); ?></option>
									<option value="tarjeta" <?php selected( $metodo_actual, 'tarjeta' ); ?>><?php esc_html_e( 'Tarjeta', 'convoca-gateway' ); ?></option>
									<option value="bizum" <?php selected( $metodo_actual, 'bizum' ); ?>><?php esc_html_e( 'Bizum', 'convoca-gateway' ); ?></option>
									<?php if ( ! empty( $offline_methods ) ) : ?>
										<option value="transferencia" <?php selected( $metodo_actual, 'transferencia' ); ?>><?php esc_html_e( 'Transferencia', 'convoca-gateway' ); ?></option>
									<?php endif; ?>
								</select>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="convoca_gateway_email"><?php esc_html_e( 'Email del destinatario', 'convoca-gateway' ); ?></label>
							</th>
							<td>
								<input type="email" name="convoca_gateway_email" id="convoca_gateway_email"
										class="regular-text"
										value="<?php echo esc_attr( $valor( 'convoca_gateway_email' ) ); ?>"
										placeholder="Ej: cliente@email.com">
								<p class="description">Pre-rellena el email en el formulario de pago</p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="convoca_gateway_params"><?php esc_html_e( 'Parámetros personalizados', 'convoca-gateway' ); ?></label>
							</th>
							<td>
								<textarea name="convoca_gateway_params" id="convoca_gateway_params" rows="4" class="large-text"
											placeholder="referencia=12345&#10;factura=ABC-001&#10;concepto_extra=Pago mensual"><?php echo esc_textarea( $valor( 'convoca_gateway_params' ) ); ?></textarea>
								<p class="description">Clave=Valor por línea. Se mostrarán en el formulario como datos adicionales.</p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="convoca_gateway_expires"><?php esc_html_e( 'Fecha de caducidad', 'convoca-gateway' ); ?></label>
							</th>
							<td>
								<input type="date" name="convoca_gateway_expires" id="convoca_gateway_expires" class="regular-text"
										value="<?php echo esc_attr( $valor( 'convoca_gateway_expires' ) ); ?>"
										min="<?php echo esc_attr( (string) wp_date( 'Y-m-d', strtotime( '+1 day' ) ) ); ?>">
								<p class="description">
									<?php
									/* translators: %d: días de validez por defecto. */
									echo esc_html( sprintf( __( 'Dejar vacío para usar la validez por defecto (%d días)', 'convoca-gateway' ), $dias_defecto ) );
									?>
								</p>
								<label style="display: block; margin-top: 10px;">
									<input type="checkbox" name="convoca_gateway_never_expires" id="convoca_gateway_never_expires" value="1" <?php checked( ! empty( $valores['convoca_gateway_never_expires'] ) ); ?>>
									<?php esc_html_e( 'El enlace no caduca nunca', 'convoca-gateway' ); ?>
								</label>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="convoca_gateway_confirmar_donativo"><?php esc_html_e( 'Enlace de donativo', 'convoca-gateway' ); ?></label>
							</th>
							<td>
								<label>
									<input type="checkbox" name="convoca_gateway_confirmar_donativo" id="convoca_gateway_confirmar_donativo" value="1"<?php echo $autofocus( 'convoca_gateway_confirmar_donativo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- atributo fijo. ?> <?php checked( ! empty( $valores['convoca_gateway_confirmar_donativo'] ) ); ?>>
									<?php esc_html_e( 'Crear enlace de donativo de importe libre (sin caducidad)', 'convoca-gateway' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Márcalo si dejas el importe vacío a propósito: el enlace nace sin importe y sin caducidad.', 'convoca-gateway' ); ?></p>
							</td>
						</tr>
					</table>

					<p class="submit">
						<button type="submit" name="convoca_gateway_generate_link" class="button button-primary">
							<?php esc_html_e( 'Generar enlace', 'convoca-gateway' ); ?>
						</button>
					</p>
				</form>

				<?php if ( $generated_link ) : ?>
				<hr>
				<h2><?php esc_html_e( 'Enlace generado', 'convoca-gateway' ); ?></h2>
				<p><?php esc_html_e( 'Copia este enlace y envíaselo al cliente:', 'convoca-gateway' ); ?></p>
				<div class="conv-gateway-link-output">
					<label class="screen-reader-text" for="convoca_gateway_generated_link"><?php esc_html_e( 'Enlace generado', 'convoca-gateway' ); ?></label>
					<input type="text" value="<?php echo esc_attr( $generated_link ); ?>" readonly class="large-text" id="convoca_gateway_generated_link">
					<button type="button" class="button" onclick="convoca_gateway_copy_link()">
						<?php esc_html_e( 'Copiar al portapapeles', 'convoca-gateway' ); ?>
					</button>
				</div>
				<style>
				.conv-gateway-link-output {
					display: flex;
					gap: 10px;
					align-items: center;
					margin-top: 10px;
				}
				.conv-gateway-link-output input {
					flex: 1;
				}
				</style>
				<script>
				function convoca_gateway_copy_link() {
					const input = document.getElementById('convoca_gateway_generated_link');
					const btn = event.currentTarget;
					const link = input.value;

					if (navigator.clipboard && window.isSecureContext) {
						navigator.clipboard.writeText(link).then(() => {
							showSuccess(btn);
						});
					} else {
						input.select();
						try {
							document.execCommand('copy');
							showSuccess(btn);
						} catch (err) {
							console.error('Error al copiar', err);
						}
					}
				}

				function showSuccess(btn) {
					const originalText = btn.textContent;
					btn.textContent = '¡Copiado!';
					btn.classList.add('button-primary');
					setTimeout(() => {
						btn.textContent = originalText;
						btn.classList.remove('button-primary');
					}, 2000);
				}
				</script>
				<?php endif; ?>
			</div>

			<div class="conv-gateway-generador-info">
				<h2><?php esc_html_e( 'Información', 'convoca-gateway' ); ?></h2>
				<ul>
					<li>El enlace permite al cliente realizar el pago directamente desde cualquier dispositivo.</li>
					<li>Si seleccionas "Cualquiera", el cliente podrá elegir entre tarjeta, Bizum o transferencia.</li>
					<li>Los parámetros personalizados se mostrarán como texto informativo en el formulario.</li>
					<li>
						<?php
						/* translators: %d: días de validez por defecto. */
						echo esc_html( sprintf( __( 'El enlace caducará en la fecha seleccionada o a los %d días (ajuste vigente) si no se especifica.', 'convoca-gateway' ), $dias_defecto ) );
						?>
					</li>
					<li>El enlace es una plantilla reutilizable: cada pago con él emite un cobro independiente y no se gasta al usarlo.</li>
				</ul>
			</div>
		</div>
		<?php
	}

	/**
	 * Procesa una petición de generación de pago.
	 *
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>
	 */
	private function process_generation( array $post ): array|\WP_Error {
		$a_importe = $this->resolver_importe( $post );
		if ( is_wp_error( $a_importe ) ) {
			return $a_importe;
		}
		$amount      = $a_importe['amount'];
		$open_amount = $a_importe['open_amount'];

		$concepto = sanitize_text_field( $post['convoca_gateway_concepto'] ?? '' );
		if ( empty( $concepto ) ) {
			if ( ! $open_amount ) {
				return new \WP_Error( 'missing_concept', 'El concepto es obligatorio.' );
			}

			$concepto = __( 'Donativo', 'convoca-gateway' );
		}

		if ( mb_strlen( $concepto ) > 125 ) {
			return new \WP_Error( 'long_concept', 'El concepto no puede exceder 125 caracteres' );
		}

		$method        = sanitize_text_field( $post['convoca_gateway_method'] ?? 'any' );
		$valid_methods = array( 'any', 'tarjeta', 'bizum', 'transferencia' );
		if ( ! in_array( $method, $valid_methods, true ) ) {
			return new \WP_Error( 'invalid_method', 'Método de pago no válido' );
		}

		$email         = sanitize_email( $post['convoca_gateway_email'] ?? '' );
		$params        = sanitize_textarea_field( $post['convoca_gateway_params'] ?? '' );
		$expires       = sanitize_text_field( $post['convoca_gateway_expires'] ?? '' );
		$never_expires = ! empty( $post['convoca_gateway_never_expires'] );

		$pago_id = CPT_Pago::create_link_payment(
			array(
				'amount'      => $amount,
				'open_amount' => $open_amount,
				'concepto'    => $concepto,
				'method'      => $method,
				'email'       => $email,
				'params'      => $params,
				// Un enlace de donativo no caduca: está pensado para estar publicado.
				'expires_at'  => ( $open_amount || $never_expires ) ? 'never' : $expires,
			)
		);

		if ( is_wp_error( $pago_id ) ) {
			return $pago_id;
		}

		$token      = get_post_meta( $pago_id, '_convoca_link_key', true );
		$expires_ts = get_post_meta( $pago_id, '_convoca_expires_at', true );

		$url = Payment_Handler::build_payment_url( $pago_id, $token );

		return array(
			'pago_id' => $pago_id,
			'url'     => $url,
		);
	}

	/**
	 * Importe del enlace: fijo (mínimo 0,50 €) o donativo de importe libre confirmado con la casilla (#109).
	 *
	 * @param array<string, mixed> $post Datos del formulario.
	 * @return array{amount: float, open_amount: bool}|\WP_Error
	 */
	private function resolver_importe( array $post ): array|\WP_Error {
		$raw_amount  = trim( (string) ( $post['convoca_gateway_amount'] ?? '' ) );
		$open_amount = ( '' === $raw_amount ); // Sin cantidad = enlace de donativo de importe libre.

		// Un envío vacío creaba un enlace de donativo eterno sin avisar: ahora hay que confirmarlo
		// con la casilla del formulario (#109).
		if ( $open_amount && empty( $post['convoca_gateway_confirmar_donativo'] ) ) {
			return new \WP_Error( 'confirmar_donativo', 'Un enlace sin importe es un enlace de donativo de importe libre y sin caducidad. Marca «Crear enlace de donativo» si es lo que quieres.' );
		}

		$amount = (float) $raw_amount;
		if ( ! $open_amount && $amount < 0.50 ) {
			return new \WP_Error( 'invalid_amount', 'El importe mínimo es 0,50 €.' );
		}

		return array(
			'amount'      => $amount,
			'open_amount' => $open_amount,
		);
	}

	/**
	 * Métodos de pago sin pasarela disponibles.
	 *
	 * @return array<int, string>
	 */
	private function get_offline_methods(): array {
		$settings         = get_option( 'convoca_gateway_settings', array() );
		$transfer_enabled = ! empty( $settings['iban'] );
		return $transfer_enabled ? array( 'transferencia' ) : array();
	}
}
