<?php
/**
 * El formulario de edición solo toca plantillas de enlace sin cobrar.
 *
 * Sin la comprobación, un gestor podía cambiar el importe de un pago ya cobrado —y con él los
 * informes y la devolución pendiente— o de uno pendiente ya enviado a Redsys, que después se rechaza
 * por `amount_mismatch` y se queda colgado (gateway#70).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Admin_Links;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EdicionSoloPlantillasTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_caps']    = array( 'convoca_view_payments' => true );
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_options'] = array();

		License_Manager_Doble::$pro = true;

		if ( ! defined( 'CONVOCA_GATEWAY_SECRET_KEY' ) ) {
			define( 'CONVOCA_GATEWAY_SECRET_KEY', base64_encode( str_repeat( 'A', 24 ) ) );
		}
	}

	/**
	 * Limpieza.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		License_Manager_Doble::$pro = true;

		// Se dejan vacíos, no desajustados: otras pruebas de la suite dan por hecho que existen.
		$GLOBALS['__gw_caps']    = array();
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_options'] = array();

		$_POST = array();

		parent::tearDown();
	}

	/**
	 * Pago en el almacén con origen y estado.
	 *
	 * @param int    $id     Identificador.
	 * @param string $origen Origen.
	 * @param string $estado Estado.
	 * @return int
	 */
	private function pago( int $id, string $origen, string $estado ): int {
		$GLOBALS['__gw_posts'][ $id ] = 'pago';

		$GLOBALS['__gw_meta'][ $id ] = array(
			'_convoca_origin'       => $origen,
			'_convoca_status'       => $estado,
			'_convoca_order_id'     => 'PED-' . $id,
			'_convoca_product_desc' => 'concepto original',
			'_convoca_amount_cents' => 1000,
		);

		return $id;
	}

	/**
	 * Lanza el guardado con los campos del formulario.
	 *
	 * @param int $id Pago.
	 * @return string|null Mensaje si murió, null si guardó.
	 */
	private function guardar( int $id ): ?string {
		$_POST = array(
			'id'       => (string) $id,
			'concepto' => 'concepto cambiado',
			'importe'  => '25,00',
		);

		try {
			( new Admin_Links() )->handle_save();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}

		return null;
	}

	/**
	 * Consulta el guardia privado.
	 *
	 * @param int $id Pago.
	 * @return bool
	 */
	private function puede_editar( int $id ): bool {
		$metodo = new \ReflectionMethod( Admin_Links::class, 'es_plantilla_editable' );

		return (bool) $metodo->invoke( new Admin_Links(), $id );
	}

	/**
	 * Importe guardado.
	 *
	 * @param int $id Pago.
	 * @return int
	 */
	private function importe( int $id ): int {
		return (int) ( $GLOBALS['__gw_meta'][ $id ]['_convoca_amount_cents'] ?? 0 );
	}

	/**
	 * Una plantilla de enlace sin cobrar sí pasa el guardia.
	 *
	 * Se comprueba sobre `es_plantilla_editable()` y no sobre `handle_save()` completo: el manejador
	 * termina con `exit` tras redirigir, y eso mataría el proceso de PHPUnit. El camino completo está
	 * verificado en el sitio con el código desplegado (ver el issue).
	 */
	public function test_una_plantilla_sin_cobrar_si_pasa_el_guardia(): void {
		$id = $this->pago( 1201, 'link_payment', 'pending' );

		$this->assertTrue( $this->puede_editar( $id ) );
	}

	/**
	 * Un pago ya cobrado no.
	 */
	public function test_un_pago_cobrado_no_se_edita(): void {
		$id = $this->pago( 1202, 'link_payment', 'paid' );

		$mensaje = $this->guardar( $id );

		$this->assertNotNull( $mensaje );
		$this->assertSame( 1000, $this->importe( $id ), 'el importe de un cobro no se toca' );
	}

	/**
	 * Uno devuelto tampoco.
	 */
	public function test_un_pago_devuelto_no_se_edita(): void {
		$id = $this->pago( 1203, 'link_payment', 'refunded' );

		$this->assertNotNull( $this->guardar( $id ) );
		$this->assertSame( 1000, $this->importe( $id ) );
	}

	/**
	 * Y menos aún el pago de una cuota de socio o de una inscripción: este formulario no es suyo.
	 */
	public function test_el_pago_de_una_cuota_no_se_edita(): void {
		$id = $this->pago( 1204, 'members_cuota', 'pending' );

		$mensaje = $this->guardar( $id );

		$this->assertNotNull( $mensaje );
		$this->assertSame( 1000, $this->importe( $id ) );
	}
}
