<?php

/**
 * Convoca Gateway
 *
 * @package    Convoca\Gateway
 * @subpackage Includes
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
 * Payment handler: creates payments, renders payment page, processes Redsys notifications.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Payment_Handler {

	/**
	 * Firmas inválidas por minuto y por IP antes de responder 429.
	 *
	 * Solo cuentan las inválidas: una notificación bien firmada nunca se frena (#68).
	 */
	private const LIMITE_FIRMAS_INVALIDAS = 30;


	/**
	 * Get a persistent salt for hashing payment links.
	 * This avoids links breaking when AUTH_SALT is changed in wp-config.php.
	 */

	private string $upload_error = '';
	private bool $upload_success = false;

	public function __construct() {
		// Assets.
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );

		// Payment page shortcode.
		add_shortcode( 'convoca_pago', array( $this, 'render_payment_page' ) );

		// Return pages.
		add_shortcode( 'convoca_pago_ok', array( $this, 'render_ok_page' ) );
		add_shortcode( 'convoca_pago_ko', array( $this, 'render_ko_page' ) );
	}

	public function register_assets(): void {
		// Hoja única del front: antes eran siete bloques <style> repartidos por las vistas.
		wp_register_style(
			'convoca-gateway',
			CONVOCA_GATEWAY_URL . 'assets/css/gateway.css',
			array( 'convoca-core' ),
			CONVOCA_GATEWAY_VERSION
		);

		wp_register_script(
			'conv-redsys',
			CONVOCA_GATEWAY_URL . 'assets/js/redsys.js',
			array(),
			CONVOCA_GATEWAY_VERSION,
			true
		);
	}

	/* ── Public API ────────────────────────────── */








	/* ── Payment page rendering ────────────────── */

	/**
	 * Render the payment method selection + Redsys redirect.
	 *
	 * @param array<string, mixed>|string $atts Atributos del shortcode.
	 */
	public function render_payment_page( $atts ): string {
		// Regenerate an expired/failed link keeping the same payment (D21c/D22c).
		if ( isset( $_POST['convoca_gateway_regenerate'] ) && check_admin_referer( 'convoca_gateway_regenerate_action', 'convoca_gateway_regenerate_nonce' ) ) {
			if ( ! License_Gate::puede_cobrar() ) {
				return '<div class="convoca-alert convoca-alert--info">' . esc_html( License_Gate::aviso_publico() ) . '</div>';
			}
			return $this->handle_regenerate_link();
		}

		// Handle manual form submission first.
		if ( isset( $_POST['convoca_gateway_manual_payment'] ) && check_admin_referer( 'convoca_gateway_manual_payment_action', 'convoca_gateway_manual_nonce' ) ) {
			return $this->handle_manual_payment_submission();
		}

		$pago_id   = (int) ( wp_unslash( $_GET['convoca_gateway_pago'] ?? 0 ) );
		$key       = sanitize_text_field( wp_unslash( $_GET['convoca_gateway_key'] ?? '' ) );
		$legacy_ts = (int) ( wp_unslash( $_GET['convoca_gateway_t'] ?? 0 ) );

		// El justificante va después de acreditar el enlace (ver procesar_justificante()).
		if ( isset( $_POST['convoca_gateway_upload_proof'] ) && check_admin_referer( 'convoca_gateway_proof_upload_action', 'convoca_gateway_proof_nonce' ) ) {
			$this->procesar_justificante( $pago_id, $legacy_ts, $key );
		}

		if ( ! $pago_id || ! $key ) {
			return $this->render_manual_form();
		}

		// 1. Check if it is a legacy link (uses conv_t).
		if ( $legacy_ts > 0 ) {
			return $this->render_legacy_payment_page( $pago_id, $legacy_ts, $key );
		}

		// 2. Otherwise, treat as a new link payment (link generator).
		return $this->render_link_payment_page( $pago_id, $key );
	}

	/**
	 * Render payment page for link-generated payments (new system).
	 */
	private function render_link_payment_page( int $pago_id, string $key ): string {
		$post = get_post( $pago_id );
		if ( ! $post || $post->post_type !== 'pago' ) {
			return '<div class="convoca-alert convoca-alert--danger">' . esc_html__( 'Pago no encontrado.', 'convoca-gateway' ) . '</div>';
		}

		$stored_key = get_post_meta( $pago_id, '_convoca_link_key', true );
		if ( ! $stored_key || ! hash_equals( $stored_key, $key ) ) {
			\Convoca\Core\Logger::warning( "Intento de acceso con token inválido. Pago ID: $pago_id", 'Gateway/LinkPayment', $pago_id );
			return '<div class="convoca-alert convoca-alert--danger">' . esc_html__( 'Enlace de pago inválido.', 'convoca-gateway' ) . '</div>';
		}

		$stored_expires = get_post_meta( $pago_id, '_convoca_expires_at', true );
		if ( $stored_expires && $stored_expires < time() ) {
			return $this->render_expired_notice( $pago_id, $key );
		}

		// Cobrado: el enlace de una cuota o una inscripción se cierra al confirmarse
		// su pago y ya no admite más. Los enlaces de donativo y las plantillas no se
		// cierran así (siguen vivos hasta su fecha, si la tienen).
		if ( Link_Expiry::is_closed( $pago_id ) ) {
			return $this->render_collected_notice( $pago_id );
		}

		$meta = CPT_Pago::get_meta( $pago_id );

		// Enlace de donativo: es reutilizable (un pago no lo consume) y el importe lo
		// elige quien aporta, así que se sirve su propio formulario. Cada aportación
		// crea un pago independiente, de modo que el recibo y la conciliación son por
		// donativo y no por enlace.
		if ( ! empty( $meta['open_amount'] ) ) {
			// Se despacha por el nonce del propio formulario: el de donativo es el
			// único que lo trae, y el handler lo verifica antes de nada.
			$aportando = isset( $_POST['convoca_donation_nonce'] );

			return $aportando
				? $this->handle_donation_submission( $pago_id )
				: $this->render_donation_form( $pago_id, $meta );
		}

		if ( $meta['status'] === 'paid' ) {
			$paid_at = ! empty( $meta['paid_at'] ) ? wp_date( 'd/m/Y H:i', strtotime( $meta['paid_at'] ) ) : '';
			return '<div class="convoca-alert convoca-alert--success">✅ Este pago ya ha sido completado' . ( $paid_at ? ' el ' . $paid_at : '' ) . '.</div>';
		}

		$product_desc     = get_post_meta( $pago_id, '_convoca_product_desc', true );
		$amount_cents     = (int) get_post_meta( $pago_id, '_convoca_amount_cents', true );
		$suggested_method = get_post_meta( $pago_id, '_convoca_method', true );
		$recipient_email  = get_post_meta( $pago_id, '_convoca_recipient_email', true );
		$params           = get_post_meta( $pago_id, '_convoca_params', true );
		$params           = is_array( $params ) ? $params : array();

		// Un enlace es una plantilla, no un cobro: al usarlo emite un registro de pago
		// propio y sigue siendo enlace para el siguiente uso. Antes el enlace se
		// convertía él mismo en el cobro y quedaba gastado al primer pago.
		if ( 'link_payment' === ( $meta['origin'] ?? '' ) ) {
			return $this->handle_link_use( $pago_id, $meta, $product_desc, $amount_cents, $suggested_method, $recipient_email, $params );
		}

		// El campo «Email de notificación» del formulario se guarda como email de quien paga, que
		// es lo que usa el recibo. Solo por POST y con nonce: por GET, quien tuviera el enlace de
		// pago podía redirigir el recibo de otra persona (nombre, NIF y dirección) a su correo
		// antes de que pagara (gateway#74). Y nunca se pisa un email que ya consta.
		$email_actual = (string) get_post_meta( $pago_id, '_convoca_payer_email', true );
		$email_form   = '';

		$nonce_pago = isset( $_POST['convoca_pay_nonce'] )
			? sanitize_text_field( wp_unslash( $_POST['convoca_pay_nonce'] ) )
			: '';

		if (
			isset( $_POST['convoca_gateway_email'] )
			&& '' !== $nonce_pago
			&& wp_verify_nonce( $nonce_pago, 'convoca_pay_' . $pago_id )
		) {
			$email_form = sanitize_email( wp_unslash( $_POST['convoca_gateway_email'] ) );
		}

		if ( '' !== $email_form && '' === $email_actual && filter_var( $email_form, FILTER_VALIDATE_EMAIL ) ) {
			update_post_meta( $pago_id, '_convoca_payer_email', $email_form );
		}

		$selected_method = sanitize_text_field( wp_unslash( $_GET['convoca_gateway_method'] ?? '' ) );
		if ( $selected_method && in_array( $selected_method, array( 'tarjeta', 'bizum' ), true ) ) {
			update_post_meta( $pago_id, '_convoca_method', $selected_method );
			return $this->render_redsys_redirect( $pago_id, $meta, $selected_method );
		}

		if ( $selected_method === 'transferencia' ) {
			update_post_meta( $pago_id, '_convoca_method', 'transferencia' );
			return $this->render_transfer_instructions( $pago_id, $meta );
		}

		// No es plantilla (un pago de socio, de inscripción o una aportación): los
		// métodos son enlaces que llevan el método en la URL, como siempre.
		return $this->render_link_form( $pago_id, $meta, $product_desc, $amount_cents, $suggested_method, $recipient_email, $params, false );
	}

	/**
	 * Uso de un enlace: emite el cobro y lleva al pago.
	 *
	 * El enlace no se toca (sigue con su estado, su caducidad y su token), así que se
	 * puede usar tantas veces como haga falta: cada uso deja su propio registro en
	 * «Todos los Pagos». El cobro se emite al enviar el formulario, no al abrir la
	 * página: una visita (o un rastreador) no deja registros sueltos.
	 *
	 * @param int    $enlace_id        ID del enlace (plantilla).
	 * @param array<string, mixed> $meta             Metadatos del enlace.
	 * @param string $product_desc     Concepto del enlace.
	 * @param int    $amount_cents     Importe del enlace en céntimos.
	 * @param string $suggested_method Método sugerido.
	 * @param string $recipient_email  Email de notificación guardado en el enlace.
	 * @param array<string, mixed> $params           Datos adicionales del enlace.
	 */
	private function handle_link_use( int $enlace_id, array $meta, string $product_desc, int $amount_cents, string $suggested_method, string $recipient_email, array $params ): string {
		if ( ! isset( $_POST['convoca_link_nonce'] ) ) {
			// Paso 1: resumen, correo y métodos (botones que envían el formulario).
			return $this->render_link_form( $enlace_id, $meta, $product_desc, $amount_cents, $suggested_method, $recipient_email, $params );
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['convoca_link_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'convoca_link_' . $enlace_id ) ) {
			\Convoca\Core\Logger::warning( "Uso de enlace con nonce inválido. Enlace ID: $enlace_id", 'Gateway/LinkPayment', $enlace_id );

			return $this->render_payment_alert( __( 'La sesión ha caducado. Vuelve a cargar el enlace.', 'convoca-gateway' ) );
		}

		$method = sanitize_text_field( wp_unslash( $_POST['convoca_gateway_method'] ?? '' ) );
		if ( ! in_array( $method, array( 'tarjeta', 'bizum', 'transferencia' ), true ) ) {
			return $this->render_payment_alert( __( 'Elige un método de pago.', 'convoca-gateway' ) );
		}

		$payer_email = sanitize_email( wp_unslash( $_POST['convoca_gateway_email'] ?? $recipient_email ) );

		$cobro = Pago_Cobros::emitir_del_enlace( $enlace_id, $meta, $method, $payer_email );
		if ( is_wp_error( $cobro ) ) {
			return $this->render_payment_alert( $cobro->get_error_message() );
		}

		$meta_cobro = CPT_Pago::get_meta( $cobro );

		return ( 'transferencia' === $method )
			? $this->render_transfer_instructions( $cobro, $meta_cobro )
			: $this->render_redsys_redirect( $cobro, $meta_cobro, $method );
	}


	/**
	 * Aviso sencillo dentro de la página de pago.
	 */
	private function render_payment_alert( string $mensaje ): string {
		return $this->compact_html(
			'<div class="conv-payment-wrapper"><div class="convoca-alert convoca-alert--danger">' . esc_html( $mensaje ) . '</div></div>'
		);
	}

	/**
	 * Render payment form for link-generated payments.
	 *
	 * @param array<string, mixed> $meta
	 * @param array<string, mixed> $params
	 */
	private function render_link_form( int $pago_id, array $meta, string $product_desc, int $amount_cents, string $suggested_method, string $recipient_email, array $params, bool $es_plantilla = true ): string {
		$amount_display = CPT_Pago::format_amount( $amount_cents );
		$base_url       = self::build_payment_url( $pago_id, (string) get_post_meta( $pago_id, '_convoca_link_key', true ) );

		$settings         = get_option( 'convoca_gateway_settings', array() );
		$transfer_enabled = ! empty( $settings['iban'] );
		$bizum_enabled    = ! empty( Redsys_Client::merchant_code() );

		// Suggested badge: honor the payment's own method only if that method
		// is actually available (e.g. don't suggest transferencia without IBAN).
		$suggested = '';
		if ( $suggested_method === 'tarjeta' ) {
			$suggested = 'tarjeta';
		} elseif ( $suggested_method === 'bizum' && $bizum_enabled ) {
			$suggested = 'bizum';
		} elseif ( $suggested_method === 'transferencia' && $transfer_enabled ) {
			$suggested = 'transferencia';
		}

		ob_start();
		?>
		<div class="conv-payment-wrapper convoca-form" role="region" aria-label="Formulario de pago">
			<div class="conv-payment-summary">
				<h3>Resumen del pago</h3>
				<div class="conv-amount"><?php echo esc_html( $amount_display ); ?></div>
				<?php if ( $product_desc ) : ?>
					<p class="conv-desc"><?php echo esc_html( $product_desc ); ?></p>
				<?php endif; ?>
			</div>

			<?php if ( ! empty( $params ) ) : ?>
			<div class="conv-params">
				<h4>Datos adicionales</h4>
				<ul class="conv-params-list">
					<?php foreach ( $params as $k => $v ) : ?>
					<li><span class="conv-param-key"><?php echo esc_html( $k ); ?>:</span> <span class="conv-param-value"><?php echo esc_html( $v ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php endif; ?>

			<form method="post" action="" class="conv-link-form">
				<?php wp_nonce_field( 'convoca_pay_' . $pago_id, 'convoca_pay_nonce' ); ?>
				<?php if ( $es_plantilla ) : ?>
					<?php wp_nonce_field( 'convoca_link_' . $pago_id, 'convoca_link_nonce' ); ?>
				<?php endif; ?>

				<div class="conv-email-field">
					<label for="convoca_gateway_email"><?php esc_html_e( 'Email de notificación', 'convoca-gateway' ); ?></label>
					<input type="email" name="convoca_gateway_email" id="convoca_gateway_email" value="<?php echo esc_attr( $recipient_email ); ?>" class="regular-text">
					<p class="conv-help"><?php esc_html_e( 'Si lo indicas, te enviamos el recibo del pago a este correo.', 'convoca-gateway' ); ?></p>
				</div>

				<?php
				// Tarjetas compartidas: tarjeta y Bizum en paralelo, transferencia a lo ancho.
				// En un enlace son botones que envían el formulario: el cobro se emite al
				// pulsar, no al abrir la página (una visita no deja registros de pago).
				echo $this->render_method_picker( $base_url, __( 'Selecciona un método de pago', 'convoca-gateway' ), array(), $suggested, $es_plantilla ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Marcado propio, ya escapado.
				?>
			</form>
		</div>
		<?php wp_enqueue_style( 'convoca-gateway' ); ?>
		<?php
		return $this->compact_html( (string) ob_get_clean() );
	}

	/** Evita repetir el mismo bloque de CSS en una página. */
	private static bool $methods_css_printed = false;

	/*
	 * ── Selector de método de pago (compartido) ────────────────────────────
	 *
	 * Un único sitio define qué métodos hay y cómo se pintan, para que el
	 * enlace de pago y el de donativo no se separen con el tiempo.
	 */

	/**
	 * Métodos de pago disponibles según la configuración del sitio.
	 *
	 * Tarjeta y Bizum dependen de Redsys; la transferencia, del IBAN.
	 *
	 * @return array<string, array{icon: string, label: string, desc: string, wide: bool}>
	 */
	private function enabled_methods(): array {
		$settings = get_option( 'convoca_gateway_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();

		$redsys   = '' !== Redsys_Client::merchant_code() && '' !== Redsys_Client::secret_key();
		$transfer = ! empty( $settings['iban'] );

		$methods = array();

		if ( $redsys ) {
			$methods['tarjeta'] = array(
				'icon'  => '💳',
				'label' => __( 'Tarjeta', 'convoca-gateway' ),
				'desc'  => __( 'Visa, Mastercard, etc.', 'convoca-gateway' ),
				'wide'  => false,
			);
			$methods['bizum']   = array(
				'icon'  => '📱',
				'label' => __( 'Bizum', 'convoca-gateway' ),
				'desc'  => __( 'Pago instantáneo con tu móvil', 'convoca-gateway' ),
				'wide'  => false,
			);
		}

		if ( $transfer ) {
			$methods['transferencia'] = array(
				'icon'  => '🍀',
				'label' => __( 'Transferencia', 'convoca-gateway' ),
				'desc'  => __( 'Ingresa desde tu banco', 'convoca-gateway' ),
				'wide'  => true,
			);
		}

		return $methods;
	}

	/**
	 * Método elegido en la petición actual, ya validado contra los disponibles.
	 *
	 * Llega por el enlace de la tarjeta (GET) en el paso 1 y por el campo
	 * oculto del formulario (POST) en el paso 2. Un slug desconocido o un
	 * método no disponible se tratan como "sin elegir".
	 */
	private function requested_method(): string {
		$raw = $_GET['convoca_gateway_method'] ?? ( $_POST['convoca_gateway_method'] ?? '' );
		$raw = is_string( $raw ) ? wp_unslash( $raw ) : '';

		if ( '' === $raw ) {
			return '';
		}

		return array_key_exists( $raw, $this->enabled_methods() ) ? $raw : '';
	}

	/**
	 * Qué se ve cuando no hay ningún método de pago disponible.
	 *
	 * Defecto medido con ojos de usuario nuevo (recorrido a ciegas, pasada 9 del gauntlet): el alta
	 * de socio terminaba en «No hay ningún método de pago disponible. Contacta con la entidad.» y
	 * **ahí se acababa todo** — sin decir qué falta, sin decir si el alta se había registrado y sin
	 * un solo botón. Un callejón sin salida en el último paso del recorrido.
	 *
	 * Ahora hay tres cosas distintas, según quién mire:
	 *  1. **Qué ha pasado**: el alta queda registrada y pendiente de pago; no se ha perdido nada.
	 *  2. **Qué falta** y dónde se arregla, si quien mira puede arreglarlo (`manage_options`); para
	 *     un socio o un visitante esa lista no le sirve de nada y se le dice a quién escribir.
	 *  3. **Por dónde seguir**: un enlace de vuelta, que es lo que convierte el aviso en una salida.
	 *
	 * @return string HTML.
	 */
	private function render_sin_metodos(): string {
		$faltan = array();
		if ( '' === Redsys_Client::merchant_code() || '' === Redsys_Client::secret_key() ) {
			$faltan[] = __( 'las credenciales de la pasarela (código de comercio y clave secreta)', 'convoca-gateway' );
		}
		$ajustes = get_option( 'convoca_gateway_settings', array() );
		if ( empty( $ajustes['iban'] ) ) {
			$faltan[] = __( 'una cuenta bancaria para las transferencias', 'convoca-gateway' );
		}

		$salida  = '<div class="convoca-alert convoca-alert--warning">';
		$salida .= '<p><strong>' . esc_html__( 'No hay ningún método de pago disponible. Contacta con la entidad.', 'convoca-gateway' ) . '</strong></p>';
		$salida .= '<p>' . esc_html__( 'Tu alta no se ha perdido: queda registrada y pendiente de pago. La entidad la verá en su panel.', 'convoca-gateway' ) . '</p>';

		if ( current_user_can( 'manage_options' ) ) {
			$salida .= '<p>' . esc_html__( 'Para quien administra el sitio: falta configurar', 'convoca-gateway' ) . ' ' . esc_html( implode( ' ' . __( 'y', 'convoca-gateway' ) . ' ', $faltan ) ) . '.</p>';
			$salida .= '<p><a class="convoca-btn convoca-btn-primary" href="' . esc_url( admin_url( 'admin.php?page=conv-gateway-settings' ) ) . '">' . esc_html__( 'Abrir los ajustes de pago', 'convoca-gateway' ) . '</a></p>';
		}

		$volver  = apply_filters( 'convoca_gateway_volver_url', home_url( '/' ) );
		$salida .= '<p><a class="convoca-btn convoca-btn-outline" href="' . esc_url( $volver ) . '">' . esc_html__( 'Volver al inicio', 'convoca-gateway' ) . '</a></p>';
		$salida .= '</div>' . $this->methods_css();

		return $salida;
	}

	/**
	 * Tarjetas grandes de método de pago: tarjeta y Bizum en paralelo,
	 * transferencia a lo ancho debajo.
	 *
	 * @param string $base_url  URL del paso 1 (sin convoca_gateway_method).
	 * @param array<string, mixed> $args      Argumentos extra que añadir a cada enlace.
	 * @param string $suggested Slug a destacar con la etiqueta «Recomendado».
	 */
	private function render_method_cards( string $base_url, array $args = array(), string $suggested = '', bool $enviar_formulario = false ): string {
		$methods = $this->enabled_methods();

		if ( empty( $methods ) ) {
			return $this->render_sin_metodos();
		}

		ob_start();
		?>
		<div class="conv-methods">
			<?php foreach ( $methods as $slug => $method ) : ?>
				<?php
				$url   = add_query_arg( array_merge( array( 'convoca_gateway_method' => $slug ), $args ), $base_url );
				$class = 'conv-method conv-method-card conv-method--' . $slug;
				if ( $method['wide'] ) {
					$class .= ' conv-method-card--wide';
				}
				if ( $slug === $suggested ) {
					$class .= ' conv-method--suggested';
				}
				?>
				<?php if ( $enviar_formulario ) : ?>
					<button type="submit" name="convoca_gateway_method" value="<?php echo esc_attr( $slug ); ?>" class="<?php echo esc_attr( $class ); ?>">
						<span class="conv-method-icon"><?php echo esc_html( $method['icon'] ); ?></span>
						<span class="conv-method-text">
							<span class="conv-method-label"><?php echo esc_html( $method['label'] ); ?></span>
							<span class="conv-method-desc"><?php echo esc_html( $method['desc'] ); ?></span>
						</span>
						<?php if ( $slug === $suggested ) : ?>
							<span class="conv-method-badge"><?php esc_html_e( 'Recomendado', 'convoca-gateway' ); ?></span>
						<?php endif; ?>
					</button>
				<?php else : ?>
					<a href="<?php echo esc_url( $url ); ?>" class="<?php echo esc_attr( $class ); ?>">
						<span class="conv-method-icon"><?php echo esc_html( $method['icon'] ); ?></span>
						<span class="conv-method-text">
							<span class="conv-method-label"><?php echo esc_html( $method['label'] ); ?></span>
							<span class="conv-method-desc"><?php echo esc_html( $method['desc'] ); ?></span>
						</span>
						<?php if ( $slug === $suggested ) : ?>
							<span class="conv-method-badge"><?php esc_html_e( 'Recomendado', 'convoca-gateway' ); ?></span>
						<?php endif; ?>
					</a>
				<?php endif; ?>
			<?php endforeach; ?>
		</div>
		<?php
		echo $this->methods_css(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS estático del propio plugin.
		return $this->compact_html( (string) ob_get_clean() );
	}

	/**
	 * Selector completo: título + tarjetas.
	 *
	 * @param string $base_url  URL del paso 1 (sin convoca_gateway_method).
	 * @param string $heading   Título del selector.
	 * @param array<string, mixed> $args      Argumentos extra que añadir a cada enlace.
	 * @param string $suggested Slug a destacar, si procede.
	 */
	private function render_method_picker( string $base_url, string $heading, array $args = array(), string $suggested = '', bool $enviar_formulario = false ): string {
		return $this->compact_html(
			'<h4 class="conv-methods-heading">' . esc_html( $heading ) . '</h4>' .
			$this->render_method_cards( $base_url, $args, $suggested, $enviar_formulario )
		);
	}

	/**
	 * Bloque del método ya elegido, con enlace para cambiarlo (paso 2).
	 *
	 * @param string $method   Slug elegido.
	 * @param string $base_url URL del paso 1, para volver a elegir.
	 */
	private function render_chosen_method( string $method, string $base_url ): string {
		$methods = $this->enabled_methods();

		if ( ! isset( $methods[ $method ] ) ) {
			return '';
		}

		ob_start();
		?>
		<div class="conv-chosen-method">
			<span class="conv-chosen-icon"><?php echo esc_html( $methods[ $method ]['icon'] ); ?></span>
			<span class="conv-chosen-label"><?php echo esc_html( $methods[ $method ]['label'] ); ?></span>
			<a class="conv-chosen-change" href="<?php echo esc_url( remove_query_arg( 'convoca_gateway_method', $base_url ) ); ?>">
				<?php esc_html_e( 'Cambiar método', 'convoca-gateway' ); ?>
			</a>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Quita los saltos de línea entre etiquetas del HTML generado.
	 *
	 * WordPress pasa el contenido por wpautop: un salto entre dos etiquetas se
	 * convierte en <br> (o en <p>) y desmonta la rejilla de las tarjetas. Pasó
	 * en la página de pago de demo, que usa el editor clásico; en Ejemplo, con
	 * bloques, no se reproducía.
	 */
	private function compact_html( string $html ): string {
		return (string) preg_replace( '/>\s+</', '><', $html );
	}

	/**
	 * CSS de las tarjetas de método. Se imprime una sola vez por petición.
	 */
	private function methods_css(): string {
		if ( self::$methods_css_printed ) {
			return '';
		}

		self::$methods_css_printed = true;

		// El CSS vive en assets/css/gateway.css. Antes era un <style> de 133 líneas aquí,
		// impreso en el cuerpo de la página: no se cachea y no hay dónde buscarlo.
		wp_enqueue_style( 'convoca-gateway' );

		return '';
	}

	/**
	 * Formulario de donativo: importe libre, email opcional y método de pago.
	 *
	 * Se rellena en dos pantallas: primero el método (paso 1, enlaces) y luego
	 * el importe y el correo (paso 2, envío). Es reutilizable: cada envío crea
	 * un pago propio (ver handle_donation_submission), de modo que el enlace
	 * sirve para tantas aportaciones como quiera hacer la gente.
	 *
	 * @param int    $pago_id Enlace de donativo (registro plantilla).
	 * @param array<string, mixed> $meta    Metadatos del enlace.
	 * @param string $error   Mensaje de error a mostrar.
	 * @param string $amount  Importe tecleado, para repoblarlo si hubo error.
	 * @param string $email   Email tecleado, para repoblarlo si hubo error.
	 * @return string HTML.
	 */
	private function render_donation_form( int $pago_id, array $meta, string $error = '', string $amount = '', string $email = '' ): string {
		unset( $meta );

		$concepto = get_post_meta( $pago_id, '_convoca_product_desc', true );
		$concepto = $concepto ?: __( 'Donativo', 'convoca-gateway' );

		$params = get_post_meta( $pago_id, '_convoca_params', true );
		$params = is_array( $params ) ? $params : array();

		$method  = $this->requested_method();
		$methods = $this->enabled_methods();
		$token   = (string) get_post_meta( $pago_id, '_convoca_link_key', true );
		$base    = $token ? self::build_payment_url( $pago_id, $token ) : remove_query_arg( 'convoca_gateway_method' );

		return $this->compact_html(
			Payment_Views::donacion(
				array(
					'pago_id'         => $pago_id,
					'concepto'        => $concepto,
					'params'          => $params,
					'metodo'          => $method,
					'base'            => $base,
					'error'           => $error,
					'importe'         => $amount,
					'correo'          => $email,
					'etiqueta_metodo' => $methods[ $method ]['label'] ?? '',
					'picker'          => '' === $method ? $this->render_method_picker( $base, __( 'Selecciona un método de pago', 'convoca-gateway' ) ) : '',
					'elegido'         => '' === $method ? '' : $this->render_chosen_method( $method, $base ),
				)
			)
		);
	}

	/**
	 * Procesa el formulario de donativo: crea un pago con el importe elegido.
	 *
	 * El registro de pago se crea aquí y no en el enlace, para que cada aportación
	 * tenga su propia orden de Redsys, su recibo y su fila en el listado.
	 *
	 * @param int $pago_id Enlace de donativo.
	 * @return string HTML (redirección al pago, o el formulario con el error).
	 */
	private function handle_donation_submission( int $pago_id ): string {
		if ( ! $this->pago_anonimo_permitido() ) {
			return $this->render_donation_form( $pago_id, CPT_Pago::get_meta( $pago_id ), __( 'Demasiadas solicitudes de pago. Inténtalo de nuevo más tarde.', 'convoca-gateway' ) );
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['convoca_donation_nonce'] ?? '' ) );
		if ( ! wp_verify_nonce( $nonce, 'convoca_donation_' . $pago_id ) ) {
			return $this->render_donation_form( $pago_id, CPT_Pago::get_meta( $pago_id ), __( 'La sesión ha caducado. Vuelve a intentarlo.', 'convoca-gateway' ) );
		}

		$amount = (float) str_replace( ',', '.', (string) wp_unslash( $_POST['convoca_donation_amount'] ?? '' ) );
		$email  = sanitize_email( wp_unslash( $_POST['convoca_donation_email'] ?? '' ) );
		$method = $this->requested_method();

		$raw_amount = (string) wp_unslash( $_POST['convoca_donation_amount'] ?? '' );

		if ( $amount < 0.50 ) {
			return $this->render_donation_form(
				$pago_id,
				CPT_Pago::get_meta( $pago_id ),
				__( 'El importe mínimo es de 0,50 €.', 'convoca-gateway' ),
				$raw_amount,
				$email
			);
		}

		if ( '' !== $email && ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return $this->render_donation_form(
				$pago_id,
				CPT_Pago::get_meta( $pago_id ),
				__( 'El email no es válido.', 'convoca-gateway' ),
				$raw_amount,
				$email
			);
		}

		if ( '' === $method ) {
			return $this->render_donation_form(
				$pago_id,
				CPT_Pago::get_meta( $pago_id ),
				__( 'Elige un método de pago.', 'convoca-gateway' ),
				$raw_amount,
				$email
			);
		}

		$concepto = get_post_meta( $pago_id, '_convoca_product_desc', true );
		$concepto = $concepto ?: __( 'Donativo', 'convoca-gateway' );

		$pago = CPT_Pago::create_link_payment(
			array(
				'amount'         => $amount,
				'concepto'       => $concepto,
				'method'         => $method,
				'payer_email'    => $email,
				// Donativo: el recibo se envía siempre que haya email, sin depender
				// del aviso general de confirmaciones del plugin.
				'receipt_always' => ( '' !== $email ) ? '1' : '',
				'es_donacion'    => '1',
				'expires_at'     => 'never',
				'origin'         => 'donativo',
				'origin_id'      => $pago_id,
			)
		);

		if ( is_wp_error( $pago ) ) {
			return $this->render_donation_form( $pago_id, CPT_Pago::get_meta( $pago_id ), $pago->get_error_message(), $raw_amount, $email );
		}

		// Correo escrito en el formulario, sin verificar: no se manda recordatorio.
		update_post_meta( (int) $pago, '_convoca_email_sin_verificar', '1' );

		\Convoca\Core\Logger::info(
			sprintf(
				'Donativo desde el enlace #%d: pago #%d por %s€ (%s).',
				$pago_id,
				$pago,
				number_format( $amount, 2, ',', '.' ),
				$method
			),
			'Gateway/Donation',
			$pago
		);

		$token = get_post_meta( $pago, '_convoca_link_key', true );
		$url   = add_query_arg( array( 'convoca_gateway_method' => $method ), self::build_payment_url( $pago, $token ) );

		return '<script>window.location.href="' . esc_url_raw( $url ) . '";</script>' .
			'<div class="convoca-alert convoca-alert--info">' .
			esc_html__( 'Redirigiendo al pago seguro... Si no eres redirigido,', 'convoca-gateway' ) .
			' <a href="' . esc_url( $url ) . '">' . esc_html__( 'haz clic aquí', 'convoca-gateway' ) . '</a>.</div>';
	}

	/**
	 * Render bank transfer instructions.
	 *
	 * @param array<string, mixed> $meta
	 */
	private function render_transfer_instructions( int $pago_id, array $meta ): string {
		return ( new Payment_Forms() )->transferencia(
			$pago_id,
			$meta,
			array(
				'upload_success' => $this->upload_success,
				'upload_error'   => $this->upload_error,
			)
		);
	}

	/**
	 * Handle proof of payment upload.
	 */
	private function handle_proof_upload( int $pago_id ): bool|\WP_Error {
		$uploaded_file = $this->fichero_justificante();
		if ( is_wp_error( $uploaded_file ) ) {
			return $uploaded_file;
		}

		// Delete previous file if exists.
		$old_url = get_post_meta( $pago_id, '_convoca_proof_file', true );
		if ( $old_url ) {
			$upload_dir = wp_upload_dir();
			$old_path   = str_replace( $upload_dir['baseurl'], $upload_dir['basedir'], (string) $old_url );
			if ( file_exists( $old_path ) ) {
				wp_delete_file( $old_path );
			}
		}

		$movefile = wp_handle_upload( $uploaded_file, array( 'test_form' => false ) );

		if ( isset( $movefile['error'] ) ) {
			return new \WP_Error( 'upload_error', $movefile['error'] );
		}

		update_post_meta( $pago_id, '_convoca_proof_file', $movefile['url'] );
		$this->proteger_directorio_subidas();

		$notes  = (string) get_post_meta( $pago_id, '_convoca_notes', true );
		$notes .= "\n\n[USER] Justificante de pago adjuntado el " . wp_date( 'd/m/Y H:i' ) . ': ' . $movefile['url'];
		update_post_meta( $pago_id, '_convoca_notes', $notes );

		\Convoca\Core\Logger::info( "Justificante de pago subido para Pago #$pago_id", 'Gateway/ProofUpload', $pago_id );

		return true;
	}

	/**
	 * Valida el fichero del justificante y le pone un nombre seguro.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private function fichero_justificante(): array|\WP_Error {
		if ( empty( $_FILES['convoca_gateway_proof_file']['name'] ) ) {
			return new \WP_Error( 'no_file', 'No se ha seleccionado ningún archivo.' );
		}

		$file = $_FILES['convoca_gateway_proof_file'];
		$max  = min( 5 * 1024 * 1024, wp_max_upload_size() );
		if ( (int) $file['size'] > $max ) {
			/* translators: %s: Maximum file size in megabytes */
			return new \WP_Error( 'file_too_large', sprintf( esc_html__( 'El archivo es demasiado grande. El límite es de %sMB.', 'convoca-gateway' ), $max / 1024 / 1024 ) );
		}

		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$filetype = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		if ( ! $filetype['type'] || ! $filetype['ext'] ) {
			return new \WP_Error( 'invalid_type', 'El tipo de archivo no está permitido. Solo se aceptan PDF, JPG y PNG.' );
		}

		$permitidos = array( 'application/pdf', 'image/jpeg', 'image/png' );
		if ( ! in_array( $filetype['type'], $permitidos, true ) ) {
			return new \WP_Error( 'invalid_mime', 'El contenido del archivo no coincide con una extensión permitida.' );
		}

		// Nombre nuevo con UUID: el original no puede arrastrar rutas.
		$file['name'] = wp_generate_uuid4() . '.' . $filetype['ext'];

		if ( function_exists( 'mime_content_type' ) && ! in_array( (string) mime_content_type( $file['tmp_name'] ), $permitidos, true ) ) {
			return new \WP_Error( 'invalid_mime', 'El contenido del archivo no coincide con su extensión o no es un tipo permitido.' );
		}

		return $file;
	}

	/**
	 * Protege la carpeta de subidas sin directivas que rompan PHP-FPM.
	 *
	 * `php_flag` es de mod_php: con PHP-FPM el Apache del sitio devuelve 500 en cuanto
	 * aparece un `.htaccess` con ella (auditoría 2026-12, gateway#63).
	 */
	private function proteger_directorio_subidas(): void {
		$upload_dir    = wp_upload_dir();
		$htaccess_path = $upload_dir['basedir'] . '/.htaccess';
		$contenido     = "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar)$\">\n    Require all denied\n</FilesMatch>\n";

		if ( file_exists( $htaccess_path ) && ! str_contains( (string) file_get_contents( $htaccess_path ), 'php_flag' ) ) {
			return;
		}

		file_put_contents( $htaccess_path, $contenido ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- fichero de configuración del servidor.
	}

	/**
	 * Límite de creación de pagos anónimos por conexión.
	 *
	 * Sin él, un bot crea pagos con correos ajenos y conceptos arbitrarios, y el recordatorio de
	 * «pago sin completar» acaba saliendo del dominio de la entidad hacia esas direcciones
	 * (auditoría 2026-12, gateway#65). Los usuarios con sesión no pasan por el límite.
	 *
	 * @return bool
	 */
	private function pago_anonimo_permitido(): bool {
		if ( is_user_logged_in() ) {
			return true;
		}

		if ( ! class_exists( '\Convoca\Core\Utils' ) ) {
			return true; // Núcleo anterior: no se puede medir, no se bloquea el pago.
		}

		return \Convoca\Core\Utils::check_rate_limit( 'gateway_pago_anonimo', 5, HOUR_IN_SECONDS );
	}

	/**
	 * Render a manual payment form when no link is provided.
	 */
	private function render_manual_form( string $error = '' ): string {
		// Sin esto la pantalla de pago salía sin ninguna hoja de estilos del plugin: los campos heredaban
		// los del tema y quedaban amontonados y con anchos distintos.
		wp_enqueue_style( 'convoca-gateway' );

		// Aquí **no** se arranca la prueba: se arranca al crear el primer cobro (CPT_Pago::create).
		// Abrir la página no es cobrar, y un rastreador gastaba la prueba sin que nadie cobrara (#66).
		if ( ! License_Gate::puede_cobrar() ) {
			return '<div class="convoca-alert convoca-alert--info">' . esc_html( License_Gate::aviso_publico() ) . '</div>';
		}

		$method  = $this->requested_method();
		$methods = $this->enabled_methods();
		$base    = (string) ( get_permalink() ?: self::get_payment_page_url() );

		ob_start();
		?>
		<div class="conv-payment-wrapper convoca-form convoca-card card-glass">
			<div class="conv-payment-summary">
				<h3 class="text-gradient"><?php esc_html_e( 'Emitir Pago Nuevo', 'convoca-gateway' ); ?></h3>
				<p><?php esc_html_e( 'Introduce los datos para realizar un pago seguro.', 'convoca-gateway' ); ?></p>
			</div>

			<?php if ( $error ) : ?>
				<div class="convoca-alert convoca-alert--danger"><?php echo esc_html( $error ); ?></div>
			<?php endif; ?>

			<?php if ( '' === $method ) : ?>
				<?php
				// Paso 1: método de pago. Los datos del pago llegan después.
				echo $this->render_method_picker( $base, __( 'Selecciona un método de pago', 'convoca-gateway' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Marcado propio, ya escapado.
				?>
			<?php else : ?>
				<?php echo $this->render_chosen_method( $method, $base ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Marcado propio, ya escapado. ?>

				<form method="post" action="" class="conv-manual-form">
					<?php wp_nonce_field( 'convoca_gateway_manual_payment_action', 'convoca_gateway_manual_nonce' ); ?>
					<input type="hidden" name="convoca_gateway_manual_payment" value="1">
					<input type="hidden" name="convoca_gateway_method" value="<?php echo esc_attr( $method ); ?>">

					<div class="form-group">
						<label for="amount"><?php esc_html_e( 'Importe (€)', 'convoca-gateway' ); ?></label>
						<input type="number" name="amount" id="amount" step="0.01" min="0.50" placeholder="0,00" inputmode="decimal" required>
					</div>

					<div class="form-group">
						<label for="description"><?php esc_html_e( 'Concepto o Actividad', 'convoca-gateway' ); ?></label>
						<input type="text" name="description" id="description" placeholder="<?php esc_attr_e( 'Ej: Inscripción Taller Aves', 'convoca-gateway' ); ?>" required>
					</div>

					<div class="form-group">
						<label for="email"><?php esc_html_e( 'Email para el recibo', 'convoca-gateway' ); ?></label>
						<input type="email" name="email" id="email" placeholder="tu@email.com" required>
					</div>

					<div class="form-actions">
						<button type="submit" class="wp-block-button__link">
							<?php
							printf(
								/* translators: %s: payment method label (Tarjeta, Bizum o Transferencia). */
								esc_html__( 'Continuar con %s', 'convoca-gateway' ),
								esc_html( $methods[ $method ]['label'] )
							);
							?>
							&rarr;
						</button>
					</div>

					<?php echo $this->privacy_notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Marcado propio, ya escapado. ?>
				</form>
			<?php endif; ?>

			<p class="conv-security-note">
				<?php if ( 'transferencia' === $method ) : ?>
					🍀 <?php esc_html_e( 'Al continuar te mostraremos los datos para hacer el ingreso.', 'convoca-gateway' ); ?>
				<?php else : ?>
					🔒 <?php esc_html_e( 'Pago seguro gestionado por Redsys. No almacenamos tus datos bancarios.', 'convoca-gateway' ); ?>
				<?php endif; ?>
			</p>
		</div>
		<?php
		return $this->compact_html( (string) ob_get_clean() );
	}

	/**
	 * Aviso de privacidad que se muestra en el formulario, antes del botón.
	 *
	 * Deber de información (art. 13 RGPD) en el momento de recoger los datos. NO es una casilla de
	 * consentimiento: el pago se apoya en la ejecución de un contrato (art. 6.1.b), y una casilla de
	 * «acepto la política» no aporta base jurídica. El texto es de cada instalación —el responsable del
	 * tratamiento lo es— así que se configura en los ajustes y aquí solo se pinta.
	 */
	private function privacy_notice(): string {
		$settings = get_option( 'convoca_gateway_settings', array() );
		$texto    = trim( (string) ( $settings['privacidad_texto'] ?? '' ) );

		if ( '' === $texto ) {
			$texto = sprintf(
				/* translators: %s: site name (the data controller). */
				__( 'Responsable: %s. Finalidad: gestionar tu pago y enviarte el justificante. Base jurídica: ejecución del contrato. Destinatarios: la pasarela de pago y la entidad bancaria. Puedes ejercer tus derechos de acceso, rectificación, supresión, limitación, portabilidad y oposición ante el responsable.', 'convoca-gateway' ),
				(string) get_bloginfo( 'name' )
			);
		}

		$url = trim( (string) ( $settings['privacidad_url'] ?? '' ) );
		if ( '' === $url ) {
			$url = (string) \get_privacy_policy_url();
		}

		$html  = '<div class="conv-privacy">';
		$html .= '<p class="conv-privacy-title">' . esc_html__( 'Información sobre tus datos', 'convoca-gateway' ) . '</p>';
		$html .= '<p class="conv-privacy-note">' . esc_html( $texto );

		if ( '' !== $url ) {
			$html .= ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">'
				. esc_html__( 'Política de privacidad', 'convoca-gateway' ) . '</a>';
		}

		return $html . '</p></div>';
	}

	/**
	 * Handle the manual form submission.
	 */
	private function handle_manual_payment_submission(): string {
		if ( ! $this->pago_anonimo_permitido() ) {
			return $this->render_manual_form( __( 'Demasiadas solicitudes de pago. Inténtalo de nuevo más tarde.', 'convoca-gateway' ) );
		}

		if ( ! License_Gate::puede_cobrar() ) {
			return '<div class="convoca-alert convoca-alert--info">' . esc_html( License_Gate::aviso_publico() ) . '</div>';
		}

		$amount = (float) str_replace( ',', '.', wp_unslash( $_POST['amount'] ?? 0 ) );
		$desc   = sanitize_text_field( wp_unslash( $_POST['description'] ?? '' ) );
		$email  = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$method = $this->requested_method();

		if ( '' === $method ) {
			return $this->render_manual_form( __( 'Elige un método de pago.', 'convoca-gateway' ) );
		}

		if ( $amount < 0.50 ) {
			return $this->render_manual_form( 'El importe mínimo es de 0,50€.' );
		}

		if ( empty( $desc ) || empty( $email ) ) {
			return $this->render_manual_form( 'Todos los campos son obligatorios.' );
		}

		$pago_id = CPT_Pago::create_link_payment(
			array(
				'amount'     => $amount,
				'concepto'   => $desc,
				'email'      => $email,
				'method'     => $method,
				'expires_at' => 'never',
				// Un cobro del formulario no es un enlace: si no se distingue, aparece
				// en el listado de enlaces y desaparece del de pagos.
				'origin'     => 'manual',
			)
		);

		if ( is_wp_error( $pago_id ) ) {
			return $this->render_manual_form( $pago_id->get_error_message() );
		}

		// El correo lo ha escrito quien rellenó el formulario, no se ha verificado.
		update_post_meta( $pago_id, '_convoca_email_sin_verificar', '1' );

		$token = get_post_meta( $pago_id, '_convoca_link_key', true );
		$url   = add_query_arg( array( 'convoca_gateway_method' => $method ), self::build_payment_url( $pago_id, $token ) );

		return '<script>window.location.href="' . esc_url_raw( $url ) . '";</script>' .
				'<div class="convoca-alert convoca-alert--info">Generando orden de pago... Si no eres redirigido, <a href="' . esc_url( $url ) . '">haz clic aquí</a>.</div>';
	}

	/**
	 * Procesa la subida del justificante con el pago ya acreditado.
	 *
	 * @param int    $pago_id   Pago.
	 * @param int    $legacy_ts Marca de tiempo del enlace legacy (0 si no lo es).
	 * @param string $key       Clave recibida.
	 * @return void
	 */
	private function procesar_justificante( int $pago_id, int $legacy_ts, string $key ): void {
		$meta_actual = $pago_id > 0 ? CPT_Pago::get_meta( $pago_id ) : array();
		$autorizado  = $pago_id > 0 && (
			$this->return_request_is_authorized( $pago_id )
			|| ( $legacy_ts > 0 && $this->legacy_link_is_valid( $pago_id, $legacy_ts, $key ) )
		);

		if ( ! $autorizado ) {
			$this->upload_error = __( 'Enlace de pago no válido. Abre el enlace que recibiste para adjuntar el justificante.', 'convoca-gateway' );
			return;
		}
		if ( 'transferencia' !== (string) ( $meta_actual['method'] ?? '' ) ) {
			$this->upload_error = __( 'El justificante solo se admite en un pago por transferencia.', 'convoca-gateway' );
			return;
		}
		if ( 'pending' !== (string) ( $meta_actual['status'] ?? '' ) ) {
			$this->upload_error = __( 'Este pago ya no admite justificante.', 'convoca-gateway' );
			return;
		}

		$upload_result = $this->handle_proof_upload( $pago_id );
		if ( is_wp_error( $upload_result ) ) {
			$this->upload_error = $upload_result->get_error_message();
		} else {
			$this->upload_success = true;
		}
	}

	/**
	 * ¿La clave es la firma válida del enlace legacy?
	 *
	 * @param int    $pago_id Pago.
	 * @param int    $ts      Marca de tiempo del enlace.
	 * @param string $key     Clave recibida.
	 * @return bool
	 */
	private function legacy_link_is_valid( int $pago_id, int $ts, string $key ): bool {
		$persistent_hash = hash_hmac( 'sha256', $pago_id . '|' . $ts . '_convoca_payment', Pago_Cobros::salt() );
		$legacy_hash     = wp_hash( $pago_id . '|' . $ts . '_convoca_payment' );

		return hash_equals( $persistent_hash, $key ) || hash_equals( $legacy_hash, $key );
	}

	/**
	 * Render payment page for legacy system (24h expiration).
	 */
	private function render_legacy_payment_page( int $pago_id, int $ts, string $key ): string {
		if ( ! $this->legacy_link_is_valid( $pago_id, $ts, $key ) ) {
			return '<div class="convoca-alert convoca-alert--danger">' . esc_html__( 'Enlace de pago inválido o corrupto.', 'convoca-gateway' ) . '</div>';
		}

		if ( $ts < ( time() - DAY_IN_SECONDS ) ) {
			return '<div class="convoca-alert convoca-alert--warning">' . esc_html__( 'El enlace de pago ha caducado. Por favor, solicita uno nuevo.', 'convoca-gateway' ) . '</div>';
		}

		$meta = CPT_Pago::get_meta( $pago_id );
		if ( $meta['status'] === 'paid' ) {
			return '<div class="convoca-alert convoca-alert--success">' . esc_html__( '✅ Este pago ya ha sido completado.', 'convoca-gateway' ) . '</div>';
		}

		$selected_method = sanitize_text_field( wp_unslash( $_GET['convoca_gateway_method'] ?? '' ) );

		if ( $selected_method && in_array( $selected_method, array( 'tarjeta', 'bizum' ), true ) ) {
			update_post_meta( $pago_id, '_convoca_method', $selected_method );
			return $this->render_redsys_redirect( $pago_id, $meta, $selected_method );
		}

		if ( $selected_method === 'transferencia' ) {
			update_post_meta( $pago_id, '_convoca_method', 'transferencia' );
			return $this->render_transfer_instructions( $pago_id, $meta );
		}

		return $this->render_method_selector( $pago_id, $meta );
	}

	/**
	 * Render payment method selection screen.
	 *
	 * @param array<string, mixed> $meta
	 */
	private function render_method_selector( int $pago_id, array $meta ): string {
		$amount_display = CPT_Pago::format_amount( (int) $meta['amount_cents'] );
		$base_url       = self::build_payment_url( $pago_id );

		$settings         = get_option( 'convoca_gateway_settings', array() );
		$transfer_enabled = ! empty( $settings['iban'] );
		$bizum_enabled    = ! empty( Redsys_Client::merchant_code() );

		ob_start();
		?>
		<div class="conv-payment-wrapper conv-payment-wrapper--compacto convoca-form" role="region" aria-label="Selección de método de pago">
			<div class="conv-payment-summary">
				<h3>Resumen del pago</h3>
				<div class="conv-amount">
					<?php echo esc_html( $amount_display ); ?>
				</div>
				<?php if ( $meta['product_desc'] ) : ?>
					<p class="conv-desc">
						<?php echo esc_html( $meta['product_desc'] ); ?>
					</p>
				<?php endif; ?>
			</div>

			<?php
			// Tarjetas compartidas con el resto de flujos de pago.
			echo $this->render_method_picker( self::build_payment_url( $pago_id ), __( 'Selecciona un método de pago', 'convoca-gateway' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Marcado propio, ya escapado.
			?>

			<p class="conv-security-note">
				<?php
				/**
				 * Filter the bank/entity name shown in the payment security note.
				 *
				 * @param string $entity Translatable entity label.
				 */
				$convoca_entity = apply_filters( 'convoca_gateway_bank_entity', __( 'tu entidad bancaria', 'convoca-gateway' ) );
				?>
				🔒
				<?php
				/* translators: %s: name of the user's bank entity (filterable). */
				echo esc_html( sprintf( __( 'Pago seguro gestionado por Redsys (%s).', 'convoca-gateway' ), $convoca_entity ) );
				?>
				<?php esc_html_e( 'Tus datos bancarios nunca pasan por nuestro servidor.', 'convoca-gateway' ); ?>
			</p>
		</div>
		<?php wp_enqueue_style( 'convoca-gateway' ); ?>
		<?php
		return $this->compact_html( (string) ob_get_clean() );
	}

	/**
	 * Render the Redsys auto-submit redirect.
	 *
	 * @param array<string, mixed> $meta
	 */
	private function render_redsys_redirect( int $pago_id, array $meta, string $method ): string {
		// Check if already paid to prevent double payment attempts.
		if ( ( $meta['status'] ?? '' ) === 'paid' ) {
			return '<div class="convoca-alert convoca-alert--success">' . esc_html__( '✅ Este pago ya ha sido completado correctamente. No es necesario realizarlo de nuevo.', 'convoca-gateway' ) . '</div>';
		}

		$amount_cents = (int) ( $meta['amount_cents'] ?? 0 );

		if ( $amount_cents <= 0 ) {
			\Convoca\Core\Logger::error( "Intento de pago con importe zero. Pago ID: $pago_id", 'Gateway/Redsys', $pago_id );
			return '<div class="convoca-alert convoca-alert--danger">' . esc_html__( 'Error: El importe del pago no es válido (0.00€).', 'convoca-gateway' ) . '</div>';
		}

		$pay_method = ( $method === 'bizum' ) ? Redsys_Client::METHOD_BIZUM : Redsys_Client::METHOD_CARD;

		$settings = get_option( 'convoca_gateway_settings', array() );
		$ok_page  = (int) ( $settings['ok_page_id'] ?? 0 );
		$ko_page  = (int) ( $settings['ko_page_id'] ?? 0 );

		$ok_token = (string) get_post_meta( $pago_id, '_convoca_link_key', true );
		if ( '' === $ok_token ) {
			$ok_token = self::ok_return_key( $pago_id );
		}

		$url_ok = $ok_page
			? add_query_arg(
				array(
					'convoca_gateway_pago' => $pago_id,
					'convoca_gateway_key'  => $ok_token,
				),
				get_permalink( $ok_page )
			)
			: home_url( '/pago-completado/?convoca_gateway_pago=' . $pago_id . '&convoca_gateway_key=' . rawurlencode( $ok_token ) );
		$url_ko = $ko_page
			? add_query_arg(
				array(
					'convoca_gateway_pago' => $pago_id,
					'convoca_gateway_key'  => $ok_token,
				),
				get_permalink( $ko_page )
			)
			: home_url( '/pago-error/?convoca_gateway_pago=' . $pago_id . '&convoca_gateway_key=' . rawurlencode( $ok_token ) );

		$notify_url = get_rest_url( null, 'convoca-gateway/v1/notify' );

		// Validate configuration to prevent Redsys error.
		if ( empty( Redsys_Client::merchant_code() ) || empty( Redsys_Client::secret_key() ) ) {
			return '<div class="convoca-alert convoca-alert--danger">
                <h4>➠️ Error de configuración de pagos</h4>
                <p>No se han configurado las claves de Redsys (FUC o Clave Secreta).<br>
                Por favor, contacta con el administrador del sitio para revisar los ajustes de <em>Convoca Gateway</em>.</p>
            </div>';
		}

		wp_enqueue_script( 'conv-redsys' );

		$tokenize = get_post_meta( $pago_id, '_convoca_tokenize', true ) === '1';

		$form = Redsys_Client::build_form(
			array(
				// Tras un KO, el pedido anterior ya se intentó y Redsys lo rechaza como repetido.
				'order_id'     => CPT_Pago::pedido_para_cobrar( $pago_id ),
				'amount_cents' => $amount_cents,
				'product_desc' => $meta['product_desc'],
				'pay_methods'  => $pay_method,
				'url_ok'       => $url_ok,
				'url_ko'       => $url_ko,
				'url_notify'   => $notify_url,
				'is_bizum'     => ( $method === 'bizum' ),
				'tokenize'     => $tokenize,
			)
		);

		return '<div class="conv-redirect-wrapper">
            <p class="convoca-text-center" style="padding:2rem">⏳ Redirigiendo a la pasarela de pago seguro...</p>'
			. $form .
			'</div>';
	}

	/**
	 * ¿Se admite una notificación que llega desde esta IP?
	 *
	 * La comprobación de IP es defensa en profundidad: lo que de verdad impide que alguien
	 * invente una notificación de pago es la FIRMA de Redsys, que se verifica aparte. Por eso
	 * aquí no se puede rechazar a quien sale del propio sitio.
	 *
	 * Antes esto rechazaba el loopback y la IP del propio servidor cuando el entorno era
	 * `production`, así que cualquier flujo que se ejecutase desde la propia máquina (la
	 * batería del ecosistema, un `wp` que dispare una notificación) se descartaba y dejaba
	 * una línea de ERROR en el log de producción. Y al revés: un sitio detrás de un proxy, o
	 * con la IP saliente cambiada, podía dejar de aceptar notificaciones legítimas sin aviso.
	 *
	 * Las entradas van explícitas para poder probar la decisión sin montar una petición.
	 *
	 * @param string   $ip       IP de origen (REMOTE_ADDR).
	 * @param string[] $site_ips Direcciones del propio sitio (su loopback y sus IP).
	 * @return bool True si la notificación se admite.
	 */
	public function is_allowed_origin_ip( string $ip, array $site_ips = array() ): bool {
		$ip = trim( $ip );

		if ( '' === $ip ) {
			return false;
		}

		// 1. Quien sale del propio sitio nunca es un tercero: se admite siempre, también en
		// producción. `REMOTE_ADDR` no se puede falsificar (es la dirección del par de la
		// conexión TCP), así que una petición desde el loopback viene de esta máquina.
		$loopback = array( '127.0.0.1', '::1', 'localhost' );
		if ( in_array( $ip, $loopback, true ) ) {
			return true;
		}

		// 2. Las direcciones del propio sitio, que el llamador pasa.
		if ( in_array( $ip, array_filter( $site_ips ), true ) ) {
			return true;
		}

		// 3. Rangos de Redsys (Europa). La documentación oficial cita IPs sueltas, pero en la
		// práctica usan este rango.
		if ( str_starts_with( $ip, '195.76.9.' ) ) {
			return true;
		}

		// 4. Lista de IPs conocidas, ampliable por filtro si Redsys cambia sus rangos.
		$allowed_ips = array(
			'193.16.243.33',
			'195.76.9.187',
			'195.76.9.182',
			'195.76.9.222',
		);

		// 5. Lista de IPs conocidas de Redsys, ampliable por filtro si cambian sus rangos.
		$allowed_ips = apply_filters( 'convoca_gateway_redsys_allowed_ips', $allowed_ips );

		return in_array( $ip, $allowed_ips, true );
	}

	/**
	 * Direcciones del propio sitio: su IP pública y la de la máquina.
	 *
	 * @return string[]
	 */
	private function site_ips(): array {
		$ips = array();

		if ( ! empty( $_SERVER['SERVER_ADDR'] ) ) {
			$ips[] = wp_unslash( $_SERVER['SERVER_ADDR'] );
		}

		$host = gethostname();
		if ( false !== $host ) {
			$resolved = gethostbyname( $host );
			// Una dirección de loopback o privada resuelta desde el nombre del host no identifica al
			// sitio: detrás de un proxy admitiría a cualquiera (gateway#68). Solo sirve una pública.
			if ( $resolved !== $host && filter_var( $resolved, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				$ips[] = $resolved;
			}
		}

		/**
		 * Permite añadir direcciones del propio sitio (una IP saliente detrás de un proxy,
		 * por ejemplo). No se puede usar para autorizar a un tercero: esto solo marca
		 * "esta máquina es la nuestra".
		 *
		 * @param string[] $ips Direcciones detectadas.
		 */
		return apply_filters( 'convoca_gateway_site_ips', array_values( array_unique( $ips ) ) );
	}

	/**
	 * Check if the notification comes from a known Redsys IP.
	 */
	private function is_redsys_ip(): bool {
		return $this->is_allowed_origin_ip( $this->client_ip(), $this->site_ips() );
	}

	/**
	 * IP del cliente, teniendo en cuenta los proxies de confianza.
	 *
	 * `X-Forwarded-For` **solo** se mira si `REMOTE_ADDR` es un proxy declarado. Confiar en la
	 * cabecera sin más permitiría a cualquiera falsear su origen; ignorarla siempre deja a todas las
	 * notificaciones con la IP del proxy, y entonces el filtro no distingue a nadie.
	 *
	 * Para declarar el proxy (por ejemplo un nginx local en 127.0.0.1 o la red de Cloudflare):
	 *
	 *     add_filter( 'convoca_gateway_trusted_proxies', fn( $ips ) => array_merge( $ips, [ '127.0.0.1' ] ) );
	 *
	 * @return string
	 */
	private function client_ip(): string {
		$remoto = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );

		/**
		 * Direcciones de proxy en las que se confía para leer `X-Forwarded-For`.
		 *
		 * @param string[] $proxies Direcciones de confianza.
		 */
		$confianza = (array) apply_filters( 'convoca_gateway_trusted_proxies', array() );

		if ( '' === $remoto || ! in_array( $remoto, $confianza, true ) ) {
			return $remoto;
		}

		$cabecera = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '' ) );

		if ( '' === $cabecera ) {
			return $remoto;
		}

		// De derecha a izquierda: la última que no sea un proxy conocido es la del cliente.
		$ips = array_reverse( array_map( 'trim', explode( ',', $cabecera ) ) );

		foreach ( $ips as $ip ) {
			if ( '' !== $ip && ! in_array( $ip, $confianza, true ) ) {
				return $ip;
			}
		}

		return $remoto;
	}

	/**
	 * Core processing logic for Redsys notifications.
	 *
	 * @param array<string, mixed> $post_data Data from Redsys POST.
	 * @return bool|\WP_Error True on success, error otherwise.
	 */
	public function process_notification( array $post_data ): bool|\WP_Error {
		if ( ! $this->is_redsys_ip() ) {
			\Convoca\Core\Logger::error( 'Notificación rechazada: IP de origen no autorizada (' . ( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) ) . ').', 'Gateway/Notification' );
			return new \WP_Error( 'unauthorized_ip', 'Unauthorized IP' );
		}

		$data = Redsys_Client::verify_notification( $post_data );

		if ( $data === false ) {
			// Solo los intentos con firma inválida cuentan para el límite. Antes contaban todos, y
			// 31 POST basura por minuto bastaban para que Redsys recibiera 429 en las notificaciones
			// buenas: un DoS trivial contra el cobro (gateway#68).
			$rkey = 'convoca_notify_rt_' . md5( $this->client_ip() );
			$rcnt = (int) get_transient( $rkey );

			if ( $rcnt >= self::LIMITE_FIRMAS_INVALIDAS ) {
				\Convoca\Core\Logger::warning(
					'Notificación rechazada: demasiadas firmas inválidas desde ' . $this->client_ip() . ' en el último minuto.',
					'Gateway/Notification'
				);
				return new \WP_Error( 'too_many_requests', 'Too Many Requests' );
			}

			set_transient( $rkey, $rcnt + 1, 60 );

			$order_ref = $post_data['Ds_MerchantParameters'] ?? '';
			// Decodificar Ds_Order si es posible para trazabilidad sin romper el flujo.
			$order_id_trace = '';
			if ( is_string( $order_ref ) && '' !== $order_ref ) {
				$raw = base64_decode( strtr( $order_ref, '-_', '+/' ), true );
				if ( false !== $raw ) {
					$decoded = json_decode( $raw, true );
					if ( is_array( $decoded ) && ! empty( $decoded['Ds_Order'] ) ) {
						$order_id_trace = ' Order ' . sanitize_text_field( $decoded['Ds_Order'] );
					}
				}
			}
			\Convoca\Core\Logger::error( 'Notificación rechazada: firma Ds_Signature no válida.' . $order_id_trace, 'Gateway/Notification' );
			return new \WP_Error( 'invalid_signature', 'Invalid signature' );
		}

		$order_id      = $data['Ds_Order'] ?? '';
		$response_code = $data['Ds_Response'] ?? '9999';
		$auth_code     = $data['Ds_AuthorisationCode'] ?? '';

		global $wpdb;

		// Use savepoints for pseudo-nested transactions instead of static blocking.
		static $savepoint_depth = 0;
		$savepoint_name         = 'convoca_gateway_sp_' . $savepoint_depth;

		if ( $savepoint_depth === 0 ) {
			$wpdb->query( 'START TRANSACTION' );
		} else {
			$wpdb->query( "SAVEPOINT $savepoint_name" );
		}
		++$savepoint_depth;

		// 2. Find and LOCK the payment in a single step to prevent race conditions
		$pago_id = CPT_Pago::find_by_order_locked( $order_id );

		if ( ! $pago_id ) {
			--$savepoint_depth;
			if ( $savepoint_depth === 0 ) {
				$wpdb->query( 'ROLLBACK' );
			} else {
				$wpdb->query( "ROLLBACK TO $savepoint_name" );
			}
			return new \WP_Error( 'order_not_found', 'Order not found' );
		}

		// 3. Re-check status AFTER acquiring the lock. Un estado final no se reabre: un pago
		// reembolsado volvía a `paid` al repetirse la notificación firmada y reactivaba la
		// cuota, el recibo y el correo.
		$current_status = get_post_meta( $pago_id, '_convoca_status', true );
		if ( in_array( $current_status, array( 'paid', 'refunded', 'partially_refunded' ), true ) ) {
			--$savepoint_depth;
			if ( $savepoint_depth === 0 ) {
				$wpdb->query( 'COMMIT' );
			}
			\Convoca\Core\Logger::info( "Notificación duplicada para Order {$order_id} ignorada (ya pagado).", 'Gateway/Notification', $pago_id );
			return true;
		}

		// 3b. Validación de integridad financiera: la misma en los dos caminos (gateway#78).
		// La firma protege el origen, pero no que el aviso corresponda al importe real de la cuota.
		$comprobado = $this->validar_cobro( $pago_id, $data, 'Gateway/Notification', true );

		if ( is_wp_error( $comprobado ) ) {
			--$savepoint_depth;
			if ( $savepoint_depth === 0 ) {
				$wpdb->query( 'ROLLBACK' );
			}
			return $comprobado;
		}

		$is_approved = Redsys_Client::is_approved( $response_code );
		$new_status  = $is_approved ? 'paid' : 'failed';

		try {
			update_post_meta( $pago_id, '_convoca_status', $new_status );
			update_post_meta( $pago_id, '_convoca_redsys_response', $response_code );
			update_post_meta( $pago_id, '_convoca_redsys_auth_code', $auth_code );
			update_post_meta( $pago_id, '_convoca_redsys_full_log', wp_json_encode( $data ) );

			if ( ! empty( $data['Ds_Merchant_Identifier'] ) ) {
				update_post_meta( $pago_id, '_convoca_redsys_merchant_id', sanitize_text_field( $data['Ds_Merchant_Identifier'] ) );
			} elseif ( ! empty( $data['Ds_MerchantIdentifier'] ) ) {
				update_post_meta( $pago_id, '_convoca_redsys_merchant_id', sanitize_text_field( $data['Ds_MerchantIdentifier'] ) );
			}

			if ( $is_approved ) {
				update_post_meta( $pago_id, '_convoca_paid_at', current_time( 'mysql' ) );
			}

			// Sin este decremento la profundidad se quedaba en 1, el COMMIT no se
			// ejecutaba nunca y la transacción se descartaba al cerrar la conexión:
			// la notificación se daba por buena («OK») y el pago seguía pendiente.
			--$savepoint_depth;
			if ( $savepoint_depth === 0 ) {
				$wpdb->query( 'COMMIT' );
			}
		} catch ( \Throwable $e ) {
			--$savepoint_depth;
			if ( $savepoint_depth === 0 ) {
				$wpdb->query( 'ROLLBACK' );
			} else {
				$wpdb->query( "ROLLBACK TO $savepoint_name" );
			}
			\Convoca\Core\Logger::error( 'Error al procesar notificación de pago: ' . $e->getMessage(), 'Gateway/Notification', $pago_id );
			return new \WP_Error( 'processing_error', 'Error al procesar el pago' );
		}

		// Los hooks de negocio van **después** del COMMIT (gateway#72). Dentro de la transacción,
		// un hook que lanzaba excepción deshacía el cobro —y Redsys ya había cobrado—, y el correo
		// que el hook ya había enviado se repetía en cada reintento. Ahora el estado queda
		// confirmado pase lo que pase con los hooks, y un reintento cae en la rama de duplicado.
		$this->disparar_hooks( $pago_id, $is_approved, $response_code );

		// Un aviso ACEPTADO también se registra. Sin esto no se podía distinguir «Redsys no ha
		// avisado» de «el aviso se ha perdido», y la única forma de saber que el cobro se cerró
		// era que el cliente volviera al navegador. Con esta línea, la siguiente prueba de pago
		// responde la pregunta sin discusión.
		\Convoca\Core\Logger::info(
			'Aviso de Redsys aceptado (Order ' . $order_id . ') desde ' . ( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) ) . '.',
			'Gateway/Notification',
			$pago_id
		);

		return true;
	}

	/**
	 * Process the synchronous browser return from Redsys (GET /pago-ok).
	 *
	 * The notification server-to-server (process_notification) is the source of
	 * truth. Este retorno es una red de seguridad, NO la vía principal: un cobro no puede
	 * depender de que el cliente vuelva a la pestaña. (Antes este comentario decía que en
	 * producción el aviso «often never arrives»; es falso, y fue justo la creencia que dejó
	 * pasar el fallo del COMMIT.) This method
	 * validates the HMAC signature of the return (same as a notification, but
	 * without IP restrictions since the user's browser IP is arbitrary) and, if
	 * the payment is approved and not yet paid, applies the confirmation.
	 *
	 * @param array<string, mixed> $get_data Unsanitized $_GET.
	 */
	public function process_return( array $get_data ): true|\WP_Error {
		$data = Redsys_Client::verify_notification( $get_data );

		if ( $data === false ) {
			return new \WP_Error( 'invalid_signature', 'Invalid signature in payment return' );
		}

		$order_id      = $data['Ds_Order'] ?? '';
		$response_code = $data['Ds_Response'] ?? '9999';
		$auth_code     = $data['Ds_AuthorisationCode'] ?? '';

		// La notificación y el retorno son dos entradas al mismo cobro. Comparten la fila
		// bloqueada (`FOR UPDATE`) dentro de una transacción: la segunda espera a la primera
		// y, al ver `paid`, no vuelve a disparar hooks ni recibo (#20).
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		$pago_id = CPT_Pago::find_by_order_locked( $order_id );

		if ( ! $pago_id ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'order_not_found', 'Order not found in payment return' );
		}

		// Idempotente: un estado final no se re-procesa. `refunded`/`partially_refunded` también
		// son terminales: repetir el retorno firmado no puede devolver el pago a `paid`.
		if ( in_array( (string) get_post_meta( $pago_id, '_convoca_status', true ), array( 'paid', 'refunded', 'partially_refunded' ), true ) ) {
			$wpdb->query( 'COMMIT' );
			return true;
		}

		// La misma validación que en la notificación: antes el retorno no miraba la moneda ni el
		// terminal, así que las dos entradas del mismo cobro aceptaban cosas distintas (gateway#78).
		$comprobado = $this->validar_cobro( $pago_id, $data, 'Gateway/Return', false );

		if ( is_wp_error( $comprobado ) ) {
			$wpdb->query( 'ROLLBACK' );
			return $comprobado;
		}

		$is_approved = Redsys_Client::is_approved( $response_code );
		$new_status  = $is_approved ? 'paid' : 'failed';

		update_post_meta( $pago_id, '_convoca_status', $new_status );
		update_post_meta( $pago_id, '_convoca_redsys_response', $response_code );
		update_post_meta( $pago_id, '_convoca_redsys_auth_code', $auth_code );
		update_post_meta( $pago_id, '_convoca_redsys_full_log', wp_json_encode( $data ) );

		// Capturar la referencia de tarjeta (COF/tokenización) cuando Redsys la
		// devuelve en el retorno síncrono. El TPV la manda como
		// Ds_Merchant_Identifier; toleramos también la variante camelCase.
		if ( ! empty( $data['Ds_Merchant_Identifier'] ) ) {
			update_post_meta( $pago_id, '_convoca_redsys_merchant_id', sanitize_text_field( $data['Ds_Merchant_Identifier'] ) );
		} elseif ( ! empty( $data['Ds_MerchantIdentifier'] ) ) {
			update_post_meta( $pago_id, '_convoca_redsys_merchant_id', sanitize_text_field( $data['Ds_MerchantIdentifier'] ) );
		}

		if ( $is_approved ) {
			update_post_meta( $pago_id, '_convoca_paid_at', current_time( 'mysql' ) );
		}

		$wpdb->query( 'COMMIT' );

		// Igual que en la notificación: primero se confirma, luego se avisa (#72). Un hook que
		// revienta no puede dejar la página OK en fatal ni deshacer un cobro ya hecho.
		$this->disparar_hooks( $pago_id, $is_approved, $response_code );

		if ( $is_approved ) {
			\Convoca\Core\Logger::info( "Pago confirmado por retorno síncrono (Order $order_id).", 'Gateway/Return', $pago_id );
		}

		return true;
	}

	/**
	 * Integridad financiera de un aviso de Redsys: importe, moneda, comercio y terminal.
	 *
	 * Una sola puerta para la notificación y para el retorno: si cada camino valida cosas distintas,
	 * el mismo cobro se acepta por una vía y se rechaza por la otra (gateway#78).
	 *
	 * @param int                  $pago_id      Pago.
	 * @param array<string, mixed> $data         Parámetros firmados del aviso.
	 * @param string               $contexto     Contexto del registro.
	 * @param bool                 $exigir_todos Si se exige que vengan todos los campos.
	 * @return true|\WP_Error
	 */
	private function validar_cobro( int $pago_id, array $data, string $contexto, bool $exigir_todos ): true|\WP_Error {
		$order_id = (string) ( $data['Ds_Order'] ?? '' );
		$esperado = (int) get_post_meta( $pago_id, '_convoca_amount_cents', true );
		$recibido = isset( $data['Ds_Amount'] ) ? (int) $data['Ds_Amount'] : -1;

		if ( $recibido !== $esperado ) {
			\Convoca\Core\Logger::error( "Importe de $contexto ($recibido) no coincide con el pago esperado ($esperado) para Order $order_id.", $contexto, $pago_id );
			return new \WP_Error( 'amount_mismatch', 'Amount mismatch' );
		}

		$moneda = (string) ( $data['Ds_Currency'] ?? '' );

		if ( ( $exigir_todos || '' !== $moneda ) && Redsys_Client::CURRENCY_EUR !== $moneda ) {
			\Convoca\Core\Logger::error( "Moneda de $contexto inesperada para Order $order_id: $moneda.", $contexto, $pago_id );
			return new \WP_Error( 'currency_mismatch', 'Currency mismatch' );
		}

		$comercio = (string) ( $data['Ds_MerchantCode'] ?? '' );

		if ( ( $exigir_todos || '' !== $comercio ) && ! in_array( $comercio, array( (string) Redsys_Client::merchant_code() ), true ) ) {
			\Convoca\Core\Logger::error( "Merchant code de $contexto no coincide para Order $order_id: $comercio.", $contexto, $pago_id );
			return new \WP_Error( 'merchant_mismatch', 'Merchant code mismatch' );
		}

		// El terminal se comprueba cuando viene: no todas las versiones del TPV lo mandan en el
		// retorno, y no es lo que decide si el cobro es de este comercio.
		$terminal = (string) ( $data['Ds_Terminal'] ?? '' );

		if ( '' !== $terminal && ! in_array( $terminal, array( (string) Redsys_Client::terminal() ), true ) ) {
			\Convoca\Core\Logger::error( "Terminal de $contexto no coincide para Order $order_id: $terminal.", $contexto, $pago_id );
			return new \WP_Error( 'terminal_mismatch', 'Terminal mismatch' );
		}

		return true;
	}

	/**
	 * Dispara los hooks de negocio de un pago ya confirmado.
	 *
	 * Se llama **después** del COMMIT: el cobro no depende de que un tercero no lance una excepción,
	 * y el aviso por correo no se repite en los reintentos de Redsys, porque el pago ya está `paid` y
	 * el reintento sale por la rama de duplicado. Si un hook falla, se registra y se sigue: el dinero
	 * está cobrado y el fallo tiene que poder verse en el log.
	 *
	 * @param int    $pago_id       Pago.
	 * @param bool   $is_approved   Si el cobro fue aprobado.
	 * @param string $response_code Código de respuesta de Redsys.
	 * @return void
	 */
	private function disparar_hooks( int $pago_id, bool $is_approved, string $response_code ): void {
		try {
			if ( $is_approved ) {
				$meta = CPT_Pago::get_meta( $pago_id );
				\Convoca\Core\Utils::do_action( 'convoca_gateway_payment_completed', 'convoca_payment_completed', $pago_id, $meta['origin'], (int) $meta['origin_id'], $meta );
				return;
			}

			\Convoca\Core\Utils::do_action( 'convoca_gateway_payment_failed', 'convoca_payment_failed', $pago_id, $response_code );
		} catch ( \Throwable $e ) {
			\Convoca\Core\Logger::error(
				'Un hook de pago lanzó una excepción (el pago ya está confirmado): ' . $e->getMessage(),
				'Gateway/Hooks',
				$pago_id
			);
		}
	}

	/* ── Return pages ──────────────────────────── */

	/**
	 * Página de pago correcto.
	 *
	 * @param array<string, mixed>|string $atts Atributos del shortcode.
	 * @return string
	 */
	public function render_ok_page( $atts ): string {
		$pago_id = (int) ( wp_unslash( $_GET['convoca_gateway_pago'] ?? 0 ) );

		if ( ! $pago_id ) {
			return '<div class="convoca-alert convoca-alert--danger">' . esc_html__( 'ID de pago no especificado.', 'convoca-gateway' ) . '</div>';
		}

		$post = get_post( $pago_id );
		if ( ! $post || $post->post_type !== 'pago' ) {
			return '<div class="convoca-alert convoca-alert--danger">' . esc_html__( 'Pago no encontrado.', 'convoca-gateway' ) . '</div>';
		}

		$meta = CPT_Pago::get_meta( $pago_id );

		$return_authorized = $this->return_request_is_authorized( $pago_id );

		// E2E-5: si el pago aún no está confirmado pero el navegador vuelve con
		// parámetros Ds_* de Redsys (retorno síncrono tras el TPV/3DS), procesar
		// la confirmación verificando la firma HMAC — no depende de que la
		// notificación server-to-server haya llegado (no llega en sandbox/test).
		if ( ( $meta['status'] ?? '' ) !== 'paid' && ! empty( $_GET['Ds_MerchantParameters'] ) ) {
			$return_result = $this->process_return( wp_unslash( $_GET ) );
			if ( is_wp_error( $return_result ) ) {
				\Convoca\Core\Logger::warning( 'Retorno de pago no procesado en pago-ok: ' . $return_result->get_error_message(), 'Gateway/Return', $pago_id );
			} elseif ( true === $return_result ) {
				// La firma de Redsys acredita el retorno: se puede pintar el resultado.
				$return_authorized = true;
			}
			// Releer meta por si la confirmación acaba de aplicarse.
			$meta = CPT_Pago::get_meta( $pago_id );
		}

		// Sin clave del pago (o de su retorno) no se enseña nada del pago: ni importe,
		// ni concepto, ni un enlace firmado. Con solo el ID, cualquiera podía verlos.
		if ( ! $return_authorized ) {
			\Convoca\Core\Logger::warning( "Acceso sin clave a la página de pago correcto. Pago ID: $pago_id", 'Gateway/Return', $pago_id );

			return '<div class="convoca-alert convoca-alert--warning">' . esc_html__( 'No podemos mostrar los datos de este pago desde este enlace. Abre el enlace de pago que recibiste o contacta con la entidad.', 'convoca-gateway' ) . '</div>';
		}

		// Safety check: if the payment is not paid, show an error and a link to retry.
		if ( ( $meta['status'] ?? '' ) !== 'paid' ) {
			$token = get_post_meta( $pago_id, '_convoca_link_key', true );
			$url   = self::build_payment_url( $pago_id, is_string( $token ) ? $token : '' );

			return '<div class="convoca-alert convoca-alert--warning">
                <h4>⚠️ Pago aún no confirmado</h4>
                <p>El sistema no ha recibido la confirmación del pago todavía. Si acabas de realizarlo, espera unos minutos y recarga la página.</p>
                <div style="margin-top:1.5rem">
                    <a href="' . esc_url( $url ) . '" class="wp-block-button__link">Intentar completar el pago</a>
                </div>
            </div>';
		}

		ob_start();
		?>
		<div class="conv-result convoca-form" role="status" aria-live="polite">
			<div class="conv-result-icon">&#x1F389;</div>
			<h3>&iexcl;Pago completado!</h3>
			<p>Tu pago de <strong>
					<?php echo esc_html( CPT_Pago::format_amount( (int) ( $meta['amount_cents'] ?? 0 ) ) ); ?>
				</strong>
				ha sido procesado correctamente.</p>
			<?php if ( ! empty( $meta['product_desc'] ) ) : ?>
				<p class="conv-desc">
					<?php echo esc_html( $meta['product_desc'] ); ?>
				</p>
			<?php endif; ?>
			<?php echo wp_kses_post( $this->confirmation_notice( $pago_id ) ); ?>
			<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="convoca-btn convoca-btn-primary">&larr; Volver al inicio</a></p>
		</div>
		<?php wp_enqueue_style( 'convoca-gateway' ); ?>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Clave del retorno de Redsys para un pago sin token de enlace (legacy).
	 *
	 * Solo se entrega en la URL que se manda a Redsys; no se puede derivar del ID.
	 *
	 * @param int $pago_id Pago.
	 * @return string
	 */
	private static function ok_return_key( int $pago_id ): string {
		return hash_hmac( 'sha256', 'convoca_gateway_ok|' . $pago_id, Pago_Cobros::salt() );
	}

	/**
	 * ¿La petición trae la clave del pago (o la de su retorno) y coincide?
	 *
	 * La página OK y el reenvío del enlace se abren con el ID en la URL; sin esta
	 * comprobación, cualquiera podía leer o reenviar el pago de otro.
	 *
	 * @param int $pago_id Pago.
	 * @return bool
	 */
	private function return_request_is_authorized( int $pago_id ): bool {
		$key = isset( $_GET['convoca_gateway_key'] ) ? sanitize_text_field( wp_unslash( $_GET['convoca_gateway_key'] ) ) : '';

		if ( '' === $key ) {
			return false;
		}

		$stored = get_post_meta( $pago_id, '_convoca_link_key', true );
		if ( is_string( $stored ) && '' !== $stored && hash_equals( $stored, $key ) ) {
			return true;
		}

		return hash_equals( self::ok_return_key( $pago_id ), $key );
	}

	/**
	 * Texto de confirmación de la página de éxito, según si el correo sale de verdad (#28).
	 */
	private function confirmation_notice( int $pago_id ): string {
		if ( Email_Notifications::will_send_confirmation( $pago_id ) ) {
			return '<p>Recibir&aacute;s un email de confirmaci&oacute;n en breve.</p>';
		}

		return '<p>El pago ha quedado registrado. No se enviar&aacute; un correo autom&aacute;tico de confirmaci&oacute;n.</p>';
	}

	/**
	 * Página de pago fallido.
	 *
	 * @param array<string, mixed>|string $atts Atributos del shortcode.
	 * @return string
	 */
	public function render_ko_page( $atts ): string {
		$pago_id = (int) ( wp_unslash( $_GET['convoca_gateway_pago'] ?? 0 ) );

		$reason = '';
		$key    = '';
		if ( $pago_id ) {
			$response = (string) get_post_meta( $pago_id, '_convoca_redsys_response', true );
			if ( '' !== $response ) {
				$reason = Redsys_Client::get_response_message( $response );
			}
			$key = isset( $_GET['convoca_gateway_key'] ) ? sanitize_text_field( wp_unslash( $_GET['convoca_gateway_key'] ) ) : '';
		}

		ob_start();
		?>
		<div class="conv-result convoca-form" role="alert">
			<div class="conv-result-icon">&#x1F61E;</div>
			<h3>Pago no completado</h3>
			<p>El pago no se ha podido procesar. Puede deberse a una cancelación o un problema con tu banco.</p>
			<?php if ( '' !== $reason ) : ?>
				<p class="conv-desc"><?php echo esc_html( $reason ); ?></p>
			<?php endif; ?>
			<?php if ( $pago_id ) : ?>
				<?php echo $this->render_regenerate_form( $pago_id, '🔄 Reintentar pago', $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- form HTML already escaped internally ?>
			<?php endif; ?>
			<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="convoca-btn convoca-btn-outline">&larr; Volver al inicio</a></p>
		</div>
		<?php wp_enqueue_style( 'convoca-gateway' ); ?>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Aviso de un enlace cerrado porque su pago ya se cobró.
	 *
	 * Sin formulario de «solicitar nuevo enlace» a propósito: el pago está hecho,
	 * no hay nada que volver a pagar.
	 */
	private function render_collected_notice( int $pago_id ): string {
		$closed_at = Link_Expiry::closed_at( $pago_id );
		$paid_at   = get_post_meta( $pago_id, '_convoca_paid_at', true );
		$fecha     = $closed_at > 0 ? wp_date( 'd/m/Y H:i', $closed_at ) : '';
		if ( '' === $fecha && ! empty( $paid_at ) ) {
			$fecha = wp_date( 'd/m/Y H:i', (int) strtotime( (string) $paid_at ) );
		}

		return '<div class="convoca-alert convoca-alert--success">'
			. esc_html__( '✅ Este enlace ya se ha cobrado', 'convoca-gateway' )
			. ( $fecha ? esc_html( ' (' . $fecha . ')' ) : '' )
			. '. ' . esc_html__( 'El enlace queda cerrado y no admite más pagos.', 'convoca-gateway' )
			. '</div>';
	}

	/**
	 * Render the expired-link notice with a "request a new link" action (D21c).
	 */
	private function render_expired_notice( int $pago_id, string $key = '' ): string {
		$form = $this->render_regenerate_form( $pago_id, __( 'Solicitar nuevo enlace', 'convoca-gateway' ), $key );

		return '<div class="convoca-alert convoca-alert--warning">'
			. esc_html__( 'El enlace de pago ha caducado. Solicita un enlace nuevo para completar el pago.', 'convoca-gateway' )
			. $form
			. '</div>';
	}

	/**
	 * Build the form used to regenerate a payment link (D21c/D22c).
	 */
	private function render_regenerate_form( int $pago_id, string $label, string $key = '' ): string {
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( self::get_payment_page_url() ); ?>" style="margin-top:1rem;">
			<?php wp_nonce_field( 'convoca_gateway_regenerate_action', 'convoca_gateway_regenerate_nonce' ); ?>
			<input type="hidden" name="convoca_gateway_pago" value="<?php echo esc_attr( (string) $pago_id ); ?>">
			<input type="hidden" name="convoca_gateway_key" value="<?php echo esc_attr( $key ); ?>">
			<button type="submit" name="convoca_gateway_regenerate" class="wp-block-button__link"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Handle a link regeneration request (keeps the same payment/order).
	 */
	private function handle_regenerate_link(): string {
		$pago_id = (int) ( wp_unslash( $_POST['convoca_gateway_pago'] ?? 0 ) );
		$key     = isset( $_POST['convoca_gateway_key'] ) ? sanitize_text_field( wp_unslash( $_POST['convoca_gateway_key'] ) ) : '';

		if ( ! $pago_id ) {
			return '<div class="convoca-alert convoca-alert--danger">' . esc_html__( 'Pago no especificado.', 'convoca-gateway' ) . '</div>';
		}

		// El nonce de un visitante anónimo (usuario 0) es el mismo para todos y no
		// acredita nada: se exige la clave que viaja en el enlace del pago.
		$stored = get_post_meta( $pago_id, '_convoca_link_key', true );
		if ( ! is_string( $stored ) || '' === $stored || '' === $key || ! hash_equals( $stored, $key ) ) {
			\Convoca\Core\Logger::warning( "Reenvío de enlace sin clave válida. Pago ID: $pago_id", 'Gateway/LinkPayment', $pago_id );

			return '<div class="convoca-alert convoca-alert--danger">' . esc_html__( 'Enlace no válido. Abre el enlace de pago que recibiste para solicitar uno nuevo.', 'convoca-gateway' ) . '</div>';
		}

		// Un reenvío cada dos minutos por pago: el correo no se dispara en bucle.
		$last_sent = (int) get_post_meta( $pago_id, '_convoca_last_regenerate_at', true );
		if ( $last_sent > 0 && ( time() - $last_sent ) < 120 ) {
			return '<div class="convoca-alert convoca-alert--info">' . esc_html__( 'Ya hemos enviado un enlace nuevo hace un momento. Espera un par de minutos antes de pedir otro.', 'convoca-gateway' ) . '</div>';
		}
		update_post_meta( $pago_id, '_convoca_last_regenerate_at', time() );

		$url = Link_Expiry::regenerate_link( $pago_id );
		if ( is_wp_error( $url ) ) {
			return '<div class="convoca-alert convoca-alert--danger">' . esc_html( $url->get_error_message() ) . '</div>';
		}

		// Re-send the link to the recipient, if any.
		( new Email_Notifications() )->send_link_email( $pago_id );

		return '<script>window.location.href="' . esc_url_raw( $url ) . '";</script>'
			. '<div class="convoca-alert convoca-alert--info">' . esc_html__( 'Generando nuevo enlace… Si no eres redirigido, haz clic aquí.', 'convoca-gateway' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Continuar', 'convoca-gateway' ) . '</a></div>';
	}
	/**
	 * Token recurrente guardado de un socio.
	 *
	 * @param int $member_id Socio.
	 * @return string Token, o cadena vacía.
	 */
	public static function get_member_token( int $member_id ): string {
		return Pago_Cobros::token_de_socio( $member_id );
	}
	/**
	 * Cargo servidor a servidor con el token del socio (renovación automática).
	 *
	 * @param int    $member_id    Miembro a renovar.
	 * @param int    $amount_cents Importe en céntimos.
	 * @param string $product_desc Descripción para el extracto.
	 * @return array{pago_id:int, payment_url:string, status:string, response:string}|\WP_Error
	 */
	public static function auto_renew_charge( int $member_id, int $amount_cents, string $product_desc ): array|\WP_Error {
		return Pago_Cobros::renovar_socio( $member_id, $amount_cents, $product_desc );
	}
	/**
	 * Crea un cobro y devuelve la URL de la página de pago.
	 *
	 * @param array<string, mixed> $data Datos del cobro (importe, origen, descripción…).
	 * @return array{pago_id: int, payment_url: string}|\WP_Error
	 */
	public static function create_payment( array $data ): array|\WP_Error {
		return Pago_Cobros::crear_pago( $data );
	}
	/**
	 * URL de la página que lleva el shortcode de pago.
	 *
	 * @return string
	 */
	public static function get_payment_page_url(): string {
		return Pago_Cobros::url_de_la_pagina();
	}
	/**
	 * URL firmada de un pago que ya existe.
	 *
	 * @param int    $pago_id    Pago.
	 * @param string $token      Token del enlace de pago.
	 * @return string
	 */
	public static function build_payment_url( int $pago_id, string $token = '' ): string {
		return Pago_Cobros::url_de_pago( $pago_id, $token );
	}
	/**
	 * Alias de compatibilidad de `build_payment_url()`.
	 *
	 * @deprecated 2.13.13 Usa `build_payment_url()`.
	 *
	 * @param int    $pago_id    Pago.
	 * @param string $token      Token del enlace de pago.
	 * @return string
	 */
	public static function get_payment_link( int $pago_id, string $token = '' ): string {
		return Pago_Cobros::enlace_de_pago( $pago_id, $token );
	}
}
