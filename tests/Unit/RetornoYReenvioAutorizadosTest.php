<?php
/**
 * La página de retorno y «solicitar nuevo enlace» solo actúan para quien trae la clave del pago.
 *
 * Hallazgos de la auditoría 2026-12 (críticos 56 y 57 de convoca-gateway):
 * - la página OK pintaba importe, concepto y el enlace firmado de cualquier pago con solo el ID;
 * - el POST de «solicitar nuevo enlace» aceptaba cualquier ID con un nonce anónimo.
 */

namespace Convoca\Gateway\Tests {

	use PHPUnit\Framework\TestCase;

	class RetornoYReenvioAutorizadosTest extends TestCase {

		private static $cargado = false;

		protected function setUp(): void {
			if ( ! self::$cargado ) {
				foreach ( array( 'CPT_Pago', 'Redsys_Client', 'Link_Expiry', 'Email_Notifications', 'Pago_Cobros', 'License_Gate', 'Payment_Handler' ) as $class ) {
					$path = dirname( __DIR__, 2 ) . '/includes/' . $class . '.php';
					if ( file_exists( $path ) ) {
						require_once $path;
					}
				}
				self::$cargado = true;
			}

			$GLOBALS['__gw_meta']    = array();
			$GLOBALS['__gw_emails']  = array();
			$GLOBALS['__gw_nonce_ok'] = true;
			$GLOBALS['__gw_options'] = array(
				'convoca_gateway_settings' => array(
					'merchant_code'    => '999999999',
					'secret_key'       => 'clave-de-prueba',
					'payment_page_id'  => 10,
				),
			);
			$_GET  = array();
			$_POST = array();
		}

		/** Pago de prueba con token de enlace. */
		private function pago( int $id, string $estado = 'paid', array $extra = array() ): int {
			$GLOBALS['__gw_meta'][ $id ] = array_merge(
				array(
					'_convoca_status'        => $estado,
					'_convoca_origin'        => 'enlace',
					'_convoca_link_key'      => 'token-de-prueba',
					'_convoca_expires_at'    => 0,
					'_convoca_amount_cents'  => 2500,
					'_convoca_product_desc'  => 'Cuota anual',
					'_convoca_recipient_email' => 'socia@example.com',
				),
				$extra
			);

			return $id;
		}

		private function handler() {
			return ( new \ReflectionClass( \Convoca\Gateway\Payment_Handler::class ) )->newInstanceWithoutConstructor();
		}

		private function privado( string $metodo, array $args ) {
			$ref = new \ReflectionMethod( \Convoca\Gateway\Payment_Handler::class, $metodo );

			return $ref->invokeArgs( $this->handler(), $args );
		}

		private function clave_de_retorno( int $pago_id ): string {
			$ref = new \ReflectionMethod( \Convoca\Gateway\Payment_Handler::class, 'ok_return_key' );

			return (string) $ref->invoke( null, $pago_id );
		}

		private function correos(): int {
			return count( $GLOBALS['__gw_emails'] );
		}

		// ── Página OK — hallazgo 56 ───────────────────────────────────

		public function test_pagina_ok_sin_clave_no_expone_importe_ni_concepto(): void {
			$id = $this->pago( 700 );
			$_GET = array( 'convoca_gateway_pago' => (string) $id );

			$html = $this->handler()->render_ok_page( array() );

			$this->assertStringNotContainsString( '25,00', $html, 'El importe de un pago no puede salir con solo el ID.' );
			$this->assertStringNotContainsString( 'Cuota anual', $html, 'El concepto de un pago no puede salir con solo el ID.' );
		}

		public function test_pagina_ok_sin_clave_no_ofrece_enlace_de_pago(): void {
			$id = $this->pago( 701, 'pending' );
			$_GET = array( 'convoca_gateway_pago' => (string) $id );

			$html = $this->handler()->render_ok_page( array() );

			$this->assertStringNotContainsString( 'convoca_gateway_key', $html, 'No se firma un enlace de pago desde un ID sin autorización.' );
			$this->assertStringNotContainsString( 'Intentar completar el pago', $html );
		}

		public function test_pagina_ok_con_la_clave_del_enlace_muestra_el_pago(): void {
			$id = $this->pago( 702 );
			$_GET = array(
				'convoca_gateway_pago' => (string) $id,
				'convoca_gateway_key'  => 'token-de-prueba',
			);

			$html = $this->handler()->render_ok_page( array() );

			$this->assertStringContainsString( '25,00', $html );
			$this->assertStringContainsString( 'Cuota anual', $html );
		}

		public function test_pagina_ok_con_la_clave_de_retorno_muestra_el_pago(): void {
			$id = $this->pago( 703, 'paid', array( '_convoca_link_key' => '' ) );
			$_GET = array(
				'convoca_gateway_pago' => (string) $id,
				'convoca_gateway_key'  => $this->clave_de_retorno( $id ),
			);

			$html = $this->handler()->render_ok_page( array() );

			$this->assertStringContainsString( '25,00', $html );
			$this->assertStringContainsString( 'Cuota anual', $html );
		}

		public function test_pagina_ok_con_clave_ajena_no_muestra_el_pago(): void {
			$id  = $this->pago( 704 );
			$otro = $this->pago( 705 );
			$_GET = array(
				'convoca_gateway_pago' => (string) $id,
				'convoca_gateway_key'  => 'token-de-otro-pago',
			);

			$html = $this->handler()->render_ok_page( array() );

			$this->assertStringNotContainsString( 'Cuota anual', $html );
			$this->assertStringNotContainsString( 'convoca_gateway_key', $html );
		}

