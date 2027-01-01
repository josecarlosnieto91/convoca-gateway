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
 * CPT: pago — internal payment record.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPT_Pago {


	/** Meta keys for payment records. */
	public const META_KEYS = array(
		'order_id',           // Redsys order ID (12 chars).
		'amount_cents',       // Amount in cents (integer).
		'currency',           // ISO 4217 numeric (978 = EUR).
		'method',             // tarjeta | bizum.
		'status',             // pending | paid | failed | refunded.
		'origin',             // enroll | members.
		'origin_id',          // Post ID of inscription/miembro.
		'redsys_response',    // Full Redsys response code.
		'redsys_auth_code',   // Authorisation code from Redsys.
		'product_desc',       // Description shown on bank statement.
		'created_at',         // Timestamp of creation.
		'paid_at',            // Timestamp of successful payment.
		// Link payment fields.
		'link_key',           // Token for payment link validation.
		'expires_at',         // Link expiration timestamp.
		'recipient_email',    // Email for payment link.
		'params',             // Custom parameters (serialized).
		'link_generated_by',  // Admin user ID who generated the link.
		'open_amount',        // '1' = enlace de donativo: el importe lo elige quien aporta.
		'payer_email',        // Email de quien paga (recibo). Puede venir del formulario.
		'payer_name',         // Nombre de quien paga (recibo).
		'payer_nif',          // NIF/CIF del comprador, si pidió factura.
		'payer_business',     // Razón social, si pidió factura.
		'payer_address',      // Dirección fiscal, si pidió factura.
		'needs_invoice',      // '1' cuando el comprador pidió factura.
		// Recurring payment fields.
		'redsys_merchant_id', // Tokenized card identifier for recurring payments.
		'proof_file',         // ID or URL of uploaded payment receipt.
		// Receipt / donation fields (D23/D24).
		'es_donacion',        // '1' when the payment is a donation.
		'receipt_number',     // Annual number (AÑO-NNN or D-AÑO-NNN).
		'receipt_year',       // Year the receipt number was assigned.
		'receipt_pdf',        // URL of the receipt/justification print page.
		'receipt_key',        // Unguessable access key for the receipt page.
		'refunded_cents',     // Importe devuelto en céntimos (reembolsos).
	);

	/**
	 * Status labels.
	 *
	 * @return array<string, string>
	 */
	public static function status(): array {
		return array(
			'pending'            => __( 'Pendiente', 'convoca-gateway' ),
			'paid'               => __( 'Pagado', 'convoca-gateway' ),
			'failed'             => __( 'Fallido', 'convoca-gateway' ),
			'refunded'           => __( 'Reembolsado', 'convoca-gateway' ),
			'partially_refunded' => __( 'Reembolso parcial', 'convoca-gateway' ),
		);
	}

	/** Status badge classes. */
	public const BADGE = array(
		'pending'            => 'convoca-badge convoca-badge--warning',
		'paid'               => 'convoca-badge convoca-badge--success',
		'failed'             => 'convoca-badge convoca-badge--danger',
		'refunded'           => 'convoca-badge convoca-badge--info',
		'partially_refunded' => 'convoca-badge convoca-badge--warning',
	);

	public function __construct() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'load-post-new.php', array( __CLASS__, 'redirect_default_editor' ) );
		add_action( 'load-post.php', array( __CLASS__, 'redirect_default_editor' ) );
	}

	public static function redirect_default_editor(): void {
		global $typenow;
		if ( $typenow === 'pago' ) {
			$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
			if ( $post_id > 0 ) {
				wp_safe_redirect( admin_url( 'admin.php?page=conv-gateway-payments-detail&id=' . $post_id ) );
			} else {
				wp_safe_redirect( admin_url( 'admin.php?page=conv-gateway-generador' ) );
			}
			exit;
		}
	}

	public static function register(): void {
		register_post_type(
			'pago',
			array(
				'labels'          => array(
					'name'          => __( 'Pagos', 'convoca-gateway' ),
					'singular_name' => __( 'Pago', 'convoca-gateway' ),
				),
				'public'          => false,
				'show_ui'         => false,
				'show_in_menu'    => false,
				'show_in_rest'    => false,
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
				'has_archive'     => false,
				'rewrite'         => false,
			)
		);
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
	public static function validar_aviso( int $pago_id, array $data, string $contexto, bool $exigir_todos ): true|\WP_Error {
		$order_id = (string) ( $data['Ds_Order'] ?? '' );
		$esperado = (int) get_post_meta( $pago_id, '_convoca_amount_cents', true );
		$recibido = isset( $data['Ds_Amount'] ) ? (int) $data['Ds_Amount'] : -1;

		if ( $recibido !== $esperado ) {
			\Convoca\Core\Logger::error( "Importe de $contexto ($recibido) no coincide con el pago esperado ($esperado) para Order $order_id.", $contexto, $pago_id );
			return new \WP_Error( 'amount_mismatch', 'Amount mismatch' );
		}

		$moneda = (string) ( $data['Ds_Currency'] ?? '' );

		if ( ( $exigir_todos || '' !== $moneda ) && \Convoca\Gateway\Redsys_Client::CURRENCY_EUR !== $moneda ) {
			\Convoca\Core\Logger::error( "Moneda de $contexto inesperada para Order $order_id: $moneda.", $contexto, $pago_id );
			return new \WP_Error( 'currency_mismatch', 'Currency mismatch' );
		}

		$comercio = (string) ( $data['Ds_MerchantCode'] ?? '' );

		if ( ( $exigir_todos || '' !== $comercio ) && ! in_array( $comercio, array( (string) \Convoca\Gateway\Redsys_Client::merchant_code() ), true ) ) {
			\Convoca\Core\Logger::error( "Merchant code de $contexto no coincide para Order $order_id: $comercio.", $contexto, $pago_id );
			return new \WP_Error( 'merchant_mismatch', 'Merchant code mismatch' );
		}

		// El terminal se comprueba cuando viene: no todas las versiones del TPV lo mandan en el
		// retorno, y no es lo que decide si el cobro es de este comercio.
		$terminal = (string) ( $data['Ds_Terminal'] ?? '' );

		if ( '' !== $terminal && ! in_array( $terminal, array( (string) \Convoca\Gateway\Redsys_Client::terminal() ), true ) ) {
			\Convoca\Core\Logger::error( "Terminal de $contexto no coincide para Order $order_id: $terminal.", $contexto, $pago_id );
			return new \WP_Error( 'terminal_mismatch', 'Terminal mismatch' );
		}

		return true;
	}

	/**
	 * Único punto de control de la licencia.
	 *
	 * Por aquí pasan todos los cobros nuevos —el formulario manual, el generador de enlaces,
	 * `Pago_Cobros` de los plugins de negocio y los donativos—. Antes solo lo miraba el formulario
	 * manual, así que el resto de vías cobraban sin licencia y la prueba de 14 días no se gastaba
	 * nunca (gateway#66).
	 *
	 * @return true|\WP_Error
	 */
	private static function comprobar_licencia(): true|\WP_Error {
		$puede_cobrar = (bool) apply_filters( 'convoca_gateway_puede_cobrar', License_Gate::puede_cobrar() );

		if ( ! $puede_cobrar ) {
			return new \WP_Error(
				'sin_licencia',
				__( 'La licencia de Convoca no cubre la creación de cobros nuevos.', 'convoca-gateway' )
			);
		}

		// El uso se cuenta al crear el primer cobro, no al pintar una página: un rastreador que
		// abriera `/pago/` arrancaba la prueba sin que nadie hubiera cobrado nada.
		License_Gate::registrar_uso();

		return true;
	}

	/**
	 * Create a new payment record.
	 *
	 * @param array<string, mixed> $data {
	 *     @type int    $amount_cents   Amount in cents.
	 *     @type string $method         Payment method (tarjeta|bizum).
	 *     @type string $origin         Origin plugin (enroll|members).
	 *     @type int    $origin_id      Post ID of the origin record.
	 *     @type string $product_desc   Bank statement description.
	 * }
	 * @return int|\WP_Error Payment post ID.
	 */
	public static function create( array $data ): int|\WP_Error {
		$order_id = Redsys_Client::generate_order_id();
		$amount   = (int) ( $data['amount_cents'] ?? 0 );

		if ( $amount <= 0 ) {
			return new \WP_Error( 'invalid_amount', __( 'El importe debe ser mayor que 0.', 'convoca-gateway' ) );
		}

		$licencia = self::comprobar_licencia();

		if ( is_wp_error( $licencia ) ) {
			return $licencia;
		}

		$title = sprintf(
			'%s — %s€ — %s',
			$order_id,
			number_format( $amount / 100, 2, ',', '.' ),
			$data['origin'] ?? 'unknown'
		);

		$post_id = wp_insert_post(
			array(
				'post_type'   => 'pago',
				'post_title'  => $title,
				'post_status' => 'publish',
			)
		);

		if ( ! $post_id ) {
			// wp_insert_post devuelve 0 en error (no WP_Error en WP moderno).
			return new \WP_Error( 'insert_failed', __( 'No se pudo crear el registro de pago.', 'convoca-gateway' ) );
		}

		$meta = array(
			'order_id'         => $order_id,
			'amount_cents'     => $amount,
			'currency'         => Redsys_Client::CURRENCY_EUR,
			'method'           => sanitize_text_field( $data['method'] ?? Redsys_Client::default_method() ),
			'status'           => 'pending',
			'origin'           => sanitize_text_field( $data['origin'] ?? '' ),
			'origin_id'        => (int) ( $data['origin_id'] ?? 0 ),
			'product_desc'     => sanitize_text_field( $data['product_desc'] ?? '' ),
			'redsys_response'  => '',
			'redsys_auth_code' => '',
			'created_at'       => current_time( 'mysql' ),
			'created_ts'       => time(),
			'paid_at'          => '',
		);

		foreach ( $meta as $key => $val ) {
			update_post_meta( $post_id, '_convoca_' . $key, $val );
		}

		// Correo de contacto de quien paga. Lo entrega el plugin que crea el pago
		// (socio o inscripción ya lo tienen): es lo que permite enviarle el recibo y
		// avisarle de que su enlace caduca.
		$payer_email = sanitize_email( $data['payer_email'] ?? ( $data['email'] ?? '' ) );
		if ( '' !== $payer_email ) {
			update_post_meta( $post_id, '_convoca_payer_email', $payer_email );
		}

		// Nombre y datos fiscales: los envía el módulo que cobra (courses, enroll). Sin ellos el recibo
		// sale a nombre de nadie y una factura no vale.
		$fiscales = array(
			'payer_name'     => 'payer_name',
			'payer_nif'      => 'payer_nif',
			'payer_business' => 'payer_business',
			'payer_address'  => 'payer_address',
		);

		foreach ( $fiscales as $campo => $meta_key ) {
			if ( ! isset( $data[ $campo ] ) || '' === (string) $data[ $campo ] ) {
				continue;
			}

			$valor = 'payer_nif' === $campo
				? strtoupper( sanitize_text_field( (string) $data[ $campo ] ) )
				: sanitize_text_field( (string) $data[ $campo ] );

			update_post_meta( $post_id, '_convoca_' . $meta_key, $valor );
		}

		if ( ! empty( $data['needs_invoice'] ) ) {
			update_post_meta( $post_id, '_convoca_needs_invoice', '1' );
		}
		if ( ! empty( $data['receipt_always'] ) ) {
			update_post_meta( $post_id, '_convoca_receipt_always', '1' );
		}

		$recipient = sanitize_email( $data['recipient_email'] ?? '' );
		if ( '' !== $recipient ) {
			update_post_meta( $post_id, '_convoca_recipient_email', $recipient );
		}

		return $post_id;
	}

	/**
	 * Token de una URL de pago, ligado al registro y a su caducidad.
	 *
	 * Va firmado con una sal persistente (no con WP_SALT) para que la URL no deje de
	 * valer si cambian las claves del sitio. Lo usan los enlaces generados a mano y
	 * los pagos que crean los demás plugins.
	 *
	 * @param int $post_id    ID del registro de pago.
	 * @param int $expires_ts Caducidad en marca de tiempo (0 = sin caducidad).
	 * @return string Token.
	 */
	public static function generate_link_token( int $post_id, int $expires_ts ): string {
		return hash_hmac( 'sha256', $post_id . '|' . $expires_ts, self::persistent_salt() );
	}

	/**
	 * Sal persistente de la pasarela, creada una sola vez de forma atómica (#33).
	 *
	 * `add_option()` usa el UNIQUE de `option_name`: si dos primeras peticiones coinciden,
	 * una gana y la otra lee el valor ganador; nunca se sobrescribe la sal ya usada.
	 *
	 * @return string
	 */
	public static function persistent_salt(): string {
		$key  = 'convoca_gateway_persistent_salt';
		$salt = get_option( $key );

		if ( ! $salt ) {
			$candidate = wp_generate_password( 64, true, true );
			add_option( $key, $candidate, '', false );
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $key, 'options' );
			}
			$salt = get_option( $key );
		}

		return (string) $salt;
	}

	/**
	 * Get meta data for a payment.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_meta( int $post_id ): array {
		$data = array();
		foreach ( self::META_KEYS as $key ) {
			$data[ $key ] = get_post_meta( $post_id, '_convoca_' . $key, true );
		}

		// Un pago demo se lee siempre como `demo`, aunque el alta pasara por
		// `create_payment()` y dejara `_convoca_method=any` (#124).
		if ( self::is_demo( $post_id ) ) {
			$data['method'] = 'demo';
		}

		return $data;
	}

	/**
	 * ¿Es un pago de demostración de la pasarela externa?
	 *
	 * Vale cualquiera de las señales que deja `convoca-ext-gateway`: la marca propia
	 * `_ceg_demo=1`, el método `demo` en `_convoca_method` o el método antiguo
	 * `_convoca_payment_method=demo`. Los pagos de versiones previas pueden tener
	 * `_convoca_method=any` y solo la marca `_ceg_demo=1`.
	 *
	 * @param int $pago_id Pago.
	 * @return bool
	 */
	public static function is_demo( int $pago_id ): bool {
		if ( $pago_id <= 0 ) {
			return false;
		}

		if ( '1' === (string) get_post_meta( $pago_id, '_ceg_demo', true ) ) {
			return true;
		}

		foreach ( array( '_convoca_method', '_convoca_payment_method' ) as $clave ) {
			if ( 'demo' === strtolower( (string) get_post_meta( $pago_id, $clave, true ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find payment by Redsys order ID.
	 */
	public static function find_by_order( string $order_id ): ?int {
		$posts = get_posts(
			array(
				'post_type'      => 'pago',
				'posts_per_page' => 1,
				'post_status'    => 'publish',
				'meta_query'     => array(
					array(
						'key'   => '_convoca_order_id',
						'value' => $order_id,
					),
				),
			)
		);

		return ! empty( $posts ) ? $posts[0]->ID : null;
	}

	/**
	 * Find payment by Redsys order ID with row-level locking.
	 * MUST be called inside a transaction.
	 *
	 * @param string $order_id Redsys order ID.
	 * @return int|null Payment ID.
	 */
	public static function find_by_order_locked( string $order_id ): ?int {
		global $wpdb;

		// Primero se resuelve el pago **sin** bloquear. Bloquear en la consulta del JOIN hacía que
		// InnoDB cerrara todas las filas de `_convoca_order_id` que examinaba: con una notificación
		// ejecutando hooks y correo dentro de la transacción, las demás esperaban en cola, y también
		// la creación de pagos que inserta ese meta (gateway#73).
		$id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE pm.meta_key = '_convoca_order_id' AND pm.meta_value = %s
             AND p.post_type = 'pago'
             LIMIT 1",
				$order_id
			)
		);

		if ( $id <= 0 ) {
			return null;
		}

		// Y se bloquea solo la fila del pago, que es la que hay que serializar.
		$bloqueado = $wpdb->get_var(
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id )
		);

		return $bloqueado ? (int) $bloqueado : null;
	}

	/**
	 * Pedido con el que hay que ir al TPV, renovándolo si el anterior ya se intentó.
	 *
	 * Redsys no admite repetir el número de pedido de un intento anterior (SIS0051): tras un KO,
	 * «Reintentar pago» reenviaba el mismo y quien pagaba se quedaba sin forma de pagar (gateway#71).
	 * Si el pago está `failed`, se genera uno nuevo, se guarda el anterior en el histórico y el pago
	 * vuelve a `pending` para que la notificación del nuevo intento se procese.
	 *
	 * @param int $pago_id Pago.
	 * @return string Número de pedido a usar.
	 */
	public static function pedido_para_cobrar( int $pago_id ): string {
		$order_id = (string) get_post_meta( $pago_id, '_convoca_order_id', true );
		$estado   = (string) get_post_meta( $pago_id, '_convoca_status', true );

		if ( 'failed' !== $estado ) {
			return $order_id;
		}

		$historico   = (array) get_post_meta( $pago_id, '_convoca_order_id_history', true );
		$historico[] = $order_id;

		$nuevo = Redsys_Client::generate_order_id();

		update_post_meta( $pago_id, '_convoca_order_id', $nuevo );
		update_post_meta( $pago_id, '_convoca_order_id_history', array_values( array_filter( $historico ) ) );
		update_post_meta( $pago_id, '_convoca_status', 'pending' );

		\Convoca\Core\Logger::info(
			'Reintento de cobro: pedido nuevo ' . $nuevo . ' (anterior ' . $order_id . ').',
			'Gateway/Retry',
			$pago_id
		);

		return $nuevo;
	}

	/**
	 * Render status badge HTML.
	 */
	public static function badge( string $status ): string {
		$label = self::status()[ $status ] ?? $status;
		$class = self::BADGE[ $status ] ?? 'convoca-badge';
		return sprintf( '<span class="%s">%s</span>', esc_attr( $class ), esc_html( $label ) );
	}

	/**
	 * Format amount as EUR string.
	 */
	/**
	 * Nombre legible de un origen de pago, para pantallas y correos.
	 *
	 * Fuente única: el listado de pagos y los avisos por correo usan la misma.
	 * Antes los correos enseñaban el nombre interno (`members_cuota`).
	 *
	 * @param string $origin Origen guardado en el pago.
	 * @return string
	 */
	/**
	 * Nombre legible de un método de pago, para pantallas, correos y recibos.
	 *
	 * @param string $method Método guardado en el pago (tarjeta, bizum, transferencia…).
	 * @return string
	 */
	public static function method_label( string $method ): string {
		return match ( $method ) {
			'tarjeta'       => __( 'Tarjeta', 'convoca-gateway' ),
			'bizum'         => __( 'Bizum', 'convoca-gateway' ),
			'transferencia' => __( 'Transferencia', 'convoca-gateway' ),
			'demo'          => __( 'Demo', 'convoca-gateway' ),
			'any'           => __( 'Cualquiera', 'convoca-gateway' ),
			default         => '' !== $method ? ucfirst( $method ) : '',
		};
	}

	/**
	 * Orígenes de pago y su nombre legible: fuente única para el filtro, la columna y la ficha (#107).
	 *
	 * `socios` es el slug legacy de `members`; se normaliza en `origin_label()` y en el filtro
	 * (`origin_slugs()`), no en un mapa aparte.
	 *
	 * @return array<string, string>
	 */
	public static function origins(): array {
		return array(
			'enroll'   => __( 'Inscripción', 'convoca-gateway' ),
			'members'  => __( 'Socio/a', 'convoca-gateway' ),
			'manual'   => __( 'Formulario web', 'convoca-gateway' ),
			'enlace'   => __( 'Cobro con enlace', 'convoca-gateway' ),
			'donativo' => __( 'Donación', 'convoca-gateway' ),
			'courses'  => __( 'Curso', 'convoca-gateway' ),
		);
	}

	/**
	 * Slugs guardados en `_convoca_origin` que corresponden al origen pedido en el filtro.
	 *
	 * @param string $origin Origen canónico del filtro.
	 * @return array<int, string>
	 */
	public static function origin_slugs( string $origin ): array {
		if ( 'members' === $origin ) {
			return array( 'members', 'socios' );
		}

		return array( $origin );
	}

	public static function origin_label( string $origin ): string {
		if ( 'link_payment' === $origin ) {
			return __( 'Enlace de pago', 'convoca-gateway' );
		}

		$canonico  = 'socios' === $origin ? 'members' : $origin;
		$etiquetas = self::origins();

		return $etiquetas[ $canonico ] ?? $origin;
	}

	public static function format_amount( int $cents ): string {
		return number_format( $cents / 100, 2, ',', '.' ) . ' €';
	}

	/**
	 * Convierte la caducidad pedida en marca de tiempo, rechazando fechas imposibles (#31).
	 *
	 * - `never`: sin caducidad (elección explícita).
	 * - vacío: los días por defecto configurados.
	 * - `Y-m-d`: ese día a las 23:59:59; cualquier otra cosa es error, nunca un enlace eterno.
	 *
	 * @param string $expires_at Caducidad recibida.
	 * @return int|\WP_Error
	 */
	public static function resolve_expiry_timestamp( string $expires_at ): int|\WP_Error {
		$expires_at = trim( $expires_at );

		if ( 'never' === $expires_at ) {
			return 0;
		}

		if ( '' === $expires_at ) {
			return Link_Expiry::compute_expiry_timestamp( Link_Expiry::default_expiry_days() );
		}

		$zona  = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$fecha = \DateTimeImmutable::createFromFormat( '!Y-m-d', $expires_at, $zona );
		$error = \DateTimeImmutable::getLastErrors();

		if ( false === $fecha || $fecha->format( 'Y-m-d' ) !== $expires_at || ( is_array( $error ) && ( $error['warning_count'] > 0 || $error['error_count'] > 0 ) ) ) {
			return new \WP_Error( 'invalid_expiry', __( 'La fecha de caducidad no es válida. Usa el selector de fecha.', 'convoca-gateway' ) );
		}

		return $fecha->setTime( 23, 59, 59 )->getTimestamp();
	}

	/**
	 * Create a payment from the link generator.
	 *
	 * @param array<string, mixed> $data {
	 *     @type float  $amount     Amount in euros.
	 *     @type string $concepto   Payment description.
	 *     @type string $method     Payment method (tarjeta|bizum|transferencia|any).
	 *     @type string $email      Recipient email.
	 *     @type string $params     Custom parameters (key=value per line).
	 *     @type string $expires_at Expiration date (Y-m-d).
	 * }
	 * @return int|\WP_Error Payment post ID or error.
	 */
	public static function create_link_payment( array $data ): int|\WP_Error {
		$amount_cents = (int) round( ( $data['amount'] ?? 0 ) * 100 );
		$open_amount  = ! empty( $data['open_amount'] );

		// Enlace de donativo: nace sin importe, porque lo decide quien aporta en la
		// página pública. Es el único caso en que no se exige el mínimo.
		if ( ! $open_amount && $amount_cents < 50 ) {
			return new \WP_Error( 'invalid_amount', __( 'El importe mínimo es 0,50 €.', 'convoca-gateway' ) );
		}

		$licencia = self::comprobar_licencia();

		if ( is_wp_error( $licencia ) ) {
			return $licencia;
		}

		$order_id = Redsys_Client::generate_order_id();

		$title = $open_amount
			? sprintf(
				'%s — %s — Enlace de donativo (importe libre)',
				$order_id,
				sanitize_text_field( $data['concepto'] ?? __( 'Donativo', 'convoca-gateway' ) )
			)
			: sprintf(
				'%s — %s€ — Enlace de pago',
				$order_id,
				number_format( $amount_cents / 100, 2, ',', '.' )
			);

		$post_id = wp_insert_post(
			array(
				'post_type'   => 'pago',
				'post_title'  => $title,
				'post_status' => 'publish',
			)
		);

		if ( ! $post_id ) {
			// wp_insert_post devuelve 0 en error (no WP_Error en WP moderno).
			return new \WP_Error( 'insert_failed', __( 'No se pudo crear el registro de pago.', 'convoca-gateway' ) );
		}

		$meta = array(
			'order_id'         => $order_id,
			'amount_cents'     => $amount_cents,
			'currency'         => Redsys_Client::CURRENCY_EUR,
			'method'           => sanitize_text_field( $data['method'] ?? Redsys_Client::default_method() ),
			'status'           => 'pending',
			'origin'           => sanitize_text_field( $data['origin'] ?? 'link_payment' ),
			'origin_id'        => (int) ( $data['origin_id'] ?? 0 ),
			'open_amount'      => $open_amount ? '1' : '',
			'product_desc'     => sanitize_text_field( $data['concepto'] ?? '' ),
			'redsys_response'  => '',
			'redsys_auth_code' => '',
			'created_at'       => current_time( 'mysql' ),
			'created_ts'       => time(),
			'paid_at'          => '',
		);

		foreach ( $meta as $key => $val ) {
			update_post_meta( $post_id, '_convoca_' . $key, $val );
		}

		$expires_ts = self::resolve_expiry_timestamp( (string) ( $data['expires_at'] ?? '' ) );
		if ( is_wp_error( $expires_ts ) ) {
			wp_delete_post( $post_id, true );
			return $expires_ts;
		}

		$token = self::generate_link_token( $post_id, (int) $expires_ts );

		update_post_meta( $post_id, '_convoca_link_key', $token );
		update_post_meta( $post_id, '_convoca_expires_at', $expires_ts );
		update_post_meta( $post_id, '_convoca_recipient_email', sanitize_email( $data['email'] ?? '' ) );
		update_post_meta( $post_id, '_convoca_link_generated_by', get_current_user_id() );

		// Email de quien paga (para el recibo) y, en donativos, orden de enviarlo
		// aunque el aviso general de confirmaciones esté apagado. Si solo llega
		// `email` (formulario manual y generador), es también el del pagador.
		$payer_email = sanitize_email( $data['payer_email'] ?? ( $data['email'] ?? '' ) );
		if ( '' !== $payer_email ) {
			update_post_meta( $post_id, '_convoca_payer_email', $payer_email );
		}
		update_post_meta( $post_id, '_convoca_receipt_always', ! empty( $data['receipt_always'] ) ? '1' : '' );

		// Marca de donativo: activa la serie de numeración y el texto legal del recibo.
		if ( ! empty( $data['es_donacion'] ) ) {
			update_post_meta( $post_id, '_convoca_es_donacion', '1' );
		}

		$params = array();
		if ( ! empty( $data['params'] ) ) {
			foreach ( explode( "\n", $data['params'] ) as $line ) {
				$line = trim( $line );
				if ( strpos( $line, '=' ) !== false ) {
					[$key, $value]          = explode( '=', $line, 2 );
					$params[ trim( $key ) ] = trim( $value );
				}
			}
		}
		update_post_meta( $post_id, '_convoca_params', $params );

		$admin_user = wp_get_current_user();
		$admin_name = $admin_user->display_name ?? $admin_user->user_login ?? 'Admin';

		$notas = sprintf(
			"Enlace de pago generado por %s.\nConcepto: %s\nMétodo sugerido: %s\nCaduca: %s",
			$admin_name,
			$data['concepto'],
			$data['method'] ?? 'any',
			$expires_ts ? wp_date( 'd/m/Y H:i', $expires_ts ) : __( 'Nunca', 'convoca-gateway' )
		);
		update_post_meta( $post_id, '_convoca_notes', $notas );

		\Convoca\Core\Logger::info(
			"Enlace de pago generado: ID $post_id, Importe: {$data['amount']}€, Concepto: {$data['concepto']}",
			'Gateway/LinkGenerator',
			$post_id
		);

		return $post_id;
	}

	/**
	 * Cobros emitidos por un enlace: los pagos que apuntan a él.
	 *
	 * Un enlace es una plantilla; cada uso deja su propio registro de pago con
	 * `origin_id` apuntando al enlace. Esto es lo que cuenta «cuántas veces se ha
	 * usado», en lugar del estado del propio enlace (que no se gasta).
	 *
	 * @param int $enlace_id ID del enlace.
	 * @return int Número de cobros emitidos.
	 */
	public static function cobros_emitidos( int $enlace_id ): int {
		if ( $enlace_id <= 0 ) {
			return 0;
		}

		$pagos = get_posts(
			array(
				'post_type'   => 'pago',
				'numberposts' => -1,
				'fields'      => 'ids',
				'post_status' => 'any',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- consulta acotada por un meta concreto.
					array(
						'key'   => '_convoca_origin_id',
						'value' => (string) $enlace_id,
					),
				),
			)
		);

		return count( $pagos );
	}

	/**
	 * Cobros emitidos por varios enlaces, en una sola consulta.
	 *
	 * El listado pedía el recuento enlace a enlace: veinte filas, veinte consultas y veinte listas
	 * completas de posts que solo se contaban (gateway#83).
	 *
	 * @param int[] $enlaces IDs de enlace.
	 * @return array<int, int> Cobros por ID de enlace. Los que no han emitido no aparecen.
	 */
	public static function cobros_emitidos_en_lote( array $enlaces ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $enlaces ) ) ) );

		if ( empty( $ids ) ) {
			return array();
		}

		$marcas = implode( ', ', array_fill( 0, count( $ids ), '%s' ) );

		$filas = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- los marcadores los pone el código; los valores van por prepare.
				"SELECT pm.meta_value AS enlace, COUNT(*) AS total
                 FROM {$wpdb->postmeta} pm
                 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                 WHERE pm.meta_key = '_convoca_origin_id'
                   AND p.post_type = 'pago'
                   AND pm.meta_value IN ( $marcas )
                 GROUP BY pm.meta_value",
				...array_map( 'strval', $ids )
			)
		);

		$salida = array();

		foreach ( (array) $filas as $fila ) {
			$salida[ (int) $fila->enlace ] = (int) $fila->total;
		}

		return $salida;
	}
}
