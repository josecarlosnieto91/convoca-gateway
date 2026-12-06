<?php
/**
 * La cerradura del pago bloquea una fila, no un rango.
 *
 * `find_by_order_locked()` hacía `SELECT … JOIN postmeta … FOR UPDATE`: InnoDB cerraba **todas** las
 * filas de `_convoca_order_id` que examinaba. Con una notificación ejecutando hooks y correo dentro de
 * la transacción, las demás esperaban en cola, y probablemente también la creación de pagos que
 * inserta ese meta (gap lock).
 *
 * Ahora se resuelve el pago sin bloquear y se bloquea solo su fila.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\CPT_Pago;
use PHPUnit\Framework\TestCase;

final class CerraduraPagoTest extends TestCase {

	/**
	 * Deja limpio el registro de consultas.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_get_var_sql'] = array();
		unset( $GLOBALS['__gw_get_var'] );
	}

	/**
	 * Sin pago, no hay nada que bloquear.
	 */
	public function test_sin_pago_no_bloquea(): void {
		$GLOBALS['__gw_get_var'] = array( 0 );

		$this->assertNull( CPT_Pago::find_by_order_locked( 'NO-EXISTE' ) );
		$this->assertCount( 1, $GLOBALS['__gw_get_var_sql'], 'no se bloquea nada si no hay pago' );
	}

	/**
	 * La búsqueda del pago no bloquea: ni `FOR UPDATE` ni `LOCK IN SHARE MODE`.
	 */
	public function test_la_busqueda_no_bloquea(): void {
		$GLOBALS['__gw_get_var'] = array( 4321, 4321 );

		CPT_Pago::find_by_order_locked( 'ORDEN-1' );

		$primera = (string) $GLOBALS['__gw_get_var_sql'][0];

		$this->assertStringNotContainsString( 'FOR UPDATE', $primera );
		$this->assertStringNotContainsString( 'LOCK IN SHARE MODE', $primera );
	}

	/**
	 * Y el bloqueo va contra la fila concreta del pago, no contra el meta.
	 */
	public function test_bloquea_solo_la_fila_del_pago(): void {
		$GLOBALS['__gw_get_var'] = array( 4321, 4321 );

		$id = CPT_Pago::find_by_order_locked( 'ORDEN-1' );

		$this->assertSame( 4321, $id );
		$this->assertCount( 2, $GLOBALS['__gw_get_var_sql'] );

		$segunda = (string) $GLOBALS['__gw_get_var_sql'][1];

		$this->assertStringContainsString( 'FOR UPDATE', $segunda );
		$this->assertStringContainsString( 'ID = ', $segunda );
		$this->assertStringNotContainsString( 'postmeta', $segunda, 'el meta no se bloquea' );
	}

	/**
	 * Si el pago desaparece entre las dos consultas, no se devuelve un id que no se ha bloqueado.
	 */
	public function test_si_desaparece_entre_las_dos_no_devuelve_nada(): void {
		$GLOBALS['__gw_get_var'] = array( 4321, null );

		$this->assertNull( CPT_Pago::find_by_order_locked( 'ORDEN-1' ) );
	}
}