		// ── Justificante — hallazgo 62 ───────────────────────────────

		public function test_subir_justificante_sin_clave_no_toca_el_pago(): void {
			$id = $this->pago( 720, 'pending', array( '_convoca_method' => 'transferencia' ) );
			$_GET  = array( 'convoca_gateway_pago' => (string) $id );
			$_POST = array( 'convoca_gateway_upload_proof' => '1' );
			$_FILES = array(
				'convoca_gateway_proof_file' => array(
					'name'     => 'falso.pdf',
					'tmp_name' => '/tmp/falso.pdf',
					'size'     => 10,
				),
			);

			$this->handler()->render_payment_page( array() );

			$this->assertArrayNotHasKey( '_convoca_proof_file', $GLOBALS['__gw_meta'][ $id ] ?? array(), 'sin clave no se sube nada' );
		}

		public function test_subir_justificante_con_la_clave_pero_pago_pagado_no_se_procesa(): void {
			$id = $this->pago( 721, 'paid', array( '_convoca_method' => 'transferencia' ) );
			$_GET  = array(
				'convoca_gateway_pago' => (string) $id,
				'convoca_gateway_key'  => 'token-de-prueba',
			);
			$_POST = array(
				'convoca_gateway_upload_proof' => '1',
				'convoca_gateway_key'          => 'token-de-prueba',
			);

			$handler = $this->handler();
			$handler->render_payment_page( array() );

			$prop = new \ReflectionProperty( \Convoca\Gateway\Payment_Handler::class, 'upload_error' );
			$this->assertStringContainsString( 'ya no admite', (string) $prop->getValue( $handler ) );
			$this->assertArrayNotHasKey( '_convoca_proof_file', $GLOBALS['__gw_meta'][ $id ] );
		}

		public function test_el_justificante_solo_vale_para_transferencia(): void {
			$id = $this->pago( 722, 'pending', array( '_convoca_method' => 'tarjeta' ) );
			$_GET  = array(
				'convoca_gateway_pago' => (string) $id,
				'convoca_gateway_key'  => 'token-de-prueba',
			);
			$_POST = array(
				'convoca_gateway_upload_proof' => '1',
				'convoca_gateway_key'          => 'token-de-prueba',
			);

			$handler = $this->handler();
			$handler->render_payment_page( array() );

			$prop = new \ReflectionProperty( \Convoca\Gateway\Payment_Handler::class, 'upload_error' );
			$this->assertStringContainsString( 'transferencia', (string) $prop->getValue( $handler ) );
		}


		// ── .htaccess de subidas — hallazgo 63 ─────────────────────

		public function test_el_htaccess_de_subidas_no_usa_php_flag(): void {
			$fuente = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Payment_Handler.php' );

			$this->assertStringNotContainsString( 'php_flag engine', $fuente, 'con PHP-FPM, php_flag en .htaccess da 500' );
			$this->assertStringContainsString( 'Require all denied', $fuente );
		}

		// ── Solicitar nuevo enlace — hallazgo 57 ─────────────────────

		public function test_regenerar_sin_la_clave_del_enlace_no_renueva_ni_manda_correo(): void {
			$id = $this->pago( 710, 'pending', array( '_convoca_expires_at' => 1000 ) );
			$_POST = array( 'convoca_gateway_pago' => (string) $id );
			$antes = $GLOBALS['__gw_meta'][ $id ]['_convoca_expires_at'];

			$html = $this->privado( 'handle_regenerate_link', array() );

			$this->assertStringNotContainsString( 'window.location', $html, 'No se entrega un enlace nuevo sin la clave.' );
			$this->assertSame( $antes, $GLOBALS['__gw_meta'][ $id ]['_convoca_expires_at'], 'La caducidad no se alarga sin autorización.' );
			$this->assertSame( 0, $this->correos(), 'No se manda correo a terceros.' );
		}

		public function test_regenerar_con_la_clave_renueva_y_manda_correo(): void {
			$id = $this->pago( 711, 'pending', array( '_convoca_expires_at' => 1000 ) );
			$_POST = array(
				'convoca_gateway_pago' => (string) $id,
				'convoca_gateway_key'  => 'token-de-prueba',
			);

			$html = $this->privado( 'handle_regenerate_link', array() );

			$this->assertStringContainsString( 'convoca_gateway_key=token-de-prueba', $html );
			$this->assertGreaterThan( 1000, (int) $GLOBALS['__gw_meta'][ $id ]['_convoca_expires_at'] );
			$this->assertSame( 1, $this->correos() );
		}

		public function test_regenerar_repetido_en_menos_de_dos_minutos_no_manda_otro_correo(): void {
			$id = $this->pago(
				712,
				'pending',
				array(
					'_convoca_expires_at'      => 1000,
					'_convoca_last_regenerate_at' => time(),
				)
			);
			$_POST = array(
				'convoca_gateway_pago' => (string) $id,
				'convoca_gateway_key'  => 'token-de-prueba',
			);

			$html = $this->privado( 'handle_regenerate_link', array() );

			$this->assertStringNotContainsString( 'window.location', $html );
			$this->assertSame( 0, $this->correos(), 'El reenvío va limitado por pago.' );
		}
	}
}
