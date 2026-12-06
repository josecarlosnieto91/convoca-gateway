<?php

/**
 * Doble de Convoca\Core\Utils para las pruebas unitarias del Gateway.
 *
 * El núcleo no está cargado en las pruebas, y el manejador de notificaciones lo usa
 * para lanzar sus ganchos. Se anota lo que se lanza, para poder comprobarlo.
 */

namespace Convoca\Core;

if ( ! class_exists( 'Convoca\\Core\\Utils' ) ) {

	class Utils {

		/** Ganchos lanzados durante la prueba. */
		public static array $lanzados = array();

		/**
		 * Doble de Utils::do_action.
		 *
		 * @param mixed ...$args Argumentos del gancho.
		 * @return null
		 */
		public static function check_rate_limit( $action, $limit = 5, $window = 3600 ) {
			$GLOBALS['__gw_rate_calls'][] = array( $action, $limit, $window );
			return $GLOBALS['__gw_rate_ok'] ?? true;
		}

		/**
		 * Doble de Utils::do_action.
		 *
		 * Si la prueba pone `__gw_hook_lanza`, se lanza la excepción indicada: es la forma de
		 * comprobar que un hook que revienta no se lleva por delante un cobro ya confirmado.
		 *
		 * @param mixed ...$args Argumentos del gancho.
		 * @return null
		 */
		public static function do_action( ...$args ) {
			self::$lanzados[] = $args;

			// Orden relativo frente a las consultas SQL, para comprobar que el COMMIT va antes.
			if ( isset( $GLOBALS['__gw_orden'] ) ) {
				$GLOBALS['__gw_orden'][] = 'hook:' . (string) ( $args[0] ?? '' );
			}

			if ( isset( $GLOBALS['__gw_hook_lanza'] ) ) {
				throw new \RuntimeException( (string) $GLOBALS['__gw_hook_lanza'] );
			}

			return null;
		}
	}
}
