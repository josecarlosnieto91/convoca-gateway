<?php
/**
 * El email del formulario manual y el de la página sin plantilla se guardan como pagador.
 *
 * El formulario manual pedía «Email para el recibo» pero solo lo guardaba en
 * `_convoca_recipient_email`; la confirmación y el recibo miran `_convoca_payer_email`.
 * Además, en páginas no-plantilla los botones de método eran enlaces GET que descartaban
 * el correo tecleado.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\CPT_Pago;
use Convoca\Gateway\Payment_Handler;
use PHPUnit\Framework\TestCase;

final class PagoManualEmailTest extends TestCase {

	private bool $proPrevio = true;

	protected function setUp(): void {
		parent::setUp();

		$this->proPrevio = License_Manager_Doble::$pro;

		$_GET                     = array();
		$_POST                    = array();
		$GLOBALS['__gw_meta']     = array();
		$GLOBALS['__gw_inserted'] = array();
		$GLOBALS['__gw_nonces']   = array();
		$GLOBALS['__gw_rate_ok']  = true;
		$GLOBALS['__gw_options']  = array(
			'convoca_gateway_settings' => array(
				'merchant_code' => '999999999',
				'secret_key'    => 'clave-de-prueba-para-email',
				'iban'          => 'ES00 0000 0000 0000 0000 0000',
				'beneficiary'   => 'Entidad',
				'environment'   => 'test',
			),
		);

		License_Manager_Doble::$pro = true;

		$redsys = new \ReflectionClass( \Convoca\Gateway\Redsys_Client::class );
		$redsys->setStaticPropertyValue( 'settings', null );
		$handler = new \ReflectionClass( Payment_Handler::class );
		$handler->setStaticPropertyValue( 'methods_css_printed', false );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__gw_meta'], $GLOBALS['__gw_inserted'], $GLOBALS['__gw_nonces'], $GLOBALS['__gw_rate_ok'], $GLOBALS['__gw_options'] );
		$_GET  = array();
		$_POST = array();
		License_Manager_Doble::$pro = $this->proPrevio;

		$redsys = new \ReflectionClass( \Convoca\Gateway\Redsys_Client::class );
		$redsys->setStaticPropertyValue( 'settings', null );
		$handler = new \ReflectionClass( Payment_Handler::class );
		$handler->setStaticPropertyValue( 'methods_css_printed', false );

		parent::tearDown();
	}

	private function handler(): Payment_Handler {
		return ( new \ReflectionClass( Payment_Handler::class ) )->newInstanceWithoutConstructor();
	}

	/**
	 * @param array<int, mixed> $args Argumentos.
	 * @return mixed
	 */
	private function call( string $method, array $args = array() ) {
		$reflection = new \ReflectionMethod( Payment_Handler::class, $method );

		return $reflection->invokeArgs( $this->handler(), $args );
	}

	/**
	 * El alta de un pago manual con `email` guarda el correo también como pagador.
	 */
	public function test_crear_enlace_con_email_lo_guarda_como_pagador(): void {
		$id = CPT_Pago::create_link_payment(
			array(
				'amount'     => 10,
				'concepto'   => 'Cuota manual',
				'email'      => 'pagadora@example.test',
				'method'     => 'tarjeta',
				'expires_at' => 'never',
				'origin'     => 'manual',
			)
		);

		$this->assertIsInt( $id );
		$this->assertSame(
			'pagadora@example.test',
			get_post_meta( $id, '_convoca_payer_email', true ),
			'El correo del formulario manual tiene que ser el del pagador.'
		);
	}

	/**
	 * El envío del formulario manual guarda el email en `_convoca_payer_email`.
	 */
	public function test_el_formulario_manual_guarda_el_email_como_pagador(): void {
		$_POST = array(
			'amount'                 => '25',
			'description'            => 'Cuota',
			'email'                  => 'socio@example.test',
			'convoca_gateway_method' => 'tarjeta',
		);

		$this->call( 'handle_manual_payment_submission' );

		$creado = (int) array_key_last( $GLOBALS['__gw_inserted'] );
		$this->assertGreaterThan( 0, $creado );
		$this->assertSame(
			'socio@example.test',
			get_post_meta( $creado, '_convoca_payer_email', true ),
			'Sin payer_email no se envía ni recibo ni confirmación.'
		);
	}

	/**
	 * En una página no-plantilla los métodos son botones submit para no perder el correo.
	 */
	public function test_el_formulario_no_plantilla_envia_el_email_con_el_metodo(): void {
		$html = $this->call(
			'render_link_form',
			array(
				820,
				array( '_convoca_status' => 'pending' ),
				'Cuota',
				2500,
				'any',
				'',
				array(),
				false,
			)
		);

		$this->assertStringContainsString( 'name="convoca_gateway_method"', $html, 'El método tiene que viajar en el POST.' );
		$this->assertStringContainsString( 'type="submit"', $html );
		$this->assertStringNotContainsString( '<a href="https://example.com/pago/?convoca_gateway_method', $html, 'Un enlace GET descarta el correo del formulario.' );
	}

	/**
	 * Y al pulsar un método en una página no-plantilla el correo del POST se guarda y se va al TPV.
	 */
	public function test_metodo_por_post_en_no_plantilla_guarda_email_y_redirige(): void {
		$GLOBALS['__gw_meta'][821] = array(
			'_convoca_status'        => 'pending',
			'_convoca_origin'        => 'enlace',
			'_convoca_amount_cents'  => 2500,
			'_convoca_product_desc'  => 'Cuota',
			'_convoca_link_key'      => 'token-821',
			'_convoca_expires_at'    => 0,
			'_convoca_order_id'      => 'PED-821',
			'_convoca_currency'      => '978',
		);
		$_GET = array(
			'convoca_gateway_pago' => '821',
			'convoca_gateway_key'  => 'token-821',
		);
		$_POST = array(
			'convoca_gateway_email'  => 'desde-post@example.test',
			'convoca_pay_nonce'      => 'nonce-bueno',
			'convoca_gateway_method' => 'tarjeta',
		);
		$GLOBALS['__gw_nonces'] = array( 'nonce-bueno' );

		$html = (string) $this->call( 'render_link_payment_page', array( 821, 'token-821' ) );

		$this->assertSame(
			'desde-post@example.test',
			get_post_meta( 821, '_convoca_payer_email', true ),
			'El correo que viaja con el botón del método se guarda.'
		);
		$this->assertStringContainsString( 'sis-t.redsys.es', $html, 'Con el método en POST se continúa al TPV.' );
	}
}
