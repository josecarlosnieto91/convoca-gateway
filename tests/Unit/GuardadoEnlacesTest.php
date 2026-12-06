<?php
/**
 * El guardado de enlaces tiene manejador en `admin-post.php`.
 *
 * `Admin_Links` solo se construía al pintar su pantalla, y `admin-post.php` **no** ejecuta
 * `admin_menu`: el hook `admin_post_convoca_gateway_save_link` no existía y «Guardar cambios» acababa
 * en una página en blanco sin aplicar nada (gateway#69).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Generador;
use Convoca\Gateway\Admin_Links;
use PHPUnit\Framework\TestCase;

final class GuardadoEnlacesTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_hooks'] = array();
	}

	/**
	 * Limpieza.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['__gw_hooks'] );

		parent::tearDown();
	}

	/**
	 * Devuelve los callbacks enganchados a un hook.
	 *
	 * @param string $hook Hook.
	 * @return array<int, mixed>
	 */
	private function enganchados( string $hook ): array {
		$salida = array();

		foreach ( $GLOBALS['__gw_hooks'] ?? array() as $entrada ) {
			if ( $hook === $entrada[0] ) {
				$salida[] = $entrada[1];
			}
		}

		return $salida;
	}

	/**
	 * `Admin_Generador` engancha el guardado: es quien se construye en `plugins_loaded`.
	 */
	public function test_el_generador_engancha_el_guardado(): void {
		new Admin_Generador();

		$callbacks = $this->enganchados( 'admin_post_convoca_gateway_save_link' );

		$this->assertNotEmpty( $callbacks, 'sin manejador, admin-post.php no guarda nada' );

		$metodo = null;
		foreach ( $callbacks as $callback ) {
			if ( is_array( $callback ) && $callback[0] instanceof Admin_Generador ) {
				$metodo = $callback[1];
			}
		}

		$this->assertSame( 'handle_save_link', $metodo );
		$this->assertTrue( method_exists( Admin_Generador::class, 'handle_save_link' ) );
	}

	/**
	 * El listado no lo engancha por su cuenta: si se construye al pintar, sería un hook que solo
	 * existe en la pantalla — justo el fallo. Y si se construyera dos veces, el guardado iría doble.
	 */
	public function test_el_listado_no_engancha_el_guardado(): void {
		new Admin_Links();

		$this->assertSame(
			array(),
			$this->enganchados( 'admin_post_convoca_gateway_save_link' ),
			'el enganche va en el generador, no en el listado'
		);
	}

	/**
	 * El método del listado sigue existiendo y es quien hace el trabajo.
	 */
	public function test_el_listado_expone_el_manejador(): void {
		$this->assertTrue( method_exists( Admin_Links::class, 'handle_save' ) );
	}
}
