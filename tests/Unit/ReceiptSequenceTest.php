<?php
/**
 * La secuencia anual de recibos se reserva de forma atómica (gateway#19).
 */

namespace Convoca\Gateway\Tests {
	use PHPUnit\Framework\TestCase;

	class ReceiptSequenceTest extends TestCase {

		protected function setUp(): void {
			$path = dirname( __DIR__, 2 ) . '/includes/Receipt_Generator.php';
			require_once $path;
			$GLOBALS['__gw_options'] = array();
			$GLOBALS['__gw_sql']     = array();
		}

		public function test_reserva_en_la_fila_de_opciones_y_devuelve_la_secuencia(): void {
			$GLOBALS['__gw_get_var'] = 1;
			$this->assertSame( 1, \Convoca\Gateway\Receipt_Generator::next_sequence( 'recibo', 2026 ) );
			$sql = implode( "\n", $GLOBALS['__gw_sql'] );
			$this->assertStringContainsString( 'LAST_INSERT_ID(option_value + 1)', $sql );
			$this->assertStringContainsString( 'VALUES (%s, LAST_INSERT_ID(1)', $sql );
			$this->assertArrayNotHasKey( 'convoca_gateway_receipt_seq_recibo_2026', $GLOBALS['__gw_options'], 'No se reserva con leer-modificar-escribir' );

			$GLOBALS['__gw_get_var'] = 2;
			$this->assertSame( 2, \Convoca\Gateway\Receipt_Generator::next_sequence( 'recibo', 2026 ) );
		}

		public function test_un_pago_repetido_conserva_su_numero(): void {
			$GLOBALS['__gw_meta'][902]['_convoca_receipt_number'] = '2026-007';
			$this->assertSame( '2026-007', \Convoca\Gateway\Receipt_Generator::assign_number( 902 ) );
			$this->assertSame( array(), $GLOBALS['__gw_sql'], 'No reserva otra secuencia para el mismo pago' );
		}
	}
}
