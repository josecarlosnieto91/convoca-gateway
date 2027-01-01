<?php
/**
 * Integración con WordPress de verdad (#96).
 *
 * Lo que corre aquí no se puede demostrar con dobles: el CPT `pago` registrado, el cron programado
 * en la activación, la ruta REST `/convoca-gateway/v1/notify` contestando y una notificación
 * firmada marcando el pago como `paid`. Sin `CONVOCA_WP_ROOT` con `wp-load.php`, cada caso se
 * salta con motivo (el job `integracion` del CI lo detecta y falla).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Redsys_Client;
use PHPUnit\Framework\TestCase;

final class WordPressRealIntegrationTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Redsys_Client::clear_cache();
	}

	/**
	 * Exige WordPress real: `dbDelta` solo existe cuando se ha cargado wp-admin/includes/upgrade.php.
	 */
	private function exigir_wordpress(): void {
		if ( ! function_exists( 'dbDelta' ) || ! function_exists( 'wp_insert_post' ) || ! function_exists( 'rest_do_request' ) ) {
			$this->markTestSkipped( 'WordPress not loaded: hace falta CONVOCA_WP_ROOT con wp-load.php (#96)' );
		}
	}

	/**
	 * El plugin activo registra su CPT, su opción de versión y sus dos cron.
	 */
	public function test_el_plugin_activo_registra_cpt_version_y_cron(): void {
		$this->exigir_wordpress();

		$this->assertTrue( post_type_exists( 'pago' ), 'el CPT pago lo registra el plugin al arrancar' );
		$this->assertNotFalse( get_option( 'convoca_gateway_db_version' ), 'la activación marca la versión de la base' );
		$this->assertNotFalse( wp_next_scheduled( 'convoca_gateway_expiry_notice' ), 'el aviso de caducidad queda programado' );
		$this->assertNotFalse( wp_next_scheduled( 'convoca_gateway_pending_reminder' ), 'el recordatorio de pagos a medias también' );
	}

	/**
	 * La ruta REST de notificación existe y rechaza una firma que no es de Redsys.
	 */
	public function test_la_ruta_rest_existe_y_rechaza_firma_invalida(): void {
		$this->exigir_wordpress();
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

		$rutas = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/convoca-gateway/v1/notify', $rutas );

		$peticion = new \WP_REST_Request( 'POST', '/convoca-gateway/v1/notify' );
		$peticion->set_body_params(
			array(
				'Ds_SignatureVersion'   => 'HMAC_SHA256_V1',
				'Ds_MerchantParameters' => base64_encode( (string) wp_json_encode( array( 'Ds_Order' => 'INTINVALIDA1' ) ) ),
				'Ds_Signature'          => base64_encode( str_repeat( 'x', 32 ) ),
			)
		);

		$respuesta = rest_do_request( $peticion );

		$this->assertSame( 400, $respuesta->get_status(), 'una firma que no es de Redsys no puede pasar' );
	}

	/**
	 * Una notificación firmada con la clave del comercio deja el pago en `paid`.
	 */
	public function test_una_notificacion_firmada_marca_el_pago_pagado(): void {
		$this->exigir_wordpress();
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

		if ( ! defined( 'CONVOCA_GATEWAY_MERCHANT_CODE' ) ) {
			define( 'CONVOCA_GATEWAY_MERCHANT_CODE', '999008881' );
		}
		if ( ! defined( 'CONVOCA_GATEWAY_SECRET_KEY' ) ) {
			define( 'CONVOCA_GATEWAY_SECRET_KEY', Redsys_Client::CLAVE_PRUEBAS );
		}

		// Sin servidor de correo en el CI: se corta el envío real y se prueba el cobro.
		add_filter( 'pre_wp_mail', '__return_false' );

		$order   = 'IN' . substr( (string) time(), -6 ) . wp_rand( 100, 999 );
		$pago_id = wp_insert_post(
			array(
				'post_type'   => 'pago',
				'post_status' => 'publish',
				'post_title'  => 'Pago integración ' . $order,
			)
		);
		$this->assertIsInt( $pago_id );
		update_post_meta( $pago_id, '_convoca_order_id', $order );
		update_post_meta( $pago_id, '_convoca_amount_cents', 2500 );
		update_post_meta( $pago_id, '_convoca_status', 'pending' );
		update_post_meta( $pago_id, '_convoca_origin', 'manual' );

		$parametros = array(
			'Ds_Order'                  => $order,
			'Ds_Amount'                 => '2500',
			'Ds_Currency'               => Redsys_Client::CURRENCY_EUR,
			'Ds_MerchantCode'           => '999008881',
			'Ds_Terminal'               => '001',
			'Ds_Response'               => '0000',
			'Ds_AuthorisationCode'      => '123456',
		);
		$mp         = base64_encode( (string) wp_json_encode( $parametros ) );

		$peticion = new \WP_REST_Request( 'POST', '/convoca-gateway/v1/notify' );
		$peticion->set_body_params(
			array(
				'Ds_SignatureVersion'   => 'HMAC_SHA256_V1',
				'Ds_MerchantParameters' => $mp,
				'Ds_Signature'          => Redsys_Client::sign( $mp, $order ),
			)
		);

		$respuesta = rest_do_request( $peticion );

		$this->assertSame( 200, $respuesta->get_status(), 'la notificación firmada se acepta' );
		$this->assertSame( 'paid', get_post_meta( $pago_id, '_convoca_status', true ), 'el pago queda cobrado' );

		remove_filter( 'pre_wp_mail', '__return_false' );
		wp_delete_post( $pago_id, true );
	}
}
