<?php
/**
 * La clave secreta: sin clave no hay avería, y se descifra una vez.
 *
 * - Sin clave configurada se marcaba «clave corrupta» y se apuntaba un error que no existía
 *   (gateway#81).
 * - `secret_key()` se llama varias veces por render, y cada llamada volvía a descifrar y a escribir
 *   la marca de reentrada: un SELECT y un UPDATE por visita, más un ERROR por llamada (gateway#80).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Core\Logger;
use Convoca\Gateway\Redsys_Client;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class ClaveSecretaTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->limpiar();
	}

	/**
	 * Limpieza.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$this->limpiar();

		parent::tearDown();
	}

	/**
	 * Deja la caché y la configuración como al principio.
	 *
	 * @return void
	 */
	private function limpiar(): void {
		$GLOBALS['__gw_options'] = array();
		Logger::$escritos        = array();

		$cache = new ReflectionProperty( Redsys_Client::class, 'secret_cache' );
		$cache->setValue( null, array() );

		$settings = new ReflectionProperty( Redsys_Client::class, 'settings' );
		$settings->setValue( null, null );
	}

	/**
	 * Guarda una configuración y limpia la caché de ajustes.
	 *
	 * @param array<string, mixed> $ajustes Ajustes.
	 * @return void
	 */
	private function configurar( array $ajustes ): void {
		$GLOBALS['__gw_options']['convoca_gateway_settings'] = $ajustes;

		$settings = new ReflectionProperty( Redsys_Client::class, 'settings' );
		$settings->setValue( null, null );
	}

	/**
	 * Entradas de error del registro.
	 *
	 * @return int
	 */
	private function errores(): int {
		return count(
			array_filter(
				Logger::$escritos,
				static fn( $entrada ) => 'error' === ( $entrada[0] ?? '' )
			)
		);
	}

	/**
	 * Sin clave configurada no se marca nada: es una instalación a medias, no una avería.
	 */
	public function test_sin_clave_no_se_marca_como_corrupta(): void {
		$this->configurar( array( 'merchant_code' => '999008881' ) );

		$this->assertSame( '', Redsys_Client::resolver_clave( '' ) );
		$this->assertArrayNotHasKey( 'convoca_gateway_secret_needs_reentry', $GLOBALS['__gw_options'] );
		$this->assertSame( 0, $this->errores(), 'no hay nada roto que avisar' );
	}

	/**
	 * Una clave en claro se devuelve tal cual y no se toca ninguna marca.
	 */
	public function test_una_clave_en_claro_se_devuelve_tal_cual(): void {
		$this->configurar( array( 'secret_key' => 'clave-en-claro-de-prueba' ) );

		$this->assertSame( 'clave-en-claro-de-prueba', Redsys_Client::resolver_clave( 'clave-en-claro-de-prueba' ) );
		$this->assertArrayNotHasKey( 'convoca_gateway_secret_needs_reentry', $GLOBALS['__gw_options'] );
	}

	/**
	 * Un `enc:` que no se descifra sí es una avería: se marca y se avisa **una** vez.
	 */
	public function test_un_descifrado_fallido_se_avisa_una_sola_vez(): void {
		// Payload con el tamaño correcto (16 bytes de IV + relleno) pero cifrado con otra sal: el
		// descifrado falla sin que openssl avise del IV.
		$corrupta = 'enc:' . base64_encode( str_repeat( 'x', 48 ) );

		Redsys_Client::resolver_clave( $corrupta );
		Redsys_Client::resolver_clave( $corrupta );
		Redsys_Client::resolver_clave( $corrupta );

		$this->assertSame( 1, $this->errores(), 'una avería, un aviso: no uno por llamada' );
		$this->assertArrayHasKey( 'convoca_gateway_secret_needs_reentry', $GLOBALS['__gw_options'] );
	}

	/**
	 * El resultado bueno también se cachea: la segunda llamada no vuelve a descifrar.
	 */
	public function test_el_resultado_bueno_se_reutiliza(): void {
		$cifrada = Redsys_Client::encrypt_key( 'clave-secreta-de-prueba-larga' );

		$this->configurar( array( 'secret_key' => $cifrada ) );

		$primera = Redsys_Client::resolver_clave( $cifrada );
		$segunda = Redsys_Client::resolver_clave( $cifrada );

		$this->assertSame( 'clave-secreta-de-prueba-larga', $primera );
		$this->assertSame( $primera, $segunda );
	}

	/**
	 * Si la clave cambia, la caché no sirve la vieja.
	 */
	public function test_cambiar_la_clave_invalida_la_cache(): void {
		$this->assertSame( 'primera-clave-de-prueba', Redsys_Client::resolver_clave( 'primera-clave-de-prueba' ) );
		$this->assertSame( 'segunda-clave-de-prueba', Redsys_Client::resolver_clave( 'segunda-clave-de-prueba' ) );
	}
}
