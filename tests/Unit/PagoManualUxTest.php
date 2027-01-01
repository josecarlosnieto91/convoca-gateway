<?php
/**
 * La página de pago manual habla en lenguaje de quien paga y se viste como las demás (#113).
 *
 * Antes decía «Emitir Pago Nuevo», «Concepto o Actividad», el aviso de privacidad iba detrás del
 * botón, el contenedor llevaba clases del tema (`convoca-card`) que le quitaban la tarjeta y los
 * encabezados empezaban en h3 colgando del h1 de la página.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use PHPUnit\Framework\TestCase;

final class PagoManualUxTest extends TestCase {

	protected function setUp(): void {
		foreach ( array( 'CPT_Pago', 'Redsys_Client', 'Link_Expiry', 'Payment_Handler' ) as $class ) {
			$path = dirname( __DIR__, 2 ) . '/includes/' . $class . '.php';
			if ( file_exists( $path ) ) {
				require_once $path;
			}
		}
		$_GET  = array();
		$_POST = array();

		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_options'] = array(
			'convoca_gateway_settings' => array(
				'merchant_code'   => '999999999',
				'secret_key'      => 'clave-de-prueba',
				'iban'            => 'ES00 0000 0000 0000 0000 0000',
				'beneficiary'     => 'Entidad',
				'privacidad_texto' => 'Responsable: Entidad de prueba.',
				'privacidad_url'  => 'https://ejemplo.test/privacidad/',
			),
		);
		$this->resetCaches();
	}

	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		$GLOBALS['__gw_options'] = array();
		$this->resetCaches();
	}

	private function resetCaches(): void {
		$redsys = new \ReflectionClass( \Convoca\Gateway\Redsys_Client::class );
		$redsys->setStaticPropertyValue( 'settings', null );

		$handler = new \ReflectionClass( \Convoca\Gateway\Payment_Handler::class );
		$handler->setStaticPropertyValue( 'methods_css_printed', false );
	}

	private function call( string $method, array $args = array() ) {
		$handler  = new \ReflectionClass( \Convoca\Gateway\Payment_Handler::class );
		$callable = $handler->getMethod( $method );

		return $callable->invokeArgs( $handler->newInstanceWithoutConstructor(), $args );
	}

	public function test_habla_en_lenguaje_de_quien_paga(): void {
		$_GET['convoca_gateway_method'] = 'tarjeta';

		$html = $this->call( 'render_manual_form' );

		$this->assertStringContainsString( 'Pagar', $html );
		$this->assertStringContainsString( 'Importe (€)', $html );
		$this->assertStringContainsString( 'Concepto', $html );
		$this->assertStringNotContainsString( 'Emitir Pago Nuevo', $html, 'un backoffice no emite pagos: la persona paga' );
		$this->assertStringNotContainsString( 'Concepto o Actividad', $html );
	}

	public function test_el_aviso_de_privacidad_va_antes_del_boton(): void {
		foreach ( array( 'tarjeta', 'bizum' ) as $metodo ) {
			$_GET['convoca_gateway_method'] = $metodo;

			$html       = $this->call( 'render_manual_form' );
			$pos_aviso  = strpos( $html, 'conv-privacy-note' );
			$pos_boton  = strpos( $html, 'form-actions' );

			$this->assertNotFalse( $pos_aviso, 'hay aviso en ' . $metodo );
			$this->assertNotFalse( $pos_boton, 'hay botón en ' . $metodo );
			$this->assertLessThan( $pos_boton, $pos_aviso, 'se informa ANTES de enviar, como en el enlace y el donativo' );
		}
	}

	public function test_la_tarjeta_usa_las_mismas_clases_que_el_enlace(): void {
		$_GET['convoca_gateway_method'] = 'tarjeta';

		$html = $this->call( 'render_manual_form' );

		$this->assertStringContainsString( 'class="conv-payment-wrapper convoca-form"', $html );
		$this->assertStringNotContainsString( 'convoca-card', $html, 'la clase del tema anulaba la sombra y el relleno de la tarjeta' );
		$this->assertStringNotContainsString( 'card-glass', $html );
	}

	public function test_jerarquia_de_encabezados_sin_saltos(): void {
		$paso1 = $this->call( 'render_manual_form' );
		$this->assertStringContainsString( '<h2', $paso1, 'el primer encabezado del plugin es h2, no h3' );
		$this->assertStringContainsString( '<h3 class="conv-methods-heading">', $paso1 );
		$this->assertStringNotContainsString( '<h4 class="conv-methods-heading">', $paso1, 'h4 colgando de un h2 es un salto' );

		$_GET['convoca_gateway_method'] = 'tarjeta';
		$paso2                          = $this->call( 'render_manual_form' );
		$this->assertStringContainsString( '<h2', $paso2 );
		$this->assertStringNotContainsString( '<h3 class="text-gradient">', $paso2 );
	}

	public function test_el_error_del_importe_es_el_mismo_que_en_el_donativo_y_conserva_lo_tecleado(): void {
		$_POST = array(
			'amount'                 => '0.30',
			'description'            => 'Taller de aves',
			'email'                  => 'paga@example.com',
			'convoca_gateway_method' => 'tarjeta',
		);

		$html = $this->call( 'handle_manual_payment_submission' );

		$this->assertStringContainsString( 'El importe mínimo es de 0,50 €.', $html );
		$this->assertStringNotContainsString( '0,50€', $html );
		$this->assertStringContainsString( 'value="0.30"', $html, 'no se borra lo tecleado al fallar' );
		$this->assertStringContainsString( 'Taller de aves', $html );
		$this->assertStringContainsString( 'paga@example.com', $html );
	}
}
