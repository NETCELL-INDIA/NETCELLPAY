<?php

namespace Tests\Unit;

use App\Services\FcmHttpV1Service;
use Tests\TestCase;

class FcmTrayPayloadTest extends TestCase
{
    protected function tearDown(): void
    {
        FcmHttpV1Service::fakeHttp(null);
        parent::tearDown();
    }

    public function test_push_is_a_system_notification_when_the_app_is_closed(): void
    {
        $captured = null;
        FcmHttpV1Service::fakeHttp(function (string $url, string $body) use (&$captured) {
            $captured = json_decode($body, true);

            return ['status' => 200, 'body' => json_encode(['name' => 'projects/netcellpay-fe31a/messages/1'])];
        });

        $ok = FcmHttpV1Service::send('device-token', 'Recharge Successful', 'Rs. 10 is successful', ['order_id' => 'RC1'], 9);

        $this->assertTrue($ok);
        $message = $captured['message'];
        $this->assertSame('Recharge Successful', $message['notification']['title']);
        $this->assertSame('Rs. 10 is successful', $message['notification']['body']);
        $this->assertSame('HIGH', $message['android']['priority']);
        $this->assertSame('86400s', $message['android']['ttl']);
        $this->assertSame('PRIORITY_HIGH', $message['android']['notification']['notification_priority']);
        $this->assertSame('PUBLIC', $message['android']['notification']['visibility']);
        $this->assertSame('high_importance_channel', $message['android']['notification']['channel_id']);
        $this->assertSame('Recharge Successful', $message['apns']['payload']['aps']['alert']['title']);
        $this->assertSame('alert', $message['apns']['headers']['apns-push-type']);
    }
}
