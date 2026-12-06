<?php
/**
 * El número de recibo sale de un contador que serializa de verdad.
 *
 * Auditoría 2026-12 (gateway#59): el contador vivía en una opción y el `GET_LOCK` se
 * soltaba antes del COMMIT de la transacción del pago, así que dos recibos podían leer el
 * mismo valor. Ahora la fila (series, año) con clave primaria es la fuente de verdad.
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Receipt_Generator;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Receipt_Generator.php';

class ReciboSequenciaTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_sql']     = array();
		$GLOBALS['__gw_get_var'] = null;
	}

	public function test_el_numero_sale_del_contador_atomico(): void {
		$GLOBALS['__gw_get_var'] = 7;

		$seq = Receipt_Generator::next_sequence( 'recibo', 2026 );

		$this->assertSame( 7, $seq );
		$sql = implode( "\n", $GLOBALS['__gw_sql'] );
		$this->assertStringContainsString( 'convoca_receipt_seq', $sql );
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $sql );
		$this->assertStringContainsString( 'LAST_INSERT_ID', $sql );
		$this->assertStringNotContainsString( 'GET_LOCK', $sql, 'el cerrojo suelto antes del COMMIT era el fallo' );
	}

	public function test_dos_reservas_seguidas_dan_numeros_distintos(): void {
		$GLOBALS['__gw_get_var'] = 7;
		$a = Receipt_Generator::next_sequence( 'recibo', 2026 );

		$GLOBALS['__gw_get_var'] = 8;
		$b = Receipt_Generator::next_sequence( 'recibo', 2026 );

		$this->assertNotSame( $a, $b );
	}
}
