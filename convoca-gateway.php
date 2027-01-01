<?php
/**
 * Plugin Name:       Convoca Gateway — Payment Gateway
 * Plugin URI:        https://getconvoca.app
 * Description:       Redsys payment gateway (card + Bizum).
 * Version: 2.16.55
 * Requires at least: 6.4
 * Requires PHP:      8.2
 * Tested up to:      7.2
 * Author:            Jose Carlos Nieto Ramos
 * Author URI:        https://getconvoca.app
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       convoca-gateway
 * Domain Path:       /languages
 * Requires Plugins:  convoca-core
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load translations.
add_action(
	'init',
	function () {
		wp_set_script_translations( 'convoca-gateway-scripts', 'convoca-gateway', plugin_dir_path( __FILE__ ) . 'languages/' );
		load_plugin_textdomain( 'convoca-gateway', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

/* ── Composer autoload ─────────────────────────────── */
$composer_autoload = __DIR__ . '/vendor/autoload.php';
if ( file_exists( $composer_autoload ) ) {
	require_once $composer_autoload;
}

/*
 * Autoloader de reserva: el paquete que se instala puede construirse sin `vendor/`
 * (`.distignore` lo excluye). Sin esto, las clases de includes/ y admin/ no existen y
 * el plugin muere en plugins_loaded con «Class ... not found».
 */
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Convoca\\Gateway\\';
		if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		if ( '' === $relative || str_contains( $relative, '..' ) ) {
			return;
		}

		$relative_path = str_replace( '\\', '/', $relative );
		$file          = __DIR__ . '/includes/' . $relative_path . '.php';

		if ( ! is_readable( $file ) ) {
			$file = __DIR__ . '/admin/class-' . strtolower( str_replace( '_', '-', $relative_path ) ) . '.php';
		}

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

/*
── Convoca Core fallback ──────────────────────────
*/
// Core classes auto-loaded via Convoca Core's Composer PSR-4

/* ── Startup guard: convoca-common must be active ── */
if ( ! class_exists( '\\Convoca\\Core\\Utils' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>' .
			'Convoca Gateway requiere el plugin Convoca Core activo.' .
			'</p></div>';
		}
	);
	return;
}

/* ── Aviso de licencia / prueba del cobro ─────── */
add_action(
	'admin_notices',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$estado = License_Gate::estado();
		if ( 'licencia' === $estado['estado'] || 'sin_empezar' === $estado['estado'] ) {
			return;
		}

		if ( $estado['puede'] ) {
			if ( $estado['dias'] > 3 ) {
				return;
			}
			$texto = sprintf(
				/* translators: %d: días que quedan */
				_n( 'Queda %d día de prueba para crear pagos nuevos.', 'Quedan %d días de prueba para crear pagos nuevos.', $estado['dias'], 'convoca-gateway' ),
				$estado['dias']
			);
			echo '<div class="notice notice-warning"><p>' . esc_html( $texto ) . ' ' .
				'<a href="' . esc_url( admin_url( 'admin.php?page=convoca-license' ) ) . '">' .
				esc_html__( 'Activar licencia', 'convoca-gateway' ) . '</a></p></div>';
			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html( License_Gate::aviso_admin() ) . '</p></div>';
	}
);

