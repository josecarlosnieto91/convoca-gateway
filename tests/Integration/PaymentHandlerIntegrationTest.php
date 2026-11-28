<?php
/**
 * Integration tests for Payment_Handler — payment flow.
 * Requires WordPress (tested in CI).
 */

namespace Convoca\Gateway\Tests;

class PaymentHandlerIntegrationTest extends \PHPUnit\Framework\TestCase
{
    public function test_class_exists(): void
    {
        $this->assertTrue(class_exists('Convoca\Gateway\Payment_Handler'));
    }

    public function test_has_process_notification_method(): void
    {
        $this->assertTrue(method_exists('Convoca\Gateway\Payment_Handler', 'process_notification'));
    }

    public function test_has_create_payment_method(): void
    {
        $this->assertTrue(method_exists('Convoca\Gateway\Payment_Handler', 'create_payment'));
    }

    public function test_has_get_payment_link_method(): void
    {
        // El nombre de verdad es build_payment_url(): get_payment_link sigue como alias de compatibilidad
        // (convoca-core#16). Las dos tienen que existir: la segunda la llaman otros plugins del ecosistema.
        $this->assertTrue(method_exists('Convoca\Gateway\Payment_Handler', 'build_payment_url'));
        $this->assertTrue(method_exists('Convoca\Gateway\Payment_Handler', 'get_payment_link'));
    }

}
