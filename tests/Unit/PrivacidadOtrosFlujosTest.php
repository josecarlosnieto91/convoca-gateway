<?php
/**
 * El deber de información (art. 13 RGPD) también se pinta en enlaces, donativos y transferencia.
 *
 * Antes solo el formulario manual llamaba a `privacy_notice()`; el resto de flujos recogían
 * email y datos fiscales sin mostrar responsable, finalidad, base jurídica ni enlace a la
 * política.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Payment_Forms;
use Convoca\Gateway\Payment_Handler;
use PHPUnit\Framework\TestCase;

final class PrivacidadOtrosFlujosTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		$_GET  = array();
		$_POST = array();
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_options'] = array(
			'convoca_gateway_settings' => array(
				'merchant_code'     => '999999999',
				'secret_key'        => 'clave-de-prueba-privacidad',
				'iban'              => 'ES00 0000 0000 0000 0000 0000',
				'beneficiary'       => 'Entidad',
				'privacidad_texto'  => 'Responsable: Entidad de prueba. Finalidad: gestionar el pago.',
				'privacidad_url'    => 'https://ejemplo.test/privacidad/',
			),
		);
		$GLOBALS['wp_page_for_privacy_policy'] = 42;

		$redsys = new \ReflectionClass( \Convoca\Gateway\Redsys_Client::class );
		$redsys->setStaticPropertyValue( 'settings', null );
		$handler = new \ReflectionClass( Payment_Handler::class );
		$handler->setStaticPropertyValue( 'methods_css_printed', false );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__gw_meta'], $GLOBALS['__gw_options'], $GLOBALS['wp_page_for_privacy_policy'] );
		$_GET  = array();
		$_POST = array();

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

	private function assertAviso( string $html, string $donde ): void {
		$this->assertStringContainsString( 'conv-privacy-note', $html, "Falta el aviso en {$donde}." );
		$this->assertStringContainsString( 'Responsable: Entidad de prueba', $html, "Falta el texto en {$donde}." );
		$this->assertStringContainsString( 'Política de privacidad', $html, "Falta el enlace a la política en {$donde}." );
		$this->assertStringContainsString( 'https://ejemplo.test/privacidad/', $html, "Falta la URL de privacidad en {$donde}." );
	}

	/**
	 * Formulario de enlace de pago (plantilla y no plantilla).
	 */
	public function test_el_formulario_de_enlace_muestra_el_aviso_de_privacidad(): void {
		foreach ( array( true, false ) as $es_plantilla ) {
			$html = (string) $this->call(
				'render_link_form',
				array(
					600,
					array( '_convoca_status' => 'pending' ),
					'Cuota anual',
					2500,
					'any',
					'',
					array(),
					$es_plantilla,
				)
			);

			$this->assertAviso( $html, $es_plantilla ? 'el enlace plantilla' : 'el enlace no plantilla' );
			$this->assertLessThan(
				strpos( $html, '</form>' ),
				strpos( $html, 'conv-privacy-note' ),
				'El aviso va dentro del formulario, antes de enviar.'
			);
		}
	}

	/**
	 * Formulario de donativo, en el paso en que ya se piden importe y correo.
	 */
	public function test_el_formulario_de_donativo_muestra_el_aviso_antes_del_boton(): void {
		$GLOBALS['__gw_meta'][601] = array(
			'_convoca_product_desc' => 'Donativo',
			'_convoca_link_key'     => 'token-601',
		);
		$_GET['convoca_gateway_method'] = 'tarjeta';

		$html = (string) $this->call( 'render_donation_form', array( 601, array() ) );

		$this->assertAviso( $html, 'el donativo' );
		$this->assertLessThan(
			strpos( $html, 'form-actions' ),
			strpos( $html, 'conv-privacy-note' ),
			'El aviso va antes del botón de continuar.'
		);
	}

	/**
	 * Pantalla de transferencia bancaria.
	 */
	public function test_la_pantalla_de_transferencia_muestra_el_aviso(): void {
		$meta = array(
			'amount_cents' => 2500,
			'order_id'     => 'PED-602',
		);

		$html = ( new Payment_Forms() )->transferencia( 602, $meta );

		$this->assertAviso( $html, 'la transferencia' );
	}
}