/* ── Constants ────────────────────────────────── */
if ( ! defined( 'CONVOCA_GATEWAY_VERSION' ) ) {
	// Cache-buster de los assets. Debe seguir la versión del plugin: si se queda
	// fija, la CDN y los navegadores sirven JS/CSS viejos para esa misma URL.
	$convoca_gateway_header = get_file_data( __FILE__, array( 'Version' => 'Version' ), 'plugin' );
	define( 'CONVOCA_GATEWAY_VERSION', ! empty( $convoca_gateway_header['Version'] ) ? $convoca_gateway_header['Version'] : '2.7.0' );
}
if ( ! defined( 'CONVOCA_GATEWAY_DB_VERSION' ) ) {
	define( 'CONVOCA_GATEWAY_DB_VERSION', '2.13.6' );
}
if ( ! defined( 'CONVOCA_GATEWAY_DIR' ) ) {
	define( 'CONVOCA_GATEWAY_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'CONVOCA_GATEWAY_URL' ) ) {
	define( 'CONVOCA_GATEWAY_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'CONVOCA_GATEWAY_BASENAME' ) ) {
	define( 'CONVOCA_GATEWAY_BASENAME', plugin_basename( __FILE__ ) );
}

/*
── Autoload ───────────────────────────────────
*/
// PSR-4 autoloading handled by Composer (vendor/autoload.php)

/* ── Deactivation cleanup ── */
register_deactivation_hook(
	__FILE__,
	function () {
		Link_Expiry::unschedule();
		Email_Notifications::unschedule_reminders();
	}
);

/* ── Bootstrap ────────────────────────────────── */
add_action(
	'plugins_loaded',
	function () {
		new CPT_Pago();
		new Payment_Handler();
		new Email_Notifications();
		new Block_Gateway();
		if ( is_admin() ) {
			// La pantalla cruda de los pagos responde 500 de permisos: se lleva a la lista del plugin. Core#15.
			\Convoca\Core\Admin\Pantalla_Admin::redirigir_pantallas_crudas(
				array(
					'pago' => array( 'lista' => 'conv-gateway-payments' ),
				)
			);

			new Admin_Record_Actions();
			new Admin_Payments();
			new Admin_Settings();
			new Admin_Generador();
			new Dashboard_Widget();
		}

		// Panel de Control: los pagos pendientes se cuentan con la consulta del listado (core#150).
		// Fuera de `is_admin()` a propósito: el filtro solo se evalúa al pintar el panel, y así también
		// responde cuando el panel se renderiza desde otra entrada (procesos de fondo, comprobaciones).
		add_filter( 'convoca_dashboard_pendientes', array( Admin_Payments::class, 'anunciar_pendientes' ) );

		// Upgrade Manager (checks for DB version upgrades on admin_init).
		new Gateway_Upgrade_Manager();
	}
);

/**
 * Aviso al desinstalar: enumera qué se conserva y qué se borra (#29).
 */
add_action(
	'admin_notices',
	function () {
		$pantalla = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $pantalla || 'plugins' !== $pantalla->id || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p><strong>Convoca Gateway:</strong> al desinstalar se borran sus ajustes, la sal de firma y los avisos temporales; <strong>los pagos y recibos se conservan</strong>. La confirmación de WordPress permite cancelar. Para borrar también el histórico, define <code>CONVOCA_GATEWAY_DELETE_PAYMENTS_ON_UNINSTALL</code> en <code>wp-config.php</code>.</p></div>';
	}
);

/* ── Panel: pagos empezados que no han terminado ── */
add_action( 'wp_dashboard_setup', array( \Convoca\Gateway\Pending_Payments::class, 'register_widget' ) );

/* ── Recibo: documento propio, sin pasar por el tema ── */
add_action( 'template_redirect', array( \Convoca\Gateway\Receipt_View::class, 'maybe_render' ), 0 );

/* ── REST API Notifications ───────────────────── */
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'convoca-gateway/v1',
			'/notify',
			array(
				'methods'             => 'POST',
				'callback'            => function ( \WP_REST_Request $request ) {
					// El límite por minuto se aplica **dentro** de `process_notification`, y solo a
					// las firmas inválidas. Contando todas las peticiones, 31 POST basura por minuto
					// dejaban a Redsys recibiendo 429 en las notificaciones buenas (gateway#68).

					// Límite de tamaño del payload.
					if ( strlen( (string) $request->get_body() ) > 16384 ) {
						return new \WP_REST_Response(
							array(
								'code'    => 'payload_too_large',
								'message' => 'Payload too large',
							),
							413
						);
					}

					$handler = new \Convoca\Gateway\Payment_Handler();
					$params  = $request->get_params(); // DS_MerchantParameters, DS_Signature, etc.
					$result  = $handler->process_notification( $params );

					if ( is_wp_error( $result ) ) {
						return new \WP_REST_Response(
							array(
								'code'    => $result->get_error_code(),
								'message' => $result->get_error_message(),
							),
							'too_many_requests' === $result->get_error_code() ? 429 : 400
						);
					}

					// Return plain text 'OK' as Redsys expects.
					return new \WP_REST_Response( 'OK', 200 );
				},
				'permission_callback' => '__return_true', // IP security is handled inside process_notification.
			)
		);
	}
);

