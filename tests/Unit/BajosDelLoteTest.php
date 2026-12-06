<?php
/**
 * Cuatro bajos: caducidad, token del socio, recuento en lote y total del PDF.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Links;
use Convoca\Gateway\CPT_Pago;
use Convoca\Gateway\Link_Expiry;
use Convoca\Gateway\Pago_Cobros;
use PHPUnit\Framework\TestCase;

final class BajosDelLoteTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_sql']     = array();
	}

	/**
	 * Limpieza.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_sql']     = array();

		parent::tearDown();
	}

	// ── #86: caducidad ───────────────────────────────────────────────────────────────────

	/**
	 * Una fecha ilegible no puede significar «nunca caduca».
	 */
	public function test_una_fecha_ilegible_no_significa_nunca(): void {
		$resultado = Admin_Links::calcular_caducidad( '2026-13-45', false );

		$this->assertFalse( $resultado, 'el llamador tiene que poder avisar en vez de dejarlo abierto para siempre' );
	}

	/**
	 * Una fecha buena caduca al final de ese día, en la zona del sitio.
	 */
	public function test_una_fecha_buena_caduca_a_fin_del_dia(): void {
		$ts = Admin_Links::calcular_caducidad( '2026-07-15', false );

		$this->assertIsInt( $ts );
		$this->assertSame( '2026-07-15 23:59:59', wp_date( 'Y-m-d H:i:s', $ts ) );
	}

	/**
	 * «Nunca» es una decisión explícita, no el resultado de un error.
	 */
	public function test_nunca_es_cero(): void {
		$this->assertSame( 0, Admin_Links::calcular_caducidad( '', true ) );
	}

	/**
	 * Sin fecha se usa la caducidad por defecto del plugin.
	 */
	public function test_sin_fecha_usa_la_de_por_defecto(): void {
		$ts = Admin_Links::calcular_caducidad( '', false );

		$this->assertIsInt( $ts );
		$this->assertSame(
			Link_Expiry::compute_expiry_timestamp( Link_Expiry::default_expiry_days() ),
			$ts
		);
	}

	// ── #84: el token del socio compara texto con texto ──────────────────────────────────

	/**
	 * `meta_value` es texto: compararlo con `%d` deja que MySQL convierta y puede casar de más.
	 */
	public function test_el_token_del_socio_compara_como_texto(): void {
		$GLOBALS['__gw_get_var'] = '';

		Pago_Cobros::token_de_socio( 42 );

		$sql = implode( "\n", array_map( 'strval', (array) ( $GLOBALS['__gw_get_var_sql'] ?? array() ) ) );

		$this->assertStringContainsString( 'meta_value = %s', $sql, 'el valor va como texto' );
		$this->assertStringNotContainsString( 'meta_value = %d', $sql );
	}

	// ── #83: recuento de cobros en lote ──────────────────────────────────────────────────

	/**
	 * Sin enlaces no se consulta nada.
	 */
	public function test_sin_enlaces_no_se_consulta(): void {
		$this->assertSame( array(), CPT_Pago::cobros_emitidos_en_lote( array() ) );
	}

	/**
	 * Una sola consulta devuelve el mapa de cobros por enlace.
	 */
	public function test_el_lote_devuelve_el_mapa(): void {
		$GLOBALS['__gw_results_sql'] = array();
		$GLOBALS['__gw_results']     = array(
			(object) array(
				'enlace' => '10',
				'total'  => '3',
			),
			(object) array(
				'enlace' => '12',
				'total'  => '1',
			),
		);

		$mapa = CPT_Pago::cobros_emitidos_en_lote( array( 10, 11, 12 ) );

		$this->assertSame( array( 10 => 3, 12 => 1 ), $mapa );
		$this->assertCount( 1, $GLOBALS['__gw_results_sql'], 'una consulta para todos' );

		unset( $GLOBALS['__gw_results'], $GLOBALS['__gw_results_sql'] );
	}
}
