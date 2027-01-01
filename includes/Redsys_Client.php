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
 * Redsys TPV Virtual client.
 *
 * Handles form generation and notification verification for Redsys redirect flow.
 * Compatible with HMAC SHA-256 (Ds_SignatureVersion = HMAC_SHA256_V1).
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Redsys_Client {

	/**
	 * Claves ya resueltas en esta petición, por valor guardado.
	 *
	 * @var array<string, string>
	 */
	private static array $secret_cache = array();



	/** Redsys endpoint URLs. */
	private const URL_TEST = 'https://sis-t.redsys.es:25443/sis/realizarPago';
	private const URL_PROD = 'https://sis.redsys.es/sis/realizarPago';

	/** Redsys REST (server-to-server) endpoint URLs — used for token charges. */
	private const URL_REST_TEST = 'https://sis-t.redsys.es:25443/sis/rest/trataPeticionREST';
	private const URL_REST_PROD = 'https://sis.redsys.es/sis/rest/trataPeticionREST';

	/** Signature version. */
	private const SIG_VERSION = 'HMAC_SHA256_V1';

	/** Currency code for EUR (ISO 4217 numeric). */
	/**
	 * Comercio público de pruebas de Redsys: el único FUC que garantiza que el sandbox responde.
	 *
	 * Con un FUC de producción en modo prueba Redsys devuelve «Pantalla de excepción» con importe 0,00
	 * y comercio vacío, sin más pista (gateway#93).
	 */
	public const FUC_PRUEBAS = '999008881';

	/** Clave SHA-256 del comercio público de pruebas (la de la documentación de Redsys). */
	public const CLAVE_PRUEBAS = 'sq7HjrUOBfKmC576ILgskD5srU870gJ7';

	/** Terminal del comercio público de pruebas. */
	public const TERMINAL_PRUEBAS = '1';

	public const CURRENCY_EUR = '978';

	/** Transaction type: authorization. */
	public const TXTYPE_AUTH = '0';

	/**
	 * Devolución de un cobro ya realizado.
	 *
	 * Redsys devuelve `0900` cuando la acepta, no `0000`: el rango 0-99 son operaciones autorizadas
	 * y por eso no vale reutilizar `is_approved()` para decidir si la devolución salió bien.
	 */
	public const TXTYPE_REFUND = '3';

	/**
	 * Código de respuesta de una devolución aceptada.
	 */
	public const RESPONSE_REFUND_OK = '0900';

	/** Payment methods. */
	public const METHOD_CARD  = 'T';
	public const METHOD_BIZUM = 'z';
	public const METHOD_ALL   = 'T,z';

	/* ── Settings cache ──────────────────────── */

	/**
	 * Ajustes del gateway, cacheados por petición.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $settings = null;

	/**
	 * Get gateway settings from wp_options.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings(): array {
		if ( self::$settings === null ) {
			self::$settings = get_option( 'convoca_gateway_settings', array() );
		}
		return self::$settings ?? array();
	}

	/**
	 * Suelta los ajustes y las claves resueltas cacheados en esta petición.
	 *
	 * Lo usa el diagnóstico para leer el valor efectivo del momento (por ejemplo tras
	 * guardar los ajustes) sin depender de una lectura anterior.
	 */
	public static function clear_cache(): void {
		self::$settings = null;
	}

	/**
	 * Get the signature version configured by this plugin (fixed, not client-controlled).
	 * Solo dos existen en Redsys: `HMAC_SHA256_V1` (3DES + HMAC-SHA256) y `HMAC_SHA512_V2`
	 * (3DES + HMAC-SHA512). Cualquier otro valor se trata como V1.
	 */
	public static function signature_version(): string {
		$s = self::settings();
		$v = (string) ( $s['signature_version'] ?? self::SIG_VERSION );

		return 'HMAC_SHA512_V2' === $v ? 'HMAC_SHA512_V2' : 'HMAC_SHA256_V1';
	}

	/**
	 * Get the Redsys endpoint URL based on environment.
	 */
	public static function endpoint(): string {
		$s = self::settings();
		return ( $s['environment'] ?? 'test' ) === 'production' ? self::URL_PROD : self::URL_TEST;
	}

	/**
	 * Get the Redsys REST endpoint URL (server-to-server, token charges).
	 */
	public static function rest_endpoint(): string {
		$s = self::settings();
		return ( $s['environment'] ?? 'test' ) === 'production' ? self::URL_REST_PROD : self::URL_REST_TEST;
	}

	/**
	 * Get the merchant secret key.
	 * Checks for CONVOCA_GATEWAY_SECRET_KEY constant first (recommended).
	 * Decrypts DB value if needed.
	 */
	public static function secret_key(): string {
		if ( defined( 'CONVOCA_GATEWAY_SECRET_KEY' ) ) {
			return (string) CONVOCA_GATEWAY_SECRET_KEY;
		}

		return self::resolver_clave( (string) ( self::settings()['secret_key'] ?? '' ) );
	}

	/**
	 * Resuelve el valor guardado de la clave: en claro se devuelve, `enc:` se descifra.
	 *
	 * Sin clave configurada no hay nada roto: es una instalación a medias. Marcarla como «clave
	 * corrupta» llenaba el panel y el registro de un error que no existe (gateway#81).
	 *
	 * El resultado se cachea por valor guardado, porque `secret_key()` se llama varias veces en cada
	 * render: sin esto se repetía el `openssl_decrypt` y, cuando fallaba, el aviso se apuntaba una
	 * vez por llamada (gateway#80). Al indexar por el valor, cambiar la clave invalida la caché sola.
	 *
	 * @param string $key Valor tal cual está guardado.
	 * @return string Clave utilizable, o '' si no se puede resolver.
	 */
	public static function resolver_clave( string $key ): string {
		if ( '' === $key ) {
			return '';
		}

		$es_cifrada = str_starts_with( $key, 'enc:' );
		$indice     = ( $es_cifrada ? 'enc|' : 'plain|' ) . md5( $key );

		if ( array_key_exists( $indice, self::$secret_cache ) ) {
			return (string) self::$secret_cache[ $indice ];
		}

		if ( ! $es_cifrada ) {
			self::$secret_cache[ $indice ] = $key;
			return $key;
		}

		$decrypted = self::decrypt_key( substr( $key, 4 ) );

		if ( false === $decrypted || '' === $decrypted ) {
			// Solo aquí hay un descifrado que ha fallado de verdad.
			self::$secret_cache[ $indice ] = '';
			self::mark_decryption_failed();
			return '';
		}

		self::$secret_cache[ $indice ] = $decrypted;

		return $decrypted;
	}

	/**
	 * Mark that secret key decryption has failed so the admin is alerted.
	 */
	private static function mark_decryption_failed(): void {
		if ( ! get_option( 'convoca_gateway_secret_needs_reentry' ) ) {
			update_option( 'convoca_gateway_secret_needs_reentry', 1 );
			\Convoca\Core\Logger::error(
				'La clave secreta de Redsys no se pudo descifrar. Los pagos no funcionarán hasta que se vuelva a introducir.',
				'Gateway/Security'
			);
		}
	}

	/**
	 * Get the merchant code.
	 */
	public static function merchant_code(): string {
		if ( defined( 'CONVOCA_GATEWAY_MERCHANT_CODE' ) ) {
			return CONVOCA_GATEWAY_MERCHANT_CODE;
		}

		$s = self::settings();
		return $s['merchant_code'] ?? '';
	}

	/**
	 * Get the terminal number.
	 */
	public static function terminal(): string {
		$s = self::settings();
		return $s['terminal'] ?? '001';
	}

	/**
	 * Default payment method when a payment does not specify one.
	 *
	 * No method is hardcoded: if the setting is missing or holds a value that
	 * is not one of the known methods, fall back to 'any' (let the payer
	 * choose) — never assume a concrete method in code.
	 */
	public static function default_method(): string {
		$s = self::settings();
		$m = $s['default_method'] ?? 'any';
		return in_array( $m, array( 'any', 'tarjeta', 'bizum', 'transferencia' ), true ) ? $m : 'any';
	}

	/* ── Order ID generation ─────────────────── */

	/**
	 * Generate a unique Redsys order ID.
	 *
	 * Redsys requires: 4 numeric digits + up to 8 alphanumeric chars (max 12 chars).
	 * Format: YYMMDDXXXXXX (date + 6 random alphanum chars).
	 */
	public static function generate_order_id(): string {
		$date   = gmdate( 'ymd' );          // 6 chars
		$random = strtoupper( substr( wp_generate_password( 6, false ), 0, 6 ) );
		return $date . $random;           // 12 chars total
	}

	/* ── Form building ───────────────────────── */

	/**
	 * Build merchant parameters for a payment request.
	 *
	 * @param array<string, mixed> $params {
	 *     @type string $order_id      Unique order ID (12 chars).
	 *     @type int    $amount_cents  Amount in cents (e.g. 3000 = 30.00€).
	 *     @type string $product_desc  Product description for bank statement.
	 *     @type string $pay_methods   Payment methods (T, z, or T,z).
	 *     @type string $url_ok        Success redirect URL.
	 *     @type string $url_ko        Failure redirect URL.
	 *     @type string $url_notify    Server notification URL.
	 * }
	 */
	public static function build_merchant_params( array $params ): string {
		$merchant_code = self::merchant_code();

		$data = array(
			'DS_MERCHANT_AMOUNT'             => (string) ( $params['amount_cents'] ?? 0 ),
			'DS_MERCHANT_ORDER'              => $params['order_id'],
			'DS_MERCHANT_MERCHANTCODE'       => $merchant_code,
			'DS_MERCHANT_CURRENCY'           => self::CURRENCY_EUR,
			'DS_MERCHANT_TRANSACTIONTYPE'    => self::TXTYPE_AUTH,
			'DS_MERCHANT_TERMINAL'           => self::terminal(),
			'DS_MERCHANT_MERCHANTURL'        => $params['url_notify'] ?? '',
			'DS_MERCHANT_URLOK'              => $params['url_ok'],
			'DS_MERCHANT_URLKO'              => $params['url_ko'],
			'DS_MERCHANT_PRODUCTDESCRIPTION' => mb_substr( $params['product_desc'] ?? '', 0, 125 ),
		);

		if ( ! empty( $params['pay_methods'] ) ) {
			$data['DS_MERCHANT_PAYMETHODS'] = $params['pay_methods'];
		}

		if ( ! empty( $params['tokenize'] ) ) {
			// First COF operation (customer present, CIT): request Redsys-managed
			// reference. DIRECTPAYMENT must NOT be set here — it is only valid
			// for MIT charges against an already-stored reference.
			$data['DS_MERCHANT_IDENTIFIER'] = 'REQUIRED';
			$data['DS_MERCHANT_COF_INI']    = 'S';
			$data['DS_MERCHANT_COF_TYPE']   = 'R';
		}

		return base64_encode( (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Sign merchant parameters with HMAC SHA-256.
	 *
	 * Following Redsys HMAC_SHA256_V1 guide:
	 * 1. Decode merchant secret (Base64).
	 * 2. Encrypt Order ID with decoded secret using 3DES (EDE3-CBC, zero IV).
	 * 3. HMAC-SHA256 of merchant params using the result as key.
	 * 4. Base64 encode the final HMAC.
	 *
	 * @see https://pagosonline.redsys.es/conexion-redireccion.html.
	 */
	public static function sign( string $merchant_params_b64, string $order_id ): string {
		$secret = self::secret_key();
		if ( empty( $secret ) ) {
			\Convoca\Core\Logger::error( 'Falta la clave secreta de Redsys para la firma.', 'Gateway/Redsys' );
			return '';
		}

		$decoded_secret = base64_decode( $secret );

		// Derive key using 3DES encryption of the Order ID.
		$derived_key = self::encrypt_3des( $order_id, $decoded_secret );
		if ( '' === $derived_key ) {
			return '';
		}

		// HMAC-SHA256 of the Base64 params.
		$hmac = hash_hmac( 'sha256', $merchant_params_b64, $derived_key, true );

		return base64_encode( $hmac );
	}

	/**
	 * 3DES encryption (Redsys specific).
	 * Encrypts data (Order ID) with merchant decoded key.
	 */
	private static function encrypt_3des( string $data, string $key ): string {
		// Redsys requires padding the message to 8-byte blocks with null bytes.
		$l_message = strlen( $data );
		if ( $l_message % 8 !== 0 ) {
			$data .= str_repeat( "\0", 8 - ( $l_message % 8 ) );
		}

		// 3DES-CBC with zero IV.
		$iv = str_repeat( "\0", 8 );

		$cifrado = openssl_encrypt(
			$data,
			'des-ede3-cbc',
			$key,
			OPENSSL_RAW_DATA | OPENSSL_NO_PADDING,
			$iv
		);

		if ( false === $cifrado ) {
			// Sin clave derivada no hay firma posible: se devuelve vacío y `sign()` lo trata como fallo.
			\Convoca\Core\Logger::error( 'No se pudo cifrar la clave derivada de Redsys.', 'Gateway/Redsys' );
			return '';
		}

		return $cifrado;
	}

	/**
	 * Encrypt a key for somewhat safe DB storage.
	 *
	 * Uses AUTH_SALT (or wp_salt() as fallback) as the encryption key.
	 * IMPORTANT: If AUTH_SALT is changed in wp-config.php, previously encrypted
	 * keys will become undecryptable. Admins must re-enter the Redsys secret key
	 * after changing WordPress salts. The system will show an admin notice
	 * (convoca_secret_needs_reentry) and block payments until re-entered.
	 */
	public static function encrypt_key( string $value ): string {
		if ( empty( $value ) ) {
			return '';
		}
		$iv        = openssl_random_pseudo_bytes( openssl_cipher_iv_length( 'aes-256-cbc' ) );
		$salt      = defined( 'AUTH_SALT' ) ? AUTH_SALT : wp_salt();
		$encrypted = openssl_encrypt( $value, 'aes-256-cbc', $salt, 0, $iv );
		return 'enc:' . base64_encode( $iv . $encrypted );
	}

	/**
	 * Decrypt a key from DB.
	 *
	 * @param string $payload Encrypted payload (Base64).
	 * @return string|false Decrypted key or false on failure.
	 */
	private static function decrypt_key( string $payload ): string|false {
		$data      = (string) base64_decode( $payload );
		$iv_len    = (int) openssl_cipher_iv_length( 'aes-256-cbc' );
		$decrypted = false;

		// Un payload manipulado o truncado no trae el IV completo: sin esta guarda
		// openssl_decrypt() emite un aviso de PHP además de fallar.
		if ( strlen( $data ) > $iv_len ) {
			$iv        = substr( $data, 0, $iv_len );
			$encrypted = substr( $data, $iv_len );
			$salt      = defined( 'AUTH_SALT' ) ? AUTH_SALT : wp_salt();

			$decrypted = openssl_decrypt( $encrypted, 'aes-256-cbc', $salt, 0, $iv );
		}

		if ( $decrypted === false ) {
			\Convoca\Core\Logger::error( 'Error crítico: No se pudo descifrar la clave secreta de Redsys (openssl_decrypt falló).', 'Gateway/Redsys' );
			// Mark settings as needing re-entry.
			update_option( 'convoca_gateway_secret_needs_reentry', current_time( 'mysql' ), false );
			return false;
		}

		if ( empty( $decrypted ) ) {
			\Convoca\Core\Logger::warning( 'Aviso: La clave secreta de Redsys se descifró pero está vacía.', 'Gateway/Redsys' );
		}

		// Clear the re-entry flag on successful decryption.
		delete_option( 'convoca_gateway_secret_needs_reentry' );

		return (string) $decrypted;
	}

	/**
	 * Build the complete HTML form for Redsys redirect.
	 *
	 * @param array<string, mixed> $params See build_merchant_params().
	 * @return string HTML form (auto-submitting).
	 */
	public static function build_form( array $params ): string {
		// Se firma con la MISMA versión que se envía en `Ds_SignatureVersion`. Antes se firmaba
		// siempre en V1 y se enviaba la constante V1, mientras la verificación exigía la versión
		// configurada: con V2 puesto no se confirmaba ningún pago (gateway#75).
		$mp_b64   = self::build_merchant_params( $params );
		$version  = self::signature_version();
		$firma    = 'HMAC_SHA512_V2' === $version
			? self::sign_sha512_v2( $mp_b64, (string) $params['order_id'] )
			: self::sign( $mp_b64, (string) $params['order_id'] );
		$endpoint = self::endpoint();

		return sprintf(
			'<form id="conv-redsys-form" method="POST" action="%s">
                <input type="hidden" name="Ds_SignatureVersion" value="%s">
                <input type="hidden" name="Ds_MerchantParameters" value="%s">
                <input type="hidden" name="Ds_Signature" value="%s">
                <noscript><button type="submit" class="convoca-btn convoca-btn-primary">Continuar al pago</button></noscript>
            </form>',
			esc_url( $endpoint ),
			esc_attr( $version ),
			esc_attr( $mp_b64 ),
			esc_attr( $firma )
		);
	}

	/**
	 * Renders the Redsys redirect form.
	 *
	 * @param array<string, mixed> $params See build_merchant_params().
	 * @return string HTML form or error message.
	 */
	public static function render_redsys_redirect( array $params ): string {
		// Validate configuration before building form.
		if ( empty( self::merchant_code() ) || empty( self::secret_key() ) ) {
			return '<div class="convoca-alert convoca-alert--danger">
                <strong>Error de configuración:</strong> Faltan las claves de Redsys.<br>
                Por favor, configura el plugin Convoca Gateway en el administrador.
            </div>';
		}

		return self::build_form( $params );
	}

	/* ── Notification verification ──────────────── */

	/**
	 * Redsys HMAC_SHA512_V2 signature (current REST / redirect scheme).
	 *
	 * Documentado en pagosonline.redsys.es «Firmar una operación»:
	 * 1. Clave de operación: AES-128-CBC del Order ID (PKCS7) usando los
	 *    primeros 16 caracteres de la clave de comercio como clave y un IV
	 *    de ceros.
	 * 2. HMAC-SHA512 de los merchant params (en Base64, tal cual llegan) con
	 *    la clave de operación derivada.
	 * 3. Ds_Signature = Base64 del HMAC.
	 *
	 * @param string $merchant_params_b64 Base64/Base64URL merchant parameters.
	 * @param string $order_id            Order ID (Ds_Order).
	 * @return string Ds_Signature (Base64URL, como exige Redsys).
	 */
	public static function sign_sha512_v2( string $merchant_params_b64, string $order_id ): string {
		$secret = self::secret_key();
		if ( empty( $secret ) ) {
			\Convoca\Core\Logger::error( 'Falta la clave secreta de Redsys para la firma SHA512.', 'Gateway/Redsys' );
			return '';
		}

		// La doc oficial usa los primeros 16 chars de la clave de comercio.
		$key16 = substr( $secret, 0, 16 );
		$iv    = str_repeat( "\0", 16 );

		$derived = openssl_encrypt( $order_id, 'aes-128-cbc', $key16, OPENSSL_RAW_DATA, $iv );
		if ( false === $derived ) {
			\Convoca\Core\Logger::error( 'Fallo AES en derivación de clave SHA512: ' . openssl_error_string(), 'Gateway/Redsys' );
			return '';
		}

		// La clave del HMAC es el resultado AES codificado en Base64 (la doc
		// oficial codifica la derivación en Base64 antes del paso 2).
		$derived_b64 = base64_encode( $derived );

		$hmac = hash_hmac( 'sha512', $merchant_params_b64, $derived_b64, true );

		// Paso 3 de la doc: codificar el resultado en Base64URL (sin padding).
		return self::base64url_encode( $hmac );
	}

	/**
	 * Verify and decode a Redsys notification.
	 * Soporta HMAC_SHA256_V1 y HMAC_SHA256_V2.
	 *
	 * @param array<string, mixed> $post_data $_POST data from Redsys callback.
	 * @return array<string, mixed>|false Decoded parameters or false if invalid signature.
	 */
	public static function verify_notification( array $post_data ): array|false {
		$signature_version = $post_data['Ds_SignatureVersion'] ?? '';

		$mp_b64    = $post_data['Ds_MerchantParameters'] ?? '';
		$signature = $post_data['Ds_Signature'] ?? '';

		if ( empty( $mp_b64 ) || empty( $signature ) ) {
			return false;
		}

		// Decodificar base64url (Redsys puede usar '-' y '_') con modo estricto.
		$json_mp = base64_decode( strtr( $mp_b64, '-_', '+/' ), true );
		$decoded = false === $json_mp ? null : json_decode( $json_mp, true );
		if ( ! is_array( $decoded ) ) {
			return false;
		}

		$order_id = $decoded['Ds_Order'] ?? '';
		if ( empty( $order_id ) ) {
			return false;
		}

		// Versión de firma: NO confiar en el input del atacante para elegir algoritmo.
		// Solo se acepta la versión configurada por el comercio; lo demás se rechaza.
		$configured = self::signature_version();
		if ( $signature_version !== $configured ) {
			\Convoca\Core\Logger::error(
				"Versión de firma inesperada: '$signature_version' (configurada: '$configured').",
				'Gateway/Redsys'
			);
			return false;
		}

		$expected = 'HMAC_SHA512_V2' === $configured
			? self::sign_sha512_v2( $mp_b64, $order_id )
			: self::sign( $mp_b64, $order_id );

		// URL-safe base64 comparison.
		$sig_clean = strtr( $signature, '-_', '+/' );
		$exp_clean = strtr( $expected, '-_', '+/' );

		if ( ! hash_equals( $exp_clean, $sig_clean ) ) {
			return false;
		}

		return $decoded;
	}

	/**
	 * Check if a Redsys response code indicates an approved purchase.
	 *
	 * Solo '0000' (autorización de compra) marca el pago como realizado.
	 * El rango 0-99 incluye códigos de otras operaciones (devoluciones,
	 * anulaciones) que no deben completar un cobro de cuota.
	 */
	public static function is_approved( string $response_code ): bool {
		return $response_code === '0000';
	}

	/**
	 * Get a human-readable message for a Redsys response code.
	 */
	public static function get_response_message( string $response_code ): string {
		$code = (int) $response_code;
		if ( $code >= 0 && $code <= 99 ) {
			return __( 'Transacción autorizada', 'convoca-gateway' );
		}

		$messages = array(
			101  => __( 'Tarjeta caducada', 'convoca-gateway' ),
			102  => __( 'Tarjeta en excepción transitoria o bajo sospecha de fraude', 'convoca-gateway' ),
			106  => __( 'Intentos de PIN excedidos', 'convoca-gateway' ),
			125  => __( 'Tarjeta no operativa', 'convoca-gateway' ),
			129  => __( 'Código de seguridad (CVV2/CVC2) incorrecto', 'convoca-gateway' ),
			180  => __( 'Tarjeta ajena al servicio', 'convoca-gateway' ),
			184  => __( 'Error en la autenticación del titular', 'convoca-gateway' ),
			190  => __( 'Denegación sin especificar motivo', 'convoca-gateway' ),
			191  => __( 'Fecha de caducidad errónea', 'convoca-gateway' ),
			202  => __( 'Tarjeta en excepción transitoria o bajo sospecha de fraude con retirada de tarjeta', 'convoca-gateway' ),
			904  => __( 'Comercio no registrado en FUC', 'convoca-gateway' ),
			909  => __( 'Error de sistema', 'convoca-gateway' ),
			912  => __( 'Emisor no disponible', 'convoca-gateway' ),
			913  => __( 'Pedido repetido', 'convoca-gateway' ),
			944  => __( 'Sesión caducada', 'convoca-gateway' ),
			950  => __( 'Operación de devolución no permitida', 'convoca-gateway' ),
			9912 => __( 'Emisor no disponible (9912)', 'convoca-gateway' ),
			9914 => __( 'Confirmación denegada', 'convoca-gateway' ),
			9915 => __( 'Usuario ha cancelado el pago', 'convoca-gateway' ),
			9928 => __( 'Anulación de autorización en curso', 'convoca-gateway' ),
			9929 => __( 'Anulación después de 15 minutos', 'convoca-gateway' ),
			9997 => __( 'Transacción simultánea en curso', 'convoca-gateway' ),
			9998 => __( 'Operación en proceso de solicitud de datos de tarjeta', 'convoca-gateway' ),
			9999 => __( 'Operación interrumpida o redirigida al emisor para autenticar', 'convoca-gateway' ),
		);

		/* translators: %s: numeric Redsys response code. */
		return $messages[ $code ] ?? sprintf( __( 'Denegación o error desconocido (Código: %s)', 'convoca-gateway' ), $response_code );
	}

	/* ── REST token charge (server-to-server) ──────────── */

	/**
	 * Build merchant parameters for a REST token charge (card stored / recurring).
	 *
	 * Uses the stored DS_MERCHANT_IDENTIFIER (merchant id from a previous payment
	 * where tokenize was requested) with DIRECTPAYMENT so Redsys charges the
	 * stored card without the cardholder being present.
	 *
	 * @param array<string, mixed> $params {
	 *     @type string $order_id      Unique order ID (12 chars).
	 *     @type int    $amount_cents  Amount in cents.
	 *     @type string $product_desc  Product description.
	 *     @type string $merchant_id   Stored token (Ds_MerchantIdentifier).
	 * }
	 * @return string base64url-encoded JSON merchant parameters.
	 */
	public static function build_rest_charge_params( array $params ): string {
		$data = array(
			'DS_MERCHANT_AMOUNT'          => (string) ( $params['amount_cents'] ?? 0 ),
			'DS_MERCHANT_ORDER'           => $params['order_id'],
			'DS_MERCHANT_MERCHANTCODE'    => self::merchant_code(),
			'DS_MERCHANT_CURRENCY'        => self::CURRENCY_EUR,
			'DS_MERCHANT_TRANSACTIONTYPE' => self::TXTYPE_AUTH,
			'DS_MERCHANT_TERMINAL'        => self::terminal(),
			'DS_MERCHANT_IDENTIFIER'      => $params['merchant_id'],
			'DS_MERCHANT_DIRECTPAYMENT'   => 'true',
			'DS_MERCHANT_COF_INI'         => 'N',
			'DS_MERCHANT_EXCEP_SCA'       => 'MIT',
		);

		$desc = mb_substr( $params['product_desc'] ?? '', 0, 125 );
		if ( '' !== $desc ) {
			$data['DS_MERCHANT_PRODUCTDESCRIPTION'] = $desc;
		}

		return self::base64url_encode( (string) wp_json_encode( $data ) );
	}

	/**
	 * Base64URL-encode a string (Redsys REST uses base64url, not plain base64).
	 */
	public static function base64url_encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * Execute a server-to-server token charge against Redsys REST.
	 *
	 * @param array<string, mixed> $params See build_rest_charge_params().
	 * @return array<string, mixed>|\WP_Error {
	 *     @type bool   $approved    Whether Redsys approved the charge.
	 *     @type string $response    Redsys response code (Ds_Response).
	 *     @type string $auth_code   Authorisation code.
	 *     @type string $order_id    Order id.
	 *     @type array  $decoded     Full decoded response payload.
	 * }
	 */
	public static function charge_token( array $params ): array|\WP_Error {
		$merchant_id = $params['merchant_id'] ?? '';
		if ( empty( $merchant_id ) ) {
			return new \WP_Error( 'empty_merchant_id', 'No se dispone de token de tarjeta para el cobro.' );
		}

		$mp_b64 = self::build_rest_charge_params( $params );
		$order  = $params['order_id'];

		// REST (trataPeticionREST) usa el esquema de firma actual de Redsys
		// HMAC_SHA512_V2 (AES-CBC derivación + HMAC-SHA512), documentado en
		// pagosonline.redsys.es «Firmar una operación». El canal de redirección
		// sigue soportando HMAC_SHA256_V1/V2; el canal REST exige SHA512_V2.
		$signature = self::sign_sha512_v2( $mp_b64, $order );

		if ( empty( $signature ) ) {
			return new \WP_Error( 'sign_failed', 'No se pudo firmar la petición de cobro.' );
		}

		$body = (string) wp_json_encode(
			array(
				'Ds_SignatureVersion'   => 'HMAC_SHA512_V2',
				'Ds_MerchantParameters' => $mp_b64,
				'Ds_Signature'          => $signature,
			)
		);

		$response = wp_remote_post(
			self::rest_endpoint(),
			array(
				'timeout' => 30,
				'headers' => array(
					'Content-Type'   => 'application/json',
					'Content-Length' => strlen( $body ),
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			\Convoca\Core\Logger::error( 'Error de red en cobro por token: ' . $response->get_error_message(), 'Gateway/Redsys' );
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			\Convoca\Core\Logger::error( "HTTP $status del TPV en cobro por token (order $order).", 'Gateway/Redsys' );
			return new \WP_Error( 'http_' . $status, 'El TPV respondió con HTTP ' . $status );
		}

		$payload = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $payload ) ) {
			\Convoca\Core\Logger::error( "Respuesta REST no JSON en cobro por token (order $order).", 'Gateway/Redsys' );
			return new \WP_Error( 'invalid_json', 'Respuesta no JSON del TPV' );
		}

		$decoded = self::verify_rest_response( $payload );
		if ( $decoded === false ) {
			\Convoca\Core\Logger::error( "Firma REST no válida en cobro por token (order $order).", 'Gateway/Redsys' );
			return new \WP_Error( 'invalid_signature', 'Firma no válida en la respuesta REST' );
		}

		// Una respuesta bien firmada también puede ser de **otra** operación: la firma acredita que
		// viene de Redsys, no que sea la que pedimos. Se coteja pedido e importe antes de creérsela
		// (gateway#90).
		$pedido_devuelto  = (string) ( $decoded['Ds_Order'] ?? '' );
		$importe_devuelto = (string) ( $decoded['Ds_Amount'] ?? '' );
		$importe_pedido   = (string) ( $params['amount_cents'] ?? '0' );

		if ( '' !== $pedido_devuelto && $pedido_devuelto !== (string) $order ) {
			\Convoca\Core\Logger::error( "Respuesta REST de otro pedido: se pidió $order y llegó $pedido_devuelto.", 'Gateway/Redsys' );
			return new \WP_Error( 'order_mismatch', 'La respuesta del TPV no corresponde a este pedido' );
		}

		if ( '' !== $importe_devuelto && (int) $importe_devuelto !== (int) $importe_pedido ) {
			\Convoca\Core\Logger::error( "Importe REST inesperado en el pedido $order: se pidió $importe_pedido y llegó $importe_devuelto.", 'Gateway/Redsys' );
			return new \WP_Error( 'amount_mismatch', 'La respuesta del TPV no corresponde a este importe' );
		}

		$response_code = (string) ( $decoded['Ds_Response'] ?? '9999' );
		$auth_code     = (string) ( $decoded['Ds_AuthorisationCode'] ?? '' );

		\Convoca\Core\Logger::info(
			sprintf( 'Cobro por token (order %s): respuesta %s (auth %s).', $order, $response_code, $auth_code ),
			'Gateway/Redsys'
		);

		return array(
			'approved'  => self::is_approved( $response_code ),
			'response'  => $response_code,
			'auth_code' => $auth_code,
			'order_id'  => $order,
			'decoded'   => $decoded,
		);
	}

	/**
	 * Verify a Redsys REST response signature and decode merchant parameters.
	 *
	 * REST devuelve el mismo triple (Ds_SignatureVersion, Ds_MerchantParameters,
	 * Ds_Signature) con la firma calculada por Redsys sobre los parámetros de salida.
	 *
	 * @param array<string, mixed> $payload REST JSON response body.
	 * @return array<string, mixed>|false Decoded params or false.
	 */
	public static function verify_rest_response( array $payload ): array|false {
		$signature_version = $payload['Ds_SignatureVersion'] ?? '';
		$mp_b64            = $payload['Ds_MerchantParameters'] ?? '';
		$signature         = $payload['Ds_Signature'] ?? '';

		if ( empty( $mp_b64 ) || empty( $signature ) ) {
			return false;
		}

		$json_mp = base64_decode( strtr( $mp_b64, '-_', '+/' ), true );
		$decoded = false === $json_mp ? null : json_decode( $json_mp, true );
		if ( ! is_array( $decoded ) ) {
			return false;
		}

		$order_id = (string) ( $decoded['Ds_Order'] ?? '' );
		if ( '' === $order_id ) {
			return false;
		}

		// REST responde con HMAC_SHA512_V2 (esquema actual); aceptamos también V1.
		// `HMAC_SHA256_V2` no existe en Redsys: se rechaza con motivo explícito en vez de
		// verificarlo con la derivación SHA-512 de V2 (#104).
		$expected = '';
		if ( 'HMAC_SHA512_V2' === $signature_version ) {
			$expected = self::sign_sha512_v2( $mp_b64, $order_id );
		} elseif ( 'HMAC_SHA256_V1' === $signature_version ) {
			$expected = self::sign( $mp_b64, $order_id );
		} else {
			\Convoca\Core\Logger::error(
				"Versión de firma REST no soportada: '$signature_version'.",
				'Gateway/Redsys'
			);
			return false;
		}

		$sig_clean = strtr( $signature, '-_', '+/' );
		$exp_clean = strtr( $expected, '-_', '+/' );

		if ( ! hash_equals( $exp_clean, $sig_clean ) ) {
			return false;
		}

		return $decoded;
	}

	/**
	 * Devuelve todo o parte de un cobro.
	 *
	 * El `order_id` es el del cobro original: Redsys no admite inventarse uno para la devolución.
	 *
	 * @param array<string, mixed> $params {
	 *     @type string $order_id     Order del cobro original.
	 *     @type int    $amount_cents Importe a devolver, en céntimos.
	 * }
	 * @return array<string, mixed>|\WP_Error {
	 *     @type bool   $approved Indica si Redsys aceptó la devolución.
	 *     @type string $response Código de respuesta.
	 *     @type string $order_id Order original.
	 *     @type array  $decoded  Respuesta completa.
	 * }
	 */
	public static function refund( array $params ): array|\WP_Error {
		$order = (string) ( $params['order_id'] ?? '' );
		$cents = (int) ( $params['amount_cents'] ?? 0 );

		if ( '' === $order ) {
			return new \WP_Error( 'missing_order', 'Falta la referencia del cobro que se quiere devolver.' );
		}

		if ( $cents <= 0 ) {
			return new \WP_Error( 'invalid_amount', 'El importe a devolver debe ser mayor que cero.' );
		}

		$data = array(
			'DS_MERCHANT_AMOUNT'          => (string) $cents,
			'DS_MERCHANT_ORDER'           => $order,
			'DS_MERCHANT_MERCHANTCODE'    => self::merchant_code(),
			'DS_MERCHANT_CURRENCY'        => self::CURRENCY_EUR,
			'DS_MERCHANT_TRANSACTIONTYPE' => self::TXTYPE_REFUND,
			'DS_MERCHANT_TERMINAL'        => self::terminal(),
		);

		$mp_b64    = self::base64url_encode( (string) wp_json_encode( $data ) );
		$signature = self::sign_sha512_v2( $mp_b64, $order );

		if ( '' === $signature ) {
			return new \WP_Error( 'sign_failed', 'No se pudo firmar la petición de devolución.' );
		}

		$body = (string) wp_json_encode(
			array(
				'Ds_SignatureVersion'   => 'HMAC_SHA512_V2',
				'Ds_MerchantParameters' => $mp_b64,
				'Ds_Signature'          => $signature,
			)
		);

		$response = wp_remote_post(
			self::rest_endpoint(),
			array(
				'timeout' => 30,
				'headers' => array(
					'Content-Type'   => 'application/json',
					'Content-Length' => strlen( $body ),
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			\Convoca\Core\Logger::error( 'Error de red en devolución: ' . $response->get_error_message(), 'Gateway/Redsys' );
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			\Convoca\Core\Logger::error( "HTTP $status del TPV en devolución (order $order).", 'Gateway/Redsys' );
			return new \WP_Error( 'http_' . $status, 'El TPV respondió con HTTP ' . $status );
		}

		$payload = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $payload ) ) {
			\Convoca\Core\Logger::error( "Respuesta REST no JSON en devolución (order $order).", 'Gateway/Redsys' );
			return new \WP_Error( 'invalid_json', 'Respuesta no JSON del TPV' );
		}

		$decoded = self::verify_rest_response( $payload );
		if ( false === $decoded ) {
			\Convoca\Core\Logger::error( "Firma REST no válida en devolución (order $order).", 'Gateway/Redsys' );
			return new \WP_Error( 'invalid_signature', 'Firma no válida en la respuesta REST' );
		}

		// Igual que en charge_token(): la firma acredita que la respuesta viene de Redsys, no que sea
		// la devolución que pedimos. Se cotejan pedido e importe antes de darla por aceptada (#94).
		$cotejo = self::comprobar_respuesta_devolucion( $decoded, $order, $cents );
		if ( null !== $cotejo ) {
			return $cotejo;
		}

		$response_code = (string) ( $decoded['Ds_Response'] ?? '9999' );

		\Convoca\Core\Logger::info(
			sprintf( 'Devolución (order %s): respuesta %s.', $order, $response_code ),
			'Gateway/Redsys'
		);

		return array(
			'approved' => self::RESPONSE_REFUND_OK === $response_code || '0000' === $response_code,
			'response' => $response_code,
			'order_id' => $order,
			'decoded'  => $decoded,
		);
	}

	/**
	 * Coteja la respuesta firmada de una devolución con el pedido e importe pedidos (#94).
	 *
	 * @param array<string, mixed> $decoded Parámetros de la respuesta ya verificada.
	 * @param string               $order   Pedido que se pidió devolver.
	 * @param int                  $cents   Importe pedido, en céntimos.
	 * @return \WP_Error|null Error si no cuadra; null si es nuestra.
	 */
	private static function comprobar_respuesta_devolucion( array $decoded, string $order, int $cents ): ?\WP_Error {
		$pedido_devuelto  = (string) ( $decoded['Ds_Order'] ?? '' );
		$importe_devuelto = (string) ( $decoded['Ds_Amount'] ?? '' );

		if ( '' !== $pedido_devuelto && $pedido_devuelto !== $order ) {
			\Convoca\Core\Logger::error( "Respuesta REST de otro pedido en devolución: se pidió $order y llegó $pedido_devuelto.", 'Gateway/Redsys' );
			return new \WP_Error( 'order_mismatch', 'La respuesta del TPV no corresponde a este pedido' );
		}

		if ( '' !== $importe_devuelto && (int) $importe_devuelto !== $cents ) {
			\Convoca\Core\Logger::error( "Importe REST inesperado en devolución del pedido $order: se pidió $cents y llegó $importe_devuelto.", 'Gateway/Redsys' );
			return new \WP_Error( 'amount_mismatch', 'La respuesta del TPV no corresponde a este importe' );
		}

		return null;
	}
}
