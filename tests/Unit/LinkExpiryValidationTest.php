<?php
/**
 * Una fecha de caducidad imposible no crea un enlace eterno (gateway#31).
 */

namespace Convoca\Gateway\Tests {
	use PHPUnit\Framework\TestCase;

	class LinkExpiryValidationTest extends TestCase {

		protected function setUp(): void {
			require_once dirname( __DIR__, 2 ) . '/includes/CPT_Pago.php';
			require_once dirname( __DIR__, 2 ) . '/includes/Link_Expiry.php';
			$GLOBALS['__gw_options'] = array();
		}

		public function test_una_fecha_valida_caduca_ese_dia(): void {
			$this->assertSame( gmmktime( 23, 59, 59, 12, 31, 2026 ), \Convoca\Gateway\CPT_Pago::resolve_expiry_timestamp( '2026-12-31' ) );
		}

		public function test_never_es_una_eleccion_explicita(): void {
			$this->assertSame( 0, \Convoca\Gateway\CPT_Pago::resolve_expiry_timestamp( 'never' ) );
		}

		public function test_vacio_usa_la_caducidad_por_defecto(): void {
			$this->assertGreaterThan( time(), \Convoca\Gateway\CPT_Pago::resolve_expiry_timestamp( '' ) );
		}

		public function test_una_fecha_mal_formada_se_rechaza(): void {
			$error = \Convoca\Gateway\CPT_Pago::resolve_expiry_timestamp( '31/12/2026' );
			$this->assertInstanceOf( \WP_Error::class, $error );
			$this->assertSame( 'invalid_expiry', $error->get_error_code() );
		}

		public function test_una_fecha_imposible_se_rechaza(): void {
			$error = \Convoca\Gateway\CPT_Pago::resolve_expiry_timestamp( '2026-02-31' );
			$this->assertInstanceOf( \WP_Error::class, $error );
		}
	}
}
