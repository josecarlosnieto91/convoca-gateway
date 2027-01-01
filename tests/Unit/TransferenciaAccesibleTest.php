<?php
/**
 * La pantalla de transferencia habla del pago, no de una inscripción; lo de copiar se puede con
 * teclado y el fichero del justificante tiene etiqueta (#110).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Payment_Forms;
use PHPUnit\Framework\TestCase;

final class TransferenciaAccesibleTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__gw_options'] = array(
			'convoca_gateway_settings' => array(
				'iban'        => 'ES91 2100 0418 4502 0005 1332',
				'beneficiary' => 'Asociación de prueba',
			),
		);
		$GLOBALS['__gw_meta']    = array( 500 => array( '_convoca_order_id' => 'PED-500', '_convoca_amount_cents' => 1250 ) );
		$GLOBALS['__gw_posts']   = array();
		$_GET                    = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__gw_options'], $GLOBALS['__gw_meta'] );
	}

	private function html(): string {
		return ( new Payment_Forms() )->transferencia(
			500,
			array(
				'order_id'     => 'PED-500',
				'amount_cents' => 1250,
			)
		);
	}

	public function test_habla_del_pago_y_no_de_una_inscripcion(): void {
		$html = $this->html();

		$this->assertStringContainsString( 'Este pago quedará como', $html );
		$this->assertStringNotContainsString( 'Tu inscripción quedará', $html );
	}

	public function test_copiar_iban_y_concepto_son_botones_con_nombre(): void {
		$html = $this->html();

		$this->assertStringContainsString( '<button type="button" class="conv-copy-btn" data-copy-target="conv-iban" aria-label="Copiar IBAN">', $html );
		$this->assertStringContainsString( '<button type="button" class="conv-copy-btn" data-copy-target="conv-concept" aria-label="Copiar concepto">', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html, 'el resultado del copiado se anuncia' );
		$this->assertStringContainsString( "addEventListener('click'", $html );
	}

	public function test_el_selector_de_fichero_tiene_etiqueta(): void {
		$html = $this->html();

		$this->assertStringContainsString( '<label for="convoca_proof_file">', $html );
		$this->assertStringContainsString( 'id="convoca_proof_file"', $html );
	}
}
