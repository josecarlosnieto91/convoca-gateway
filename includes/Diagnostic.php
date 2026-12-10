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
 * Diagnostic checks for Convoca Gateway configuration.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Diagnostic {

	const SEVERITY_OK      = 'ok';
	const SEVERITY_WARNING = 'warning';
	const SEVERITY_ERROR   = 'error';
	const CACHE_KEY        = 'convoca_gateway_diagnostic_cache';
	const CACHE_TTL        = 3600; // 1 hour

	/**
	 * Run all diagnostic checks.
	 *
	 * @param bool $force Force fresh run (bypass cache).
	 * @return array Array of results.
	 */
	/**
	 * Aporta el diagnóstico de este módulo a la página Salud del núcleo.
	 *
	 * El mapeo (título con el nombre del plugin y `severity` → `status`) lo hacía el núcleo cuando
	 * llamaba a `run_all()`; ahora lo hace el módulo que sabe qué significan sus resultados.
	 *
	 * @param array<string, array<int, array<string, string>>> $bloques Bloques ya aportados.
	 * @param bool                                             $force   Si se ignoran las cachés.
	 * @return array<string, array<int, array<string, string>>>
	 */
	public static function aportar_checks( array $bloques, $force = false ): array {
		$items = array();

		foreach ( self::run_all( (bool) $force ) as $r ) {
			$items[] = array(
				'title'   => __( 'Convoca Gateway', 'convoca-gateway' ) . ': ' . ( $r['title'] ?? '' ),
				'status'  => ( isset( $r['severity'] ) && 'ok' === $r['severity'] ) ? 'ok' : ( $r['severity'] ?? 'warning' ),
				'message' => (string) ( $r['message'] ?? '' ),
				'fix'     => (string) ( $r['fix'] ?? '' ),
				'fix_url' => (string) ( $r['fix_url'] ?? '' ),
			);
		}

		$bloques['gateway'] = $items;

		return $bloques;
	}

	/**
	 * Ejecuta todas las comprobaciones del diagnóstico.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function run_all( bool $force = false ): array {
		$huella = self::huella_ajustes();

		if ( ! $force ) {
			$cached = get_option( self::CACHE_KEY, false );
			// El veredicto solo vale para los ajustes con los que se calculó. Si han cambiado —lo típico:
			// alguien acaba de arreglar la clave secreta— se recalcula en el acto, en lugar de seguir
			// enseñando el error viejo durante la hora que dura la caché. Medido: tras reponer la clave,
			// el diagnóstico seguía diciendo «no se puede descifrar».
			if ( $cached && isset( $cached['timestamp'], $cached['huella'] )
				&& ( $cached['huella'] === $huella )
				&& ( time() - $cached['timestamp'] < self::CACHE_TTL ) ) {
				return $cached['results'];
			}
		}

		$results = array(
			self::check_environment(),
			self::check_merchant_code(),
			self::check_terminal(),
			self::check_return_pages(),
			self::check_offline_methods(),
			self::check_privacidad(),
			self::check_php_version(),
			self::check_openssl(),
			self::check_database(),
		);

		// Save to cache.
		update_option(
			self::CACHE_KEY,
			array(
				'timestamp'    => time(),
				'huella'       => $huella,
				'results'      => $results,
				'has_errors'   => self::has_errors( $results ),
				'has_warnings' => self::has_warnings( $results ),
			)
		);

		return $results;
	}

	/**
	 * Huella de los ajustes que condicionan el diagnóstico.
	 *
	 * Con ella, un veredicto cacheado deja de valer en cuanto alguien toca la configuración del cobro.
	 */
	private static function huella_ajustes(): string {
		return md5( (string) wp_json_encode( get_option( 'convoca_gateway_settings', array() ) ) );
	}

	/**
	 * Check environment and secret key.
	 *
	 * @return array<string, mixed>
	 */
	public static function check_environment(): array {
		$settings    = get_option( 'convoca_gateway_settings', array() );
		$environment = $settings['environment'] ?? 'test';
		$secret_key  = $settings['secret_key'] ?? '';

		if ( empty( $secret_key ) ) {
			return self::result( 'environment', 'Modo de entorno', 'Clave SHA-256 no configurada', self::SEVERITY_ERROR, 'Configura la clave secreta en la pestaña General' );
		}

		// Tener la clave guardada no es que la clave SIRVA: si no se puede descifrar, el cobro queda
		// inutilizable —`Redsys_Client::secret_key()` devuelve '' y la página de pago se queda sin
		// tarjeta ni Bizum—. Antes el diagnóstico decía «clave configurada» mirando solo que hubiera texto.
		if ( '' === (string) Redsys_Client::secret_key() ) {
			return self::result( 'environment', 'Clave secreta utilizable', 'La clave guardada no se puede descifrar: los pagos no funcionarán', self::SEVERITY_ERROR, 'Vuelve a pegar la clave secreta de Redsys en la pestaña General' );
		}

		// La comprobación de arriba sólo se veía al fallar: con una clave sana la fila no decía nada de la
		// clave, así que quien miraba la lista no sabía si se descifra o no (gateway#7). Se confirma aquí,
		// con la longitud de la clave descifrada para poder compararla con la del TPV.
		// La clave **descifrada**, que es la que se compara y se mide: la guardada puede venir como
		// `enc:…`, y contra esa la lista de claves de test no casa nunca (gateway#88). Se mira la
		// guardada (descifrada) y la efectiva: la constante del `wp-config` puede mandar sobre la
		// opción y entonces es la que está cobrando.
		$clave_guardada = Redsys_Client::resolver_clave( (string) $secret_key );
		$clave_efectiva = (string) Redsys_Client::secret_key();
		$largo_clave    = max( strlen( $clave_efectiva ), strlen( $clave_guardada ) );

		$test_keys = array(
			'sq7H8UFiN7w5oZ8xP2vT9mL4kJ6gH3n',
			'b0c9d2E4fA6gH8iJ0kL2mN4oP6qR8sT',
			'test',
			'Test',
			'SHA256',
			'sha256',
		);

		$is_test_key  = in_array( $clave_guardada, $test_keys, true ) || in_array( $clave_efectiva, $test_keys, true );
		$is_test_mode = $environment === 'test';

		if ( $is_test_mode ) {
			$message  = 'Modo: Prueba (sandbox)';
			$severity = self::SEVERITY_OK;
		} elseif ( $is_test_key ) {
			$message  = 'Modo: Producción | ADVERTENCIA: La clave parece ser de test';
			$severity = self::SEVERITY_WARNING;
		} else {
			$message  = 'Modo: Producción | Clave configurada correctamente';
			$severity = self::SEVERITY_OK;
		}

		return self::result( 'environment', 'Modo de entorno', $message . sprintf( ' | Clave secreta utilizable (%d caracteres)', $largo_clave ), $severity, 'Si estás en producción, asegúrate de usar la clave SHA-256 de producción, no la de test' );
	}

	/**
	 * Check merchant code (FUC).
	 *
	 * @return array<string, mixed>
	 */
	public static function check_merchant_code(): array {
		$settings      = get_option( 'convoca_gateway_settings', array() );
		$merchant_code = $settings['merchant_code'] ?? '';

		if ( empty( $merchant_code ) ) {
			return self::result( 'merchant_code', 'Código de comercio (FUC)', 'No configurado', self::SEVERITY_ERROR, 'Configura el FUC en la pestaña General' );
		}

		// Basic validation: 9 digits.
		if ( ! preg_match( '/^\d{9}$/', $merchant_code ) ) {
			return self::result( 'merchant_code', 'Código de comercio (FUC)', "FUC inválido: $merchant_code", self::SEVERITY_WARNING, 'El FUC debe tener 9 dígitos' );
		}

		// Un FUC de 9 dígitos **no** es un FUC que cobre. En modo prueba, Redsys solo atiende a los
		// comercios habilitados en el sandbox; con uno de producción devuelve «Pantalla de excepción»
		// (importe 0,00, comercio vacío) y aquí se decía «válido» mirando el formato (gateway#93).
		$environment = (string) ( $settings['environment'] ?? 'test' );
		$terminal    = (string) ( $settings['terminal'] ?? '' );
		$es_pruebas  = Redsys_Client::FUC_PRUEBAS === (string) $merchant_code;

		if ( 'test' === $environment ) {
			if ( ! $es_pruebas ) {
				return self::result(
					'merchant_code',
					'Código de comercio (FUC)',
					"FUC: $merchant_code — no es el comercio de pruebas de Redsys",
					self::SEVERITY_WARNING,
					sprintf(
						'En modo Prueba hay que usar un comercio habilitado en el sandbox. El público es %1$s (terminal %2$s) con la clave de pruebas. Con un FUC de producción la operación acaba en «Pantalla de excepción» con importe 0,00.',
						Redsys_Client::FUC_PRUEBAS,
						Redsys_Client::TERMINAL_PRUEBAS
					)
				);
			}

			if ( '' !== $terminal && Redsys_Client::TERMINAL_PRUEBAS !== ltrim( $terminal, '0' ) && '0' !== $terminal ) {
				return self::result(
					'merchant_code',
					'Código de comercio (FUC)',
					"FUC de pruebas $merchant_code con terminal $terminal",
					self::SEVERITY_WARNING,
					'El comercio público de pruebas usa el terminal ' . Redsys_Client::TERMINAL_PRUEBAS . '; con otro, Redsys rechaza la operación.'
				);
			}

			// Se miran las dos formas, como en `check_environment()`: la guardada (descifrada) y la
			// efectiva, porque una constante del `wp-config` puede mandar sobre la opción.
			$clave_guardada = (string) Redsys_Client::resolver_clave( (string) ( $settings['secret_key'] ?? '' ) );
			$clave_efectiva = (string) Redsys_Client::secret_key();

			if ( Redsys_Client::CLAVE_PRUEBAS === $clave_guardada || Redsys_Client::CLAVE_PRUEBAS === $clave_efectiva ) {
				return self::result( 'merchant_code', 'Código de comercio (FUC)', "FUC de pruebas $merchant_code — configuración de pruebas completa (clave de pruebas)", self::SEVERITY_OK );
			}

			return self::result(
				'merchant_code',
				'Código de comercio (FUC)',
				"FUC de pruebas $merchant_code — la clave no es la de pruebas",
				self::SEVERITY_WARNING,
				'Con el comercio de pruebas, la clave ha de ser la de pruebas (' . Redsys_Client::CLAVE_PRUEBAS . '). Si es la de producción, la firma no valida.'
			);
		}

		if ( $es_pruebas ) {
			return self::result(
				'merchant_code',
				'Código de comercio (FUC)',
				"FUC: $merchant_code — es el comercio público de pruebas",
				self::SEVERITY_WARNING,
				'Estás en Producción con el comercio de pruebas: no vas a cobrar. Pon el FUC que te dio tu banco.'
			);
		}

		return self::result( 'merchant_code', 'Código de comercio (FUC)', "FUC: $merchant_code (válido)", self::SEVERITY_OK );
	}

	/**
	 * Check terminal.
	 *
	 * @return array<string, mixed>
	 */
	public static function check_terminal(): array {
		$settings = get_option( 'convoca_gateway_settings', array() );
		$terminal = $settings['terminal'] ?? '';

		if ( empty( $terminal ) ) {
			$r            = self::result( 'terminal', 'Terminal', 'No configurado', self::SEVERITY_WARNING, 'Configura el terminal (por defecto 001)', array( __CLASS__, 'fix_default_terminal' ) );
			$r['fix_url'] = admin_url( 'admin.php?page=conv-gateway-settings&tab=status' );
			return $r;
		}

		return self::result( 'terminal', 'Terminal', "Terminal: $terminal", self::SEVERITY_OK );
	}

	/**
	 * Aviso de privacidad del formulario de pago.
	 *
	 * El pago se basa en la ejecución de un contrato (art. 6.1.b RGPD), así que no se pide consentimiento:
	 * lo que la ley exige es INFORMAR (art. 13). Si el texto no está configurado se muestra uno por defecto
	 * con el nombre del sitio, y este check lo dice para que alguien lo revise: un texto genérico cumple el
	 * expediente, pero el responsable del tratamiento es de cada entidad.
	 *
	 * @return array<string, mixed>
	 */
	public static function check_privacidad(): array {
		$settings = get_option( 'convoca_gateway_settings', array() );
		$texto    = trim( (string) ( $settings['privacidad_texto'] ?? '' ) );
		$url      = trim( (string) ( $settings['privacidad_url'] ?? '' ) );

		if ( '' === $url ) {
			$url = (string) \get_privacy_policy_url();
		}

		$ajustes = admin_url( 'admin.php?page=conv-gateway-settings&tab=status' );

		if ( '' === $texto ) {
			$r            = self::result(
				'privacidad',
				__( 'Aviso de privacidad del formulario', 'convoca-gateway' ),
				__( 'Sin texto propio: el formulario muestra el texto por defecto con el nombre del sitio. Revísalo y ajústalo a tu entidad.', 'convoca-gateway' ),
				self::SEVERITY_WARNING,
				__( 'Gateway → Privacidad: escribe el texto informativo (responsable, finalidad, base jurídica, destinatarios y derechos)', 'convoca-gateway' )
			);
			$r['fix_url'] = $ajustes;
			return $r;
		}

		if ( '' === $url ) {
			$r            = self::result(
				'privacidad',
				__( 'Aviso de privacidad del formulario', 'convoca-gateway' ),
				__( 'El texto está puesto, pero no hay política de privacidad publicada ni enlace configurado: el formulario informa a medias.', 'convoca-gateway' ),
				self::SEVERITY_WARNING,
				__( 'Publica una página de política de privacidad (Ajustes → Privacidad) o pon su enlace', 'convoca-gateway' )
			);
			$r['fix_url'] = admin_url( 'options-privacy.php' );
			return $r;
		}

		return self::result(
			'privacidad',
			__( 'Aviso de privacidad del formulario', 'convoca-gateway' ),
			__( 'Texto propio y enlace a la política de privacidad', 'convoca-gateway' ),
			self::SEVERITY_OK
		);
	}

	/**
	 * Check return pages (OK and KO).
	 *
	 * @return array<string, mixed>
	 */
	/**
	 * Comprueba una página de retorno: existe, está publicada y lleva su shortcode.
	 *
	 * @param int    $id        ID configurado (0 si no hay).
	 * @param string $clave     Clave del resultado.
	 * @param string $titulo    Rótulo para el panel.
	 * @param string $shortcode Shortcode que tiene que llevar.
	 * @param bool   $has_error Se pone a true si la página falla.
	 * @return array<string, mixed>
	 */
	private static function comprobar_pagina( int $id, string $clave, string $titulo, string $shortcode, bool &$has_error ): array {
		if ( $id <= 0 ) {
			$has_error = true;
			return self::result( $clave, $titulo, 'No configurada', self::SEVERITY_ERROR, 'Crea una página con el shortcode [' . $shortcode . ']', array( __CLASS__, 'fix_create_pages' ) );
		}

		$pagina = get_post( $id );

		if ( ! $pagina || 'publish' !== $pagina->post_status ) {
			$has_error = true;
			return self::result( $clave, $titulo, 'No existe o no publicada', self::SEVERITY_ERROR, 'La página configurada no existe o no está publicada', array( __CLASS__, 'fix_create_pages' ) );
		}

		if ( ! has_shortcode( $pagina->post_content, $shortcode ) ) {
			return self::result( $clave, $titulo, 'Existe pero sin shortcode [' . $shortcode . ']', self::SEVERITY_WARNING, null, array( __CLASS__, 'fix_create_pages' ) );
		}

		return self::result( $clave, $titulo, 'Configurada y con shortcode', self::SEVERITY_OK );
	}

	/**
	 * Páginas de retorno: existen, están publicadas y llevan su shortcode.
	 *
	 * @return array<string, mixed>
	 */
	public static function check_return_pages(): array {
		$settings = get_option( 'convoca_gateway_settings', array() );

		$paginas = array(
			'ok_page'      => array( (int) ( $settings['ok_page_id'] ?? 0 ), 'Página de pago OK', 'convoca_pago_ok' ),
			'ko_page'      => array( (int) ( $settings['ko_page_id'] ?? 0 ), 'Página de pago error', 'convoca_pago_ko' ),
			'payment_page' => array( (int) ( $settings['payment_page_id'] ?? 0 ), 'Página de pago', 'convoca_pago' ),
		);

		$results   = array();
		$has_error = false;

		foreach ( $paginas as $clave => $pagina ) {
			list( $id, $titulo, $shortcode ) = $pagina;

			$results[ $clave ] = self::comprobar_pagina( $id, $clave, $titulo, $shortcode, $has_error );
		}

		return array(
			'slug'         => 'return_pages',
			'title'        => 'Páginas de retorno',
			'description'  => __( 'Verifica que la página de pago y las de éxito/error existen y tienen los shortcodes', 'convoca-gateway' ),
			'severity'     => $has_error ? self::SEVERITY_ERROR : self::SEVERITY_OK,
			'message'      => $has_error ? __( 'Hay páginas faltantes', 'convoca-gateway' ) : __( 'Páginas OK y error configuradas', 'convoca-gateway' ),
			'fix'          => $has_error ? 'Haga clic en Reparar para crear las páginas automáticamente' : null,
			'fix_callback' => $has_error ? array( __CLASS__, 'fix_create_pages' ) : null,
			'fix_url'      => $has_error ? admin_url( 'admin.php?page=conv-gateway-settings&tab=status' ) : '',
			'children'     => $results,
		);
	}

	/**
	 * Check offline payment methods.
	 *
	 * @return array<string, mixed>
	 */
	public static function check_offline_methods(): array {
		$settings = get_option( 'convoca_gateway_settings', array() );
		$iban     = $settings['iban'] ?? '';

		if ( ! empty( $iban ) ) {
			$beneficiary = $settings['beneficiary'] ?? '';
			$message     = 'Transferencia configurada';
			if ( $beneficiary ) {
				$message .= " | Beneficiario: $beneficiary";
			}
			return self::result( 'offline_methods', 'Métodos offline', $message, self::SEVERITY_OK );
		}

		return self::result( 'offline_methods', 'Métodos offline', 'No configurados (opcional)', self::SEVERITY_WARNING, 'Si deseas permitir pagos por transferencia, configura el IBAN en la pestaña Transferencia' );
	}

	/**
	 * Check PHP version.
	 *
	 * @return array<string, mixed>
	 */
	public static function check_php_version(): array {
		$version     = PHP_VERSION;
		$major_minor = implode( '.', array_slice( explode( '.', $version ), 0, 2 ) );

		if ( version_compare( $version, '8.0', '>=' ) ) {
			return self::result( 'php_version', 'PHP', "Versión: $version", self::SEVERITY_OK );
		}

		return self::result( 'php_version', 'PHP', "Versión: $version (no recomendada)", self::SEVERITY_ERROR, 'Se recomienda PHP 8.0 o superior. Contacta con tu hosting para actualizar.' );
	}

	/**
	 * Check OpenSSL extension.
	 *
	 * @return array<string, mixed>
	 */
	public static function check_openssl(): array {
		if ( extension_loaded( 'openssl' ) && defined( 'OPENSSL_VERSION_TEXT' ) ) {
			return self::result( 'openssl', 'OpenSSL', 'Extensión activa: ' . OPENSSL_VERSION_TEXT, self::SEVERITY_OK );
		}

		return self::result( 'openssl', 'OpenSSL', 'Extensión no disponible', self::SEVERITY_ERROR, 'La extensión OpenSSL es necesaria para la firma SHA-256. Contacta con tu hosting.' );
	}

	/**
	 * Check database connectivity and logs table.
	 *
	 * @return array<string, mixed>
	 */
	public static function check_database(): array {
		global $wpdb;

		$table_exists = $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}convoca_logs'" );

		if ( $table_exists ) {
			return self::result( 'database', 'Base de datos', 'Tabla de logs existente', self::SEVERITY_OK );
		}

		return self::result( 'database', 'Base de datos', 'Tabla de logs no encontrada', self::SEVERITY_WARNING, 'Los logs se almacenan en la tabla convoca_logs. Activa Convoca Core para crearla.' );
	}

	/**
	 * Get menu badge data.
	 *
	 * @return array<string, mixed> {severity, message}
	 */
	public static function get_menu_badge(): array {
		$cached = get_option( self::CACHE_KEY, false );

		if ( ! $cached || ! isset( $cached['timestamp'] ) || ( time() - $cached['timestamp'] > self::CACHE_TTL ) ) {
			$cached = array(
				'has_errors'   => false,
				'has_warnings' => false,
			);
		}

		if ( ! empty( $cached['has_errors'] ) ) {
			return array(
				'severity' => 'error',
				'message'  => __( 'Hay errores de configuración', 'convoca-gateway' ),
			);
		}

		if ( ! empty( $cached['has_warnings'] ) ) {
			return array(
				'severity' => 'warning',
				'message'  => __( 'Hay advertencias', 'convoca-gateway' ),
			);
		}

		return array(
			'severity' => 'ok',
			'message'  => __( 'Todo correcto', 'convoca-gateway' ),
		);
	}

	/**
	 * Fix: Set default terminal to 001.
	 *
	 * @return array<string, mixed>
	 */
	public static function fix_default_terminal(): array {
		$settings             = get_option( 'convoca_gateway_settings', array() );
		$settings['terminal'] = '001';
		update_option( 'convoca_gateway_settings', $settings );

		return array(
			'success' => true,
			'message' => __( 'Terminal configurado a 001', 'convoca-gateway' ),
		);
	}

	/**
	 * Crea las páginas de retorno que falten.
	 *
	 * @return array<string, mixed>
	 */
	public static function fix_create_pages(): array {
		$settings = get_option( 'convoca_gateway_settings', array() );
		$created  = array();

		// Check if the main payment page ([convoca_pago]) exists and is published.
		$payment_page_id = (int) ( $settings['payment_page_id'] ?? 0 );
		if ( $payment_page_id <= 0 || ! get_post( $payment_page_id ) || 'publish' !== get_post( $payment_page_id )->post_status ) {
			// Look for an existing page with the slug, or create it.
			$existing = get_page_by_path( 'pago' );
			if ( $existing && 'publish' === $existing->post_status ) {
				$settings['payment_page_id'] = $existing->ID;
			} else {
				$new_payment_page_id = wp_insert_post(
					array(
						'post_title'   => 'Pago',
						'post_content' => '<!-- wp:shortcode -->[convoca_pago]<!-- /wp:shortcode -->',
						'post_status'  => 'publish',
						'post_type'    => 'page',
						'post_name'    => 'pago',
					)
				);

				if ( $new_payment_page_id ) {
					$settings['payment_page_id'] = $new_payment_page_id;
					$created[]                   = 'Página de pago';
				}
			}
		}

		$ok_page_id = (int) ( $settings['ok_page_id'] ?? 0 );
		$ko_page_id = (int) ( $settings['ko_page_id'] ?? 0 );

		// Check if OK page exists and is published.
		if ( $ok_page_id <= 0 || ! get_post( $ok_page_id ) || get_post( $ok_page_id )->post_status !== 'publish' ) {
			// Check if page with this slug already exists.
			$existing = get_page_by_path( 'pago-completado' );
			if ( $existing && $existing->post_status === 'publish' ) {
				$settings['ok_page_id'] = $existing->ID;
			} else {
				$new_ok_page_id = wp_insert_post(
					array(
						'post_title'   => 'Pago Completado',
						'post_content' => __( '<!-- wp:shortcode -->[convoca_pago_ok]<!-- /wp:shortcode -->', 'convoca-gateway' ),
						'post_status'  => 'publish',
						'post_type'    => 'page',
						'post_name'    => 'pago-completado',
					)
				);

				if ( $new_ok_page_id ) {
					$settings['ok_page_id'] = $new_ok_page_id;
					$created[]              = 'Página de pago OK';
				}
			}
		}

		// Check if KO page exists and is published.
		if ( $ko_page_id <= 0 || ! get_post( $ko_page_id ) || get_post( $ko_page_id )->post_status !== 'publish' ) {
			// Check if page with this slug already exists.
			$existing = get_page_by_path( 'pago-error' );
			if ( $existing && $existing->post_status === 'publish' ) {
				$settings['ko_page_id'] = $existing->ID;
			} else {
				$new_ko_page_id = wp_insert_post(
					array(
						'post_title'   => 'Pago Error',
						'post_content' => __( '<!-- wp:shortcode -->[convoca_pago_ko]<!-- /wp:shortcode -->', 'convoca-gateway' ),
						'post_status'  => 'publish',
						'post_type'    => 'page',
						'post_name'    => 'pago-error',
					)
				);

				if ( $new_ko_page_id ) {
					$settings['ko_page_id'] = $new_ko_page_id;
					$created[]              = 'Página de pago error';
				}
			}
		}

		update_option( 'convoca_gateway_settings', $settings );

		if ( empty( $created ) ) {
			return array(
				'success' => true,
				'message' => __( 'Las páginas ya estaban configuradas', 'convoca-gateway' ),
			);
		}

		return array(
			'success' => true,
			'message' => __( 'Creadas: ', 'convoca-gateway' ) . implode( ', ', $created ),
		);
	}

	// Helper methods.

	/**
	 * Construye el resultado de una comprobación.
	 *
	 * @param callable|null $fix_callback Acción de arreglo, si la hay.
	 * @return array<string, mixed>
	 */
	private static function result( string $slug, string $title, string $message, string $severity, ?string $fix = null, ?callable $fix_callback = null ): array {
		return array(
			'slug'         => $slug,
			'title'        => $title,
			'message'      => $message,
			'severity'     => $severity,
			'fix'          => $fix,
			'fix_callback' => $fix_callback,
		);
	}

	/**
	 * ¿Hay algún error entre los resultados?
	 *
	 * @param array<int, array<string, mixed>> $results Resultados.
	 */
	public static function has_errors( array $results ): bool {
		foreach ( $results as $result ) {
			if ( isset( $result['children'] ) ) {
				foreach ( $result['children'] as $child ) {
					if ( $child['severity'] === self::SEVERITY_ERROR ) {
						return true;
					}
				}
			}
			if ( ( $result['severity'] ?? '' ) === self::SEVERITY_ERROR ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * ¿Hay algún aviso entre los resultados?
	 *
	 * @param array<int, array<string, mixed>> $results Resultados.
	 */
	public static function has_warnings( array $results ): bool {
		foreach ( $results as $result ) {
			if ( isset( $result['children'] ) ) {
				foreach ( $result['children'] as $child ) {
					if ( $child['severity'] === self::SEVERITY_WARNING ) {
						return true;
					}
				}
			}
			if ( ( $result['severity'] ?? '' ) === self::SEVERITY_WARNING ) {
				return true;
			}
		}
		return false;
	}
}
