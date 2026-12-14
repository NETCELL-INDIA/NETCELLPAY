<?php

namespace Tests\Unit;

use App\Services\Youpi\YoupiWebhookVerifier;
use Tests\TestCase;

class YoupiWebhookVerifierTest extends TestCase
{
    public function test_accepts_a_matching_signature_and_rejects_the_others(): void
    {
        $secret = 'whsec_test_secret';
        $body = '{"event":"SUCCESS","orderId":"YP1","method":"UPI"}';
        $valid = 'sha256='.hash_hmac('sha256', $body, $secret);

        $this->assertTrue(YoupiWebhookVerifier::matches($body, $valid, $secret));
        $this->assertTrue(YoupiWebhookVerifier::matches($body, strtoupper($valid), $secret));
        $this->assertFalse(YoupiWebhookVerifier::matches($body.' ', $valid, $secret));
        $this->assertFalse(YoupiWebhookVerifier::matches($body, 'sha256='.str_repeat('ab', 32), $secret));
        $this->assertFalse(YoupiWebhookVerifier::matches($body, 'sha256=abcd', $secret));
        $this->assertFalse(YoupiWebhookVerifier::matches($body, null, $secret));
        $this->assertFalse(YoupiWebhookVerifier::matches($body, $valid, ''));
    }

    public function test_checkout_assets_do_not_contain_server_secrets(): void
    {
        $js = (string) file_get_contents(public_path('assets/js/youpi-checkout.js'));
        $blade = (string) file_get_contents(resource_path('views/users/fund/add-money.blade.php'));
        $combined = $js.$blade;

        $this->assertStringNotContainsString('YOUPI_MERCHANT_KEY', $combined);
        $this->assertStringNotContainsString('YOUPI_WEBHOOK_SECRET', $combined);
        $this->assertStringNotContainsString('NETCELL_PG_MERCHANT_KEY', $combined);
        $this->assertStringNotContainsString('NETCELL_PG_WEBHOOK_SECRET', $combined);
        $this->assertStringNotContainsString('mk_live_', $combined);
        $this->assertStringNotContainsString('whsec_', $combined);
    }
}