/* ── Activation ───────────────────────────────── */
register_activation_hook(
	__FILE__,
	function () {
		CPT_Pago::register();
		flush_rewrite_rules();
		add_option( 'convoca_gateway_db_version', CONVOCA_GATEWAY_DB_VERSION, '', false );
		Link_Expiry::schedule();
		Email_Notifications::schedule_reminders();
		// La prueba de 14 días empieza al instalar, no al primer cobro ni al abrir una página.
		License_Gate::registrar_uso();
	}
);

/* ── Cron: aviso de caducidad de enlaces (D21b) ── */
add_action( 'convoca_gateway_expiry_notice', array( \Convoca\Gateway\Link_Expiry::class, 'run_expiry_notices' ) );

/*
 * Cron: recordatorio de pagos que se quedaron a medias.
 */
// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- añade una frecuencia propia; no toca las de WordPress ni las de otros plugins.
add_filter( 'cron_schedules', array( \Convoca\Gateway\Email_Notifications::class, 'register_schedule' ) );
add_action( 'convoca_gateway_pending_reminder', array( \Convoca\Gateway\Email_Notifications::class, 'maybe_send_pending_reminders' ) );

// El cron también se asegura en cada arranque: al actualizar el plugin (que es lo
// normal en un sitio en marcha) el gancho de activación no corre, y sin esto el
// recordatorio no se programaría nunca en las instalaciones existentes.
add_action( 'init', array( \Convoca\Gateway\Email_Notifications::class, 'schedule_reminders' ) );

/* ── Recibos/justificantes: numeración anual al completar pago (D23/D24) ── */
add_action( 'convoca_gateway_payment_completed', array( \Convoca\Gateway\Receipt_Generator::class, 'maybe_generate' ), 5, 1 );

/* ── Cuota o inscripción cobrada: su enlace se cierra (los de donativo, no) ── */
add_action( 'convoca_gateway_payment_completed', array( \Convoca\Gateway\Link_Expiry::class, 'on_payment_completed' ), 20, 2 );

/*
 * Puente de cobros: este plugin se registra en la fachada del núcleo.
 *
 * El núcleo (Core\Payments) ya no nombra nuestras clases: pregunta por filtro y aquí se le contesta.
 * Va antes de la API pública de abajo porque la fachada se resuelve al llamarla, no al cargar.
 */
\Convoca\Gateway\Payments_Backend::register();

/* ── Public API Functions ─────────────────────── */

if ( ! function_exists( 'convoca_gateway_create_payment' ) ) {
	/**
	 * Global wrapper to create a payment.
	 *
	 * @param array<string, mixed> $args Payment arguments (amount_cents, origin, etc.).
	 * @return array<string, mixed>|\WP_Error Payment creation result with URL.
	 */
	function convoca_gateway_create_payment( array $args ): array|\WP_Error {
		return \Convoca\Gateway\Payment_Handler::create_payment( $args );
	}
}

if ( ! function_exists( 'convoca_get_gateway_settings' ) ) {
	/**
	 * Retrieve Gateway settings.
	 *
	 * @return array<string, mixed>
	 */
	function convoca_get_gateway_settings(): array {
		return get_option( 'convoca_gateway_settings', array() );
	}
}

/*
 * Diagnóstico compartido: el gateway aporta sus comprobaciones a la página Salud del núcleo.
 */
add_filter( 'convoca_system_checks', array( '\Convoca\Gateway\Diagnostic', 'aportar_checks' ), 10, 2 );
