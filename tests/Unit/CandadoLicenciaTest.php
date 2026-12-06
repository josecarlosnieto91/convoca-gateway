<?php
/**
 * La licencia se comprueba en un solo sitio: por donde pasan todos los cobros.
 *
 * `registrar_uso()` solo se llamaba al pintar el formulario manual, y solo ese formulario miraba
 * `puede_cobrar()`. El generador de enlaces, `Pago_Cobros` de los plugins de negocio y los donativos
 * cobraban sin licencia, así que la prueba de 14 días no empezaba ni caducaba nunca. Y al revés: un
 * rastreador que abriera `/pago/` gastaba la prueba sin que nadie hubiera cobrado (gateway#66).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\CPT_Pago;
use Convoca\Gateway\License_Gate;
use Convoca\Gateway\Payment_Handler;
use PHPUnit\Framework\TestCase;

final class CandadoLicenciaTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_filtros'] = array();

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
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_filtros'] = array();

		parent::tearDown();
	}

	/**
	 * Deja la prueba de 14 días agotada.
	 *
	 * @return void
	 */
	private function prueba_agotada(): void {
		License_Manager_Doble::$pro = false;

		$GLOBALS['__gw_options'] = array(
			License_Gate::OPTION_TRIAL_START => time() - ( 40 * DAY_IN_SECONDS ),
			License_Gate::OPTION_FINGERPRINT => License_Gate::huella(),
		);
	}

	/**
	 * Datos mínimos de un cobro.
	 *
	 * @return array<string, mixed>
	 */
	private function datos(): array {
		return array(
			'amount_cents' => 1500,
			'origin'       => 'enlace',
			'origin_id'    => 0,
			'method'       => 'tarjeta',
			'product_desc' => 'Cuota',
		);
	}

	/**
	 * Sin licencia y con la prueba gastada, no se puede crear un cobro.
	 */
	public function test_sin_licencia_y_sin_prueba_no_se_cobra(): void {
		$this->prueba_agotada();

		$resultado = CPT_Pago::create( $this->datos() );

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'sin_licencia', $resultado->get_error_code() );
	}

	/**
	 * Y tampoco por la puerta del generador de enlaces y los donativos.
	 */
	public function test_sin_licencia_tampoco_se_crean_enlaces(): void {
		$this->prueba_agotada();

		$resultado = CPT_Pago::create_link_payment(
			array(
				'amount'   => 10.0,
				'concepto' => 'Cuota',
				'method'   => 'tarjeta',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'sin_licencia', $resultado->get_error_code() );
	}

	/**
	 * Borrar la fecha pero dejar la huella no reinicia la prueba.
	 */
	public function test_borrar_la_fecha_no_reinicia_la_prueba(): void {
		License_Manager_Doble::$pro = false;

		$GLOBALS['__gw_options'] = array(
			License_Gate::OPTION_FINGERPRINT => License_Gate::huella(),
		);

		$this->assertFalse( License_Gate::puede_cobrar() );
		$this->assertInstanceOf( \WP_Error::class, CPT_Pago::create( $this->datos() ) );
	}

	/**
	 * Con licencia, se cobra.
	 */
	public function test_con_licencia_se_cobra(): void {
		$resultado = CPT_Pago::create( $this->datos() );

		$this->assertIsInt( $resultado );
	}

	/**
	 * El filtro permite cerrar el cobro aunque haya licencia (y abrirlo aunque no la haya).
	 */
	public function test_el_filtro_manda_sobre_el_candado(): void {
		add_filter( 'convoca_gateway_puede_cobrar', static fn() => false );

		$this->assertInstanceOf( \WP_Error::class, CPT_Pago::create( $this->datos() ) );

		$GLOBALS['__gw_filtros'] = array();
		$this->prueba_agotada();

		add_filter( 'convoca_gateway_puede_cobrar', static fn() => true );

		$this->assertIsInt( CPT_Pago::create( $this->datos() ), 'el filtro también puede desbloquear' );
	}

	/**
	 * El primer cobro arranca la prueba.
	 */
	public function test_el_primer_cobro_arranca_la_prueba(): void {
		License_Manager_Doble::$pro = false;

		$this->assertArrayNotHasKey( License_Gate::OPTION_TRIAL_START, $GLOBALS['__gw_options'] );

		CPT_Pago::create( $this->datos() );

		$this->assertArrayHasKey( License_Gate::OPTION_TRIAL_START, $GLOBALS['__gw_options'] );
	}

	/**
	 * Y abrir el formulario de pago, no.
	 */
	public function test_abrir_el_formulario_no_arranca_la_prueba(): void {
		License_Manager_Doble::$pro = false;

		$metodo = new \ReflectionMethod( Payment_Handler::class, 'render_manual_form' );

		$metodo->invoke( new Payment_Handler() );

		$this->assertArrayNotHasKey(
			License_Gate::OPTION_TRIAL_START,
			$GLOBALS['__gw_options'],
			'abrir una página no es cobrar: un rastreador gastaba la prueba'
		);
	}
}
