<?php

/**
 * Los dos exportadores del historial de pagos: el CSV y el PDF.
 *
 * `export()` de los dos termina en `exit` y no se puede recorrer en una prueba. Lo que sí se
 * recorría mal era lo de dentro: hasta ahora había **0 de 90** statements cubiertos en el PDF y
 * 12 de 57 en el CSV, con pruebas que solo miraban dos ayudantes. La decisión que importa —qué
 * columnas salen, cómo se formatea el importe, qué pasa con un historial vacío— se ha sacado a
 * `PDF_Exporter::build_document()` y `CSV_Exporter::filas()`, que sí se pueden ejercitar.
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\CSV_Exporter;
use Convoca\Gateway\PDF_Exporter;
use PHPUnit\Framework\TestCase;

class ExportadoresTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__gw_meta'] = [];
        $GLOBALS['__gw_caps'] = ['convoca_view_payments' => true];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__gw_meta'], $GLOBALS['__gw_caps']);
    }

    /**
     * Un pago con sus metadatos, sin prefijo en las claves.
     *
     * @param int                  $id   Identificador.
     * @param array<string, mixed> $meta Metadatos.
     */
    private function pago(int $id, array $meta): \WP_Post
    {
        foreach ($meta as $clave => $valor) {
            $GLOBALS['__gw_meta'][$id]['_convoca_' . $clave] = $valor;
        }

        return new \WP_Post($id);
    }

    // ── el CSV: lo que va en cada columna ──────────────────────────────────────────────

    public function test_una_fila_del_csv_lleva_el_importe_en_coma_decimal(): void
    {
        $post = $this->pago(10, [
            'order_id' => 'PED-10',
            'amount_cents' => 12345,
            'method' => 'tarjeta',
            'status' => 'paid',
            'origin' => 'enroll',
            'origin_id' => 0,
            'created_at' => '2026-01-01 10:00:00',
            'paid_at' => '2026-01-01 10:05:00',
        ]);

        $filas = iterator_to_array(CSV_Exporter::filas([$post]));

        $this->assertCount(1, $filas);
        $this->assertSame(10, $filas[0][0]);
        $this->assertSame('PED-10', $filas[0][1]);
        $this->assertSame('123,45', $filas[0][2], 'una hoja de cálculo española espera coma decimal');
        $this->assertSame('Tarjeta', $filas[0][3], 'el método va con mayúscula, como en el listado');
        $this->assertSame('Pagado', $filas[0][4]);
        $this->assertSame('Inscripción', $filas[0][5]);
        $this->assertSame('2026-01-01 10:00:00', $filas[0][7]);
        $this->assertSame('2026-01-01 10:05:00', $filas[0][8]);
    }

    public function test_un_pago_sin_fecha_de_cobro_sale_con_guion(): void
    {
        $post = $this->pago(11, [
            'order_id' => 'PED-11',
            'amount_cents' => 500,
            'method' => 'bizum',
            'status' => 'pending',
            'origin' => 'members',
            'origin_id' => 0,
            'created_at' => '2026-01-02 09:00:00',
            'paid_at' => '',
        ]);

        $filas = iterator_to_array(CSV_Exporter::filas([$post]));

        $this->assertSame('—', $filas[0][8], 'un pendiente no puede inventarse una fecha de pago');
        $this->assertSame('Socio/a', $filas[0][5]);
    }

    public function test_un_estado_desconocido_no_vacía_la_columna(): void
    {
        $post = $this->pago(12, [
            'order_id' => 'PED-12',
            'amount_cents' => 100,
            'method' => 'tarjeta',
            'status' => 'estado-raro',
            'origin' => 'enroll',
            'origin_id' => 0,
            'created_at' => '2026-01-03 09:00:00',
            'paid_at' => '',
        ]);

        $filas = iterator_to_array(CSV_Exporter::filas([$post]));

        $this->assertSame('estado-raro', $filas[0][4], 'mejor el código que una celda vacía');
    }

    public function test_sin_pagos_no_salen_filas(): void
    {
        $this->assertSame([], iterator_to_array(CSV_Exporter::filas([])));
    }

    public function test_la_fila_lleva_el_correo_del_origen(): void
    {
        $post = $this->pago(13, [
            'order_id' => 'PED-13',
            'amount_cents' => 100,
            'method' => 'tarjeta',
            'status' => 'paid',
            'origin' => 'members',
            'origin_id' => 13,
            'created_at' => '2026-01-04 09:00:00',
            'paid_at' => '2026-01-04 09:01:00',
        ]);
        $GLOBALS['__gw_meta'][13]['_convoca_email'] = 'socia@example.com';

        $filas = iterator_to_array(CSV_Exporter::filas([$post]));

        $this->assertSame('socia@example.com', $filas[0][6]);
    }

    // ── la guarda de la exportación CSV ───────────────────────────────────────────────

    public function test_sin_permiso_no_se_exporta_el_csv(): void
    {
        $GLOBALS['__gw_caps'] = ['convoca_view_payments' => false];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No tienes permisos');

        CSV_Exporter::export([]);
    }

    // ── el PDF: el documento montado ──────────────────────────────────────────────────

    public function test_el_documento_del_pdf_lleva_la_cabecera_y_el_total(): void
    {
        $uno = $this->pago(20, [
            'order_id' => 'PED-20',
            'amount_cents' => 5000,
            'method' => 'tarjeta',
            'status' => 'paid',
            'origin' => 'enroll',
            'origin_id' => 20,
            'created_at' => '2026-01-05 10:00:00',
            'paid_at' => '2026-01-05 10:02:00',
        ]);
        $dos = $this->pago(21, [
            'order_id' => 'PED-21',
            'amount_cents' => 2500,
            'method' => 'bizum',
            'status' => 'pending',
            'origin' => 'members',
            'origin_id' => 21,
            'created_at' => '2026-01-06 10:00:00',
            'paid_at' => '',
        ]);
        $GLOBALS['__gw_meta'][20]['_convoca_email'] = 'una@example.com';
        $GLOBALS['__gw_meta'][21]['_convoca_email'] = 'otra@example.com';

        $html = PDF_Exporter::build_document([$uno, $dos]);

        $this->assertStringContainsString('Entidad de prueba', $html, 'el documento dice de qué entidad es');
        $this->assertStringContainsString('2 registros', $html, 'y cuántas filas lleva');
        // El total es lo **cobrado**, no la suma de todo lo que hay en la tabla (gateway#82).
        $this->assertStringContainsString('1 cobrados', $html);
        $this->assertStringContainsString('Cobrado: 50,00 €', $html, 'solo el pagado suma: el pendiente no ha entrado');
        $this->assertStringNotContainsString('75,00', $html, 'sumar lo pendiente sería inventar dinero');
        $this->assertStringContainsString('PED-20', $html);
        $this->assertStringContainsString('PED-21', $html);
        $this->assertStringContainsString('50,00', $html);
        $this->assertStringContainsString('Tarjeta', $html);
        $this->assertStringContainsString('Bizum', $html);
        $this->assertStringContainsString('una@example.com', $html);
        $this->assertStringContainsString('—', $html, 'el pendiente no tiene fecha de cobro');
        $this->assertStringNotContainsString('No hay pagos registrados', $html);
    }

    public function test_un_historial_vacio_lo_dice_en_el_pdf(): void
    {
        $html = PDF_Exporter::build_document([]);

        $this->assertStringContainsString('No hay pagos registrados', $html);
        $this->assertStringContainsString('0 registros', $html);
        $this->assertStringContainsString('Cobrado: 0,00 €', $html, 'un documento sin pagos no puede decir un total inventado');
    }

    /**
     * El PDF es para contabilidad: un pago demo se lista rotulado «Demo», pero no suma (#126).
     */
    public function test_el_pdf_no_suma_un_pago_demo_en_cobrado_ni_en_cobrados(): void
    {
        $demo = $this->pago(40, [
            'order_id' => 'PED-40',
            'amount_cents' => 3000,
            'method' => 'any',
            'status' => 'paid',
            'origin' => 'enroll',
            'origin_id' => 40,
            'created_at' => '2026-01-09 10:00:00',
            'paid_at' => '2026-01-09 10:01:00',
        ]);
        $GLOBALS['__gw_meta'][40]['_ceg_demo'] = '1';

        $real = $this->pago(41, [
            'order_id' => 'PED-41',
            'amount_cents' => 2500,
            'method' => 'tarjeta',
            'status' => 'paid',
            'origin' => 'enroll',
            'origin_id' => 41,
            'created_at' => '2026-01-09 11:00:00',
            'paid_at' => '2026-01-09 11:01:00',
        ]);

        $html = PDF_Exporter::build_document([$demo, $real]);

        $this->assertStringContainsString('2 registros', $html, 'el historial sigue enseñando las dos filas');
        $this->assertStringContainsString('1 cobrados', $html, 'el demo no cuenta como cobrado');
        $this->assertStringContainsString('Cobrado: 25,00 €', $html, 'solo el pago real suma al cobrado');
        $this->assertStringNotContainsString('55,00', $html, 'sumar el demo sería inventar dinero cobrado');
        $this->assertStringContainsString('PED-40', $html, 'la fila del demo se queda listada');
        $this->assertStringContainsString('Demo', $html, 'y rotulada como Demo');
    }

    /**
     * Un pago con método `demo` tampoco suma, aunque no lleve `_ceg_demo`.
     */
    public function test_un_pago_con_metodo_demo_tampoco_suma_al_cobrado_del_pdf(): void
    {
        $demo = $this->pago(42, [
            'order_id' => 'PED-42',
            'amount_cents' => 1000,
            'method' => 'demo',
            'status' => 'paid',
            'origin' => 'enroll',
            'origin_id' => 42,
            'created_at' => '2026-01-09 12:00:00',
            'paid_at' => '2026-01-09 12:01:00',
        ]);

        $html = PDF_Exporter::build_document([$demo]);

        $this->assertStringContainsString('0 cobrados', $html);
        $this->assertStringContainsString('Cobrado: 0,00 €', $html, 'un historial con solo demos no ha cobrado nada');
        $this->assertStringNotContainsString('Cobrado: 10,00', $html, 'el importe de la fila demo no se suma al cobrado');
    }

    /**
     * Un reembolso parcial descuenta lo devuelto en la fila y en el total (H-084).
     */
    public function test_el_pdf_descuenta_lo_devuelto_de_un_reembolso_parcial(): void
    {
        $post = $this->pago(30, [
            'order_id' => 'PED-30',
            'amount_cents' => 10000,
            'method' => 'tarjeta',
            'status' => 'partially_refunded',
            'origin' => 'enroll',
            'origin_id' => 30,
            'created_at' => '2026-01-07 10:00:00',
            'paid_at' => '2026-01-07 10:02:00',
            'refunded_cents' => 4000,
        ]);

        $html = PDF_Exporter::build_document([$post]);

        $this->assertStringContainsString('Cobrado: 60,00 €', $html, 'El total descuenta los 40 € devueltos.');
        $this->assertStringNotContainsString('Cobrado: 100,00 €', $html, 'No se suma como cobrado el importe completo.');
        $this->assertStringContainsString('60,00 €', $html);
    }

    /**
     * La columna Email del PDF usa el correo del pagador, no solo el del origen.
     */
    public function test_el_pdf_muestra_el_email_del_pagador_en_un_pago_manual(): void
    {
        $post = $this->pago(31, [
            'order_id' => 'PED-31',
            'amount_cents' => 2500,
            'method' => 'tarjeta',
            'status' => 'paid',
            'origin' => 'manual',
            'origin_id' => 0,
            'created_at' => '2026-01-08 10:00:00',
            'paid_at' => '2026-01-08 10:01:00',
            'payer_email' => 'pagador@example.test',
        ]);

        $html = PDF_Exporter::build_document([$post]);

        $this->assertStringContainsString('pagador@example.test', $html, 'El PDF debe enseñar el email del pagador.');
    }

    public function test_sin_permiso_no_se_exporta_el_pdf(): void
    {
        $GLOBALS['__gw_caps'] = ['convoca_view_payments' => false];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No tienes permisos');

        PDF_Exporter::export([]);
    }

    public function test_sin_la_libreria_dompdf_el_pdf_avisa(): void
    {
        if (class_exists('\Dompdf\Dompdf')) {
            $this->markTestSkipped('Dompdf está instalado en este entorno: la rama del aviso no es alcanzable.');
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Dompdf');

        PDF_Exporter::export([]);
    }
}
