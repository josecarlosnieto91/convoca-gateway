<?php
/**
 * IBAN y clave secreta: si no valen, no se guardan.
 *
 * El aviso de error aparecía, pero el valor malo se publicaba igualmente en la página de
 * transferencia (gateway#79). Y el IBAN solo se miraba de forma, sin el dígito de control mod-97: una
 * cuenta inventada tiene la misma pinta que una buena.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Settings;
use PHPUnit\Framework\TestCase;

final class IbanYClaveTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_options']         = array();
		$GLOBALS['__gw_settings_errors'] = array();

		License_Manager_Doble::$pro = true;
	}

	/**
	 * Limpieza.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$GLOBALS['__gw_options']         = array();
		$GLOBALS['__gw_settings_errors'] = array();

		License_Manager_Doble::$pro = true;

		parent::tearDown();
	}

	/**
	 * Ajustes del plugin.
	 *
	 * @return Admin_Settings
	 */
	private function ajustes(): Admin_Settings {
		return new Admin_Settings();
	}

	/**
	 * Códigos de error apuntados.
	 *
	 * @return string[]
	 */
	private function errores(): array {
		return array_column( $GLOBALS['__gw_settings_errors'] ?? array(), 'code' );
	}

	// ── IBAN ──────────────────────────────────────────────────────────────────────────────

	/**
	 * El mod-97 distingue un IBAN de verdad de uno con la misma pinta.
	 */
	public function test_el_digito_de_control_del_iban(): void {
		$this->assertTrue( Admin_Settings::iban_valido( 'ES9121000418450200051332' ) );
		$this->assertTrue( Admin_Settings::iban_valido( 'ES91 2100 0418 4502 0005 1332' ), 'los espacios dan igual' );
		$this->assertTrue( Admin_Settings::iban_valido( 'GB82WEST12345698765432' ) );

		$this->assertFalse( Admin_Settings::iban_valido( 'ES9121000418450200051331' ), 'un dígito cambiado no cuadra' );
		$this->assertFalse( Admin_Settings::iban_valido( 'ES91210004184502000513' ), 'demasiado corto' );
		$this->assertFalse( Admin_Settings::iban_valido( 'ES9121000418450200' ), 'más corto que cualquier IBAN' );
		$this->assertFalse( Admin_Settings::iban_valido( '1234' ) );
	}

	/**
	 * Un IBAN con el dígito de control malo no sustituye al bueno.
	 */
	public function test_un_iban_invalido_conserva_el_anterior(): void {
		update_option( 'convoca_gateway_settings', array( 'iban' => 'ES9121000418450200051332' ) );

		$guardado = $this->ajustes()->sanitize(
			array(
				'_tab' => 'general',
				'iban' => 'ES9121000418450200051331',
			)
		);

		$this->assertContains( 'convoca_gateway_validation', $this->errores() );
		$this->assertSame(
			'ES9121000418450200051332',
			$guardado['iban'],
			'un IBAN malo se publica en la página de transferencia: no puede pisar al bueno'
		);
	}

	/**
	 * Uno bueno sí se guarda.
	 */
	public function test_un_iban_valido_se_guarda(): void {
		$guardado = $this->ajustes()->sanitize(
			array(
				'_tab' => 'general',
				'iban' => 'ES9121000418450200051332',
			)
		);

		$this->assertSame( 'ES9121000418450200051332', $guardado['iban'] );
		$this->assertNotContains( 'convoca_gateway_validation', $this->errores() );
	}

	/**
	 * Dejar el IBAN vacío es legítimo: se quita el dato de transferencia.
	 */
	public function test_dejar_el_iban_vacio_es_valido(): void {
		update_option( 'convoca_gateway_settings', array( 'iban' => 'ES9121000418450200051332' ) );

		$guardado = $this->ajustes()->sanitize(
			array(
				'_tab' => 'general',
				'iban' => '',
			)
		);

		$this->assertSame( '', $guardado['iban'] );
	}

	// ── clave secreta ─────────────────────────────────────────────────────────────────────

	/**
	 * Una clave corta no se guarda: se avisa y se conserva la que había.
	 */
	public function test_una_clave_corta_conserva_la_anterior(): void {
		update_option( 'convoca_gateway_settings', array( 'secret_key' => 'enc:clave-ya-guardada-de-32-bytes' ) );

		$guardado = $this->ajustes()->sanitize(
			array(
				'_tab'       => 'general',
				'secret_key' => 'corta',
			)
		);

		$this->assertContains( 'convoca_gateway_secret_short', $this->errores() );
		$this->assertSame( 'enc:clave-ya-guardada-de-32-bytes', $guardado['secret_key'] );
	}

	/**
	 * Una clave de longitud suficiente se guarda cifrada.
	 */
	public function test_una_clave_larga_se_guarda_cifrada(): void {
		$guardado = $this->ajustes()->sanitize(
			array(
				'_tab'       => 'general',
				'secret_key' => 'clave-secreta-de-prueba-larga',
			)
		);

		$this->assertStringStartsWith( 'enc:', (string) $guardado['secret_key'] );
		$this->assertNotSame( 'clave-secreta-de-prueba-larga', $guardado['secret_key'] );
		$this->assertNotContains( 'convoca_gateway_secret_short', $this->errores() );
	}
}
