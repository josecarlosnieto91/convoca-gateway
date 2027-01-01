<?php
/**
 * Los últimos bajos: diagnóstico, panel de pendientes y respuesta REST del cobro por token.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Diagnostic;
use Convoca\Gateway\Pending_Payments;
use Convoca\Gateway\Redsys_Client;
use PHPUnit\Framework\TestCase;

final class UltimosBajosTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_options']         = array();
		$GLOBALS['__gw_meta']            = array();
		$GLOBALS['__gw_posts']           = array();
		$GLOBALS['__gw_settings_errors'] = array();
		$GLOBALS['__gw_hijos']           = array();

		unset( $GLOBALS['__gw_http_response'] );

		if ( ! defined( 'CONVOCA_GATEWAY_SECRET_KEY' ) ) {
			define( 'CONVOCA_GATEWAY_SECRET_KEY', base64_encode( str_repeat( 'A', 24 ) ) );
		}
	}

	/**
	 * Limpieza.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_hijos']   = array();

		unset( $GLOBALS['__gw_http_response'] );

		parent::tearDown();
	}

	/**
	 * Configura el comercio.
	 *
	 * @param array<string, mixed> $extra Ajustes adicionales.
	 * @return void
	 */
	private function configurar( array $extra = array() ): void {
		$GLOBALS['__gw_options']['convoca_gateway_settings'] = array_merge(
			array(
				'merchant_code' => '999008881',
				'terminal'      => '001',
				'environment'   => 'test',
			),
			$extra
		);

		$settings = new \ReflectionProperty( Redsys_Client::class, 'settings' );
		$settings->setValue( null, null );
	}

	// ── #88: el diagnóstico compara la clave descifrada ──────────────────────────────────

	/**
	 * Con la clave guardada cifrada, una clave de test se reconoce igual.
	 */
	public function test_el_diagnostico_reconoce_una_clave_de_test_cifrada(): void {
		$clave_test = 'sq7H8UFiN7w5oZ8xP2vT9mL4kJ6gH3n';

		$this->configurar(
			array(
				'environment' => 'production',
				'secret_key'  => Redsys_Client::encrypt_key( $clave_test ),
			)
		);

		$resultado = Diagnostic::check_environment();

		$this->assertSame( Diagnostic::SEVERITY_WARNING, $resultado['severity'], 'una clave de test en producción tiene que avisar' );
		$this->assertStringContainsString( 'test', strtolower( (string) $resultado['message'] ) );
	}

	/**
	 * Una clave de producción cifrada no avisa.
	 */
	public function test_una_clave_de_produccion_cifrada_no_avisa(): void {
		$this->configurar(
			array(
				'environment' => 'production',
				'secret_key'  => Redsys_Client::encrypt_key( 'clave-de-produccion-larga-y-normal' ),
			)
		);

		$resultado = Diagnostic::check_environment();

		$this->assertSame( Diagnostic::SEVERITY_OK, $resultado['severity'] );
	}

	/**
	 * La clave pública de pruebas de Redsys en Producción avisa (#99).
	 */
	public function test_la_clave_publica_de_pruebas_en_produccion_avisa(): void {
		$this->configurar(
			array(
				'environment' => 'production',
				'secret_key'  => Redsys_Client::encrypt_key( Redsys_Client::CLAVE_PRUEBAS ),
			)
		);

		$resultado = Diagnostic::check_environment();

		$this->assertSame( Diagnostic::SEVERITY_WARNING, $resultado['severity'], 'la clave de pruebas de Redsys en producción tiene que avisar' );
		$this->assertStringContainsString( 'test', strtolower( (string) $resultado['message'] ) );
	}

	// ── #89: el panel cuenta lo que hay, no el tamaño de la lista ─────────────────────

	/**
	 * Con más de cincuenta pagos atascados, el panel no puede decir «50».
	 */
	public function test_el_panel_cuenta_todos_los_pendientes(): void {
		$ids = range( 1, 120 );
		$GLOBALS['__gw_hijos'] = $ids;

		$reflejo = new \ReflectionMethod( Pending_Payments::class, 'stuck_ids' );
		$todos   = $reflejo->invoke( null, null, -1 );

		$this->assertCount( 120, $todos, 'el recuento no se queda en cincuenta' );
	}

	// ── #90: la respuesta REST se coteja con lo pedido ──────────────────────────────────

	/**
	 * Prepara una respuesta REST firmada con los parámetros dados.
	 *
	 * @param string $order  Pedido que firma Redsys.
	 * @param int    $amount Importe.
	 * @return void
	 */
	private function respuesta_rest( string $order, int $amount, string $response = '0000' ): void {
		$params = array(
			'Ds_Order'        => $order,
			'Ds_Amount'       => (string) $amount,
			'Ds_Response'     => $response,
			'Ds_Currency'     => Redsys_Client::CURRENCY_EUR,
			'Ds_MerchantCode' => Redsys_Client::merchant_code(),
		);

		$mp = Redsys_Client::base64url_encode( (string) wp_json_encode( $params ) );

		$payload = array(
			'Ds_SignatureVersion'   => 'HMAC_SHA512_V2',
			'Ds_MerchantParameters' => $mp,
			'Ds_Signature'          => Redsys_Client::sign_sha512_v2( $mp, $order ),
		);

		$GLOBALS['__gw_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => (string) wp_json_encode( $payload ),
		);
	}

	/**
	 * La respuesta de otro pedido, aunque venga bien firmada, se rechaza.
	 */
	public function test_una_respuesta_de_otro_pedido_se_rechaza(): void {
		$this->configurar();
		$this->respuesta_rest( 'PEDIDO-AJENO', 2500 );

		$resultado = Redsys_Client::charge_token(
			array(
				'order_id'     => 'MI-PEDIDO',
				'amount_cents' => 2500,
				'merchant_id'  => 'token-de-tarjeta',
				'product_desc' => 'Cuota',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'order_mismatch', $resultado->get_error_code(), 'la firma acredita el origen, no que sea nuestra operación' );
	}

	/**
	 * La respuesta con otro importe también.
	 */
	public function test_una_respuesta_con_otro_importe_se_rechaza(): void {
		$this->configurar();
		$this->respuesta_rest( 'MI-PEDIDO', 9900 );

		$resultado = Redsys_Client::charge_token(
			array(
				'order_id'     => 'MI-PEDIDO',
				'amount_cents' => 2500,
				'merchant_id'  => 'token-de-tarjeta',
				'product_desc' => 'Cuota',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'amount_mismatch', $resultado->get_error_code() );
	}

	/**
	 * La respuesta que sí cuadra se procesa.
	 */
	public function test_la_respuesta_correcta_se_procesa(): void {
		$this->configurar();
		$this->respuesta_rest( 'MI-PEDIDO', 2500 );

		$resultado = Redsys_Client::charge_token(
			array(
				'order_id'     => 'MI-PEDIDO',
				'amount_cents' => 2500,
				'merchant_id'  => 'token-de-tarjeta',
				'product_desc' => 'Cuota',
			)
		);

		$this->assertIsArray( $resultado );
		$this->assertTrue( $resultado['approved'] );
		$this->assertSame( 'MI-PEDIDO', $resultado['order_id'] );
	}

	// ── #94: la devolución también coteja pedido e importe ──────────────────────────────

	/**
	 * La devolución con respuesta firmada de otro pedido se rechaza.
	 */
	public function test_una_devolucion_con_respuesta_de_otro_pedido_se_rechaza(): void {
		$this->configurar();
		$this->respuesta_rest( 'PEDIDO-AJENO', 2500, '0900' );

		$resultado = Redsys_Client::refund(
			array(
				'order_id'     => 'MI-PEDIDO',
				'amount_cents' => 2500,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'order_mismatch', $resultado->get_error_code(), 'la firma acredita el origen, no que sea nuestra devolución' );
	}

	/**
	 * La devolución con otro importe también se rechaza.
	 */
	public function test_una_devolucion_con_otro_importe_se_rechaza(): void {
		$this->configurar();
		$this->respuesta_rest( 'MI-PEDIDO', 9999, '0900' );

		$resultado = Redsys_Client::refund(
			array(
				'order_id'     => 'MI-PEDIDO',
				'amount_cents' => 2500,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'amount_mismatch', $resultado->get_error_code() );
	}

	/**
	 * La devolución que sí cuadra se procesa.
	 */
	public function test_la_devolucion_correcta_se_procesa(): void {
		$this->configurar();
		$this->respuesta_rest( 'MI-PEDIDO', 2500, '0900' );

		$resultado = Redsys_Client::refund(
			array(
				'order_id'     => 'MI-PEDIDO',
				'amount_cents' => 2500,
			)
		);

		$this->assertIsArray( $resultado );
		$this->assertTrue( $resultado['approved'] );
		$this->assertSame( 'MI-PEDIDO', $resultado['order_id'] );
	}
}
