<?php
/**
 * El barrido de recordatorios no se atasca con las plantillas.
 *
 * Las plantillas `link_payment` y los pagos sin correo viven en `pending` para siempre. `is_stuck()` los
 * descartaba, pero nunca se marcaban: ocupaban los cincuenta huecos de cada pasada de quince minutos y
 * reescribían `_convoca_reminder_error` cincuenta veces cada vez, así que no salía ni un aviso
 * (gateway#67).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Email_Notifications;
use PHPUnit\Framework\TestCase;

final class BarridoRecordatoriosTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_hijos']   = array();
		$GLOBALS['__gw_options'] = array();
	}

	/**
	 * Limpieza.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_hijos']   = array();
		$GLOBALS['__gw_options'] = array();

		parent::tearDown();
	}

	/**
	 * Aplana el meta_query para poder buscar claves sin depender de la forma exacta.
	 *
	 * @param array<mixed> $query Meta query.
	 * @return array<int, array<string, mixed>>
	 */
	private function aplanar( array $query ): array {
		$salida = array();

		foreach ( $query as $clave => $valor ) {
			if ( 'relation' === $clave ) {
				continue;
			}

			if ( is_array( $valor ) && array_key_exists( 'key', $valor ) ) {
				$salida[] = $valor;
				continue;
			}

			if ( is_array( $valor ) ) {
				$salida = array_merge( $salida, $this->aplanar( $valor ) );
			}
		}

		return $salida;
	}

	/**
	 * El barrido excluye las plantillas de enlace.
	 */
	public function test_la_consulta_excluye_las_plantillas(): void {
		$args = Email_Notifications::args_pendientes( 1000 );
		$cond = $this->aplanar( (array) $args['meta_query'] );

		$origen = null;
		foreach ( $cond as $c ) {
			if ( '_convoca_origin' === ( $c['key'] ?? '' ) ) {
				$origen = $c;
			}
		}

		$this->assertNotNull( $origen, 'la consulta tiene que hablar del origen' );
		$this->assertSame( 'link_payment', $origen['value'] );
		$this->assertSame( '!=', $origen['compare'], 'las plantillas no son pagos a medias' );
	}

	/**
	 * Y los descartes definitivos, para que no vuelvan a ocupar sitio.
	 */
	public function test_la_consulta_excluye_los_descartes_definitivos(): void {
		$args = Email_Notifications::args_pendientes( 1000 );
		$cond = $this->aplanar( (array) $args['meta_query'] );

		$saltados = null;
		foreach ( $cond as $c ) {
			if ( '_convoca_reminder_skipped' === ( $c['key'] ?? '' ) ) {
				$saltados = $c;
			}
		}

		$this->assertNotNull( $saltados );
		$this->assertSame( 'NOT EXISTS', $saltados['compare'] );
	}

	/**
	 * Y exige que haya un correo al que escribir.
	 */
	public function test_la_consulta_exige_correo(): void {
		$args = Email_Notifications::args_pendientes( 1000 );
		$cond = $this->aplanar( (array) $args['meta_query'] );

		$claves = array_map( static fn( $c ) => $c['key'] ?? '', $cond );

		$this->assertContains( '_convoca_payer_email', $claves );
		$this->assertContains( '_convoca_recipient_email', $claves );
	}

	/**
	 * Un pago sin correo se marca como descartado, no como error: si no, vuelve en cada pasada.
	 */
	public function test_sin_correo_se_marca_descartado_y_no_como_error(): void {
		$GLOBALS['__gw_meta'][ 1501 ] = array(
			'_convoca_status'      => 'pending',
			'_convoca_payer_email' => '',
			'_convoca_created_ts'  => 1000,
		);
		$GLOBALS['__gw_hijos'] = array( 1501 );

		Email_Notifications::maybe_send_pending_reminders( 999999 );

		$this->assertSame( 'sin_email', (string) get_post_meta( 1501, '_convoca_reminder_skipped', true ) );
		$this->assertSame(
			'',
			(string) get_post_meta( 1501, '_convoca_reminder_error', true ),
			'no es un fallo transitorio: no hay nada que reintentar'
		);
	}

	/**
	 * Un fallo de envío sí es transitorio: se apunta el motivo y **no** se descarta.
	 */
	public function test_un_fallo_de_envio_no_se_descarta(): void {
		$GLOBALS['__gw_meta'][ 1502 ] = array(
			'_convoca_status'          => 'pending',
			'_convoca_payer_email'     => 'socia@example.com',
			'_convoca_recipient_email' => 'socia@example.com',
			'_convoca_created_ts'      => 1000,
			'_convoca_amount_cents'    => 1000,
			'_convoca_origin'          => 'members_cuota',
		);
		$GLOBALS['__gw_hijos']       = array( 1502 );
		$GLOBALS['__gw_mail_result'] = false;

		Email_Notifications::maybe_send_pending_reminders( 999999 );

		$this->assertSame( '', (string) get_post_meta( 1502, '_convoca_reminder_skipped', true ), 'un fallo de envío se reintenta' );

		unset( $GLOBALS['__gw_mail_result'] );
	}
}
