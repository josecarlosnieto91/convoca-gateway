<?php

/**
 * Los ayudantes del exportador de pagos: de dónde salió el pago y a quién hay que escribirle.
 *
 * `CSV_Exporter::export()` no se puede ejercitar aquí: termina en `exit` y vuelca por el flujo del
 * núcleo. Lo que sí se prueba es la parte que decide el contenido —qué origen se lee y qué correo
 * se busca—, que es donde un fallo sale en el CSV como una columna vacía.
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\CSV_Exporter;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/includes/CSV_Exporter.php';

class CsvExporterTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__gw_meta'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__gw_meta']);
    }

    public function test_el_origen_de_una_inscripcion_se_traduce(): void
    {
        $this->assertSame('Inscripción', CSV_Exporter::format_origin('enroll'));
    }

    public function test_el_origen_de_un_socio_se_traduce(): void
    {
        $this->assertSame('Socio/a', CSV_Exporter::format_origin('members'));
    }

    public function test_un_origen_desconocido_se_deja_como_esta(): void
    {
        $this->assertSame('origen-desconocido', CSV_Exporter::format_origin('origen-desconocido'), 'mejor el código que una celda vacía');
    }

    public function test_una_fila_trae_devolucion_recibo_nif_y_correo_del_pagador(): void {
        $GLOBALS['__gw_meta'][900] = [
            '_convoca_order_id' => 'PED-900',
            '_convoca_amount_cents' => 5000,
            '_convoca_method' => 'tarjeta',
            '_convoca_status' => 'partially_refunded',
            '_convoca_origin' => 'link_payment',
            '_convoca_created_at' => '2026-05-01 10:00:00',
            '_convoca_paid_at' => '2026-05-01 10:05:00',
            '_convoca_payer_email' => 'pagador@example.test',
            '_convoca_refunded_cents' => 1500,
            '_convoca_receipt_number' => '2026-009',
            '_convoca_payer_nif' => '12345678Z',
        ];
        $fila = iterator_to_array( CSV_Exporter::filas( [ new \WP_Post( 900 ) ] ) )[0];
        $this->assertSame('pagador@example.test', $fila[6]);
        $this->assertSame('15,00', $fila[9]);
        $this->assertSame('2026-009', $fila[10]);
        $this->assertSame('12345678Z', $fila[11]);
    }

    public function test_el_export_recorre_mas_de_un_lote(): void {
        $GLOBALS['__gw_query_pages'] = [
            1 => array_fill( 0, 5000, new \WP_Post( 1 ) ),
            2 => [ new \WP_Post( 2 ) ],
        ];
        $GLOBALS['__gw_meta'][1] = [ '_convoca_order_id' => 'A', '_convoca_amount_cents' => 100, '_convoca_method' => 'tarjeta', '_convoca_status' => 'paid', '_convoca_origin' => 'members', '_convoca_created_at' => '2026-01-01', '_convoca_paid_at' => '' ];
        $GLOBALS['__gw_meta'][2] = $GLOBALS['__gw_meta'][1];
        $filas = iterator_to_array( CSV_Exporter::filas_todas( [ 'post_type' => 'pago' ] ) );
        $this->assertCount( 5001, $filas, 'No se queda en el primer lote' );
        unset( $GLOBALS['__gw_query_pages'] );
    }

    public function test_sin_id_de_origen_no_hay_correo(): void
    {
        $this->assertSame('—', CSV_Exporter::get_user_email('enroll', 0));
    }

    public function test_de_una_inscripcion_se_saca_el_correo_guardado(): void
    {
        $GLOBALS['__gw_meta'][55] = ['_convoca_email' => 'socia@example.com'];

        $this->assertSame('socia@example.com', CSV_Exporter::get_user_email('enroll', 55));
    }

    public function test_de_un_socio_se_saca_el_mismo_correo(): void
    {
        $GLOBALS['__gw_meta'][77] = ['_convoca_email' => 'socio@example.com'];

        $this->assertSame('socio@example.com', CSV_Exporter::get_user_email('members', 77));
    }

    public function test_un_origen_sin_correo_conocido_devuelve_guion(): void
    {
        $GLOBALS['__gw_meta'][99] = ['_convoca_email' => 'alguien@example.com'];

        $this->assertSame('—', CSV_Exporter::get_user_email('link_payment', 99), 'no se inventa un correo de un origen que no lo guarda');
    }
}
