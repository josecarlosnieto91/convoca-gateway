<?php
/**
 * El email del pagador no se cambia por GET.
 *
 * El campo «Email de notificación» se leía de `$_GET` y se guardaba sin nonce ni comprobación: quien
 * tuviera el enlace de pago podía redirigir el recibo de otra persona —con su nombre, NIF y
 * dirección— a su propio correo antes de que pagara (gateway#74).
 *
 * Ahora solo se acepta por POST con nonce, y nunca se pisa un email que ya consta.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Payment_Handler;
use PHPUnit\Framework\TestCase;

final class EmailPagadorTest extends TestCase {

	/**
	 * Pago de prueba en el almacén.
	 *
	 * @param int   $id    Identificador.
	 * @param array $extra Meta adicional.
	 * @return int
	 */
	private function pago( int $id, array $extra = array() ): int {
		$GLOBALS['__gw_meta'][ $id ] = array_merge(
			array(
				'_convoca_status'          => 'pending',
				'_convoca_origin'          => 'enlace',
				'_convoca_link_key'        => 'token-de-prueba',
				'_convoca_expires_at'      => 0,
				'_convoca_amount_cents'    => 2500,
				'_convoca_product_desc'    => 'Cuota anual',
				'_convoca_recipient_email' => 'socia@example.com',
			),
			$extra
		);

		return $id;
	}

	/**
	 * Prepara la petición y llama a la página de pago.
	 *
	 * @param int   $id      Pago.
	 * @param array $get     Query.
	 * @param array $post    Cuerpo.
	 * @param array $nonces  Nonces válidos.
	 * @return string HTML.
	 */
	private function render( int $id, array $get = array(), array $post = array(), array $nonces = array() ): string {
		$_GET  = array_merge( array( 'convoca_gateway_pago' => (string) $id, 'convoca_gateway_key' => 'token-de-prueba' ), $get );
		$_POST = $post;

		$GLOBALS['__gw_nonces'] = $nonces;

		$handler = new Payment_Handler();

		return (string) $handler->render_payment_page( array() );
	}

	/**
	 * Email guardado en el pago.
	 *
	 * @param int $id Pago.
	 * @return string
	 */
	private function email( int $id ): string {
		return (string) ( $GLOBALS['__gw_meta'][ $id ]['_convoca_payer_email'] ?? '' );
	}

	/**
	 * Por GET no se guarda nada.
	 */
	public function test_por_get_no_se_cambia_el_email(): void {
		$id = $this->pago( 801 );

		$this->render( $id, array( 'convoca_gateway_email' => 'atacante@example.org' ) );

		$this->assertSame( '', $this->email( $id ), 'una visita no puede cambiar a dónde va el recibo' );
	}

	/**
	 * Por POST sin nonce tampoco.
	 */
	public function test_por_post_sin_nonce_no_se_cambia(): void {
		$id = $this->pago( 802 );

		$this->render( $id, array(), array( 'convoca_gateway_email' => 'atacante@example.org' ) );

		$this->assertSame( '', $this->email( $id ) );
	}

	/**
	 * Con un nonce que no vale, tampoco.
	 */
	public function test_con_nonce_invalido_no_se_cambia(): void {
		$id = $this->pago( 803 );

		$this->render(
			$id,
			array(),
			array(
				'convoca_gateway_email' => 'atacante@example.org',
				'convoca_pay_nonce'     => 'nonce-que-no-vale',
			),
			array( 'nonce-bueno' )
		);

		$this->assertSame( '', $this->email( $id ) );
	}

	/**
	 * Con nonce válido y sin email previo, se guarda.
	 */
	public function test_con_nonce_valido_se_guarda(): void {
		$id = $this->pago( 804 );

		$this->render(
			$id,
			array(),
			array(
				'convoca_gateway_email' => 'pagadora@example.com',
				'convoca_pay_nonce'     => 'nonce-bueno',
			),
			array( 'nonce-bueno' )
		);

		$this->assertSame( 'pagadora@example.com', $this->email( $id ) );
	}

	/**
	 * Y nunca pisa un email que ya consta: es el dato de la persona que paga.
	 */
	public function test_no_se_pisa_un_email_existente(): void {
		$id = $this->pago( 805, array( '_convoca_payer_email' => 'socia@example.com' ) );

		$this->render(
			$id,
			array(),
			array(
				'convoca_gateway_email' => 'otro@example.org',
				'convoca_pay_nonce'     => 'nonce-bueno',
			),
			array( 'nonce-bueno' )
		);

		$this->assertSame( 'socia@example.com', $this->email( $id ), 'el recibo va a quien ya consta' );
	}

	/**
	 * El formulario lleva el campo del nonce, o no habría forma legítima de mandarlo.
	 */
	public function test_el_formulario_lleva_su_nonce(): void {
		$id = $this->pago( 806 );

		$html = $this->render( $id );

		$this->assertStringContainsString( 'name="convoca_pay_nonce"', $html );
	}
}
