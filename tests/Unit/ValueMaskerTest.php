<?php

namespace Brainy\ErrorNotifier\Tests\Unit;

use Brainy\ErrorNotifier\Tests\TestCase;
use Brainy\ErrorNotifier\ValueMasker;

class ValueMaskerTest extends TestCase
{
    public function test_it_masks_sensitive_keys_recursively(): void
    {
        $masker = new ValueMasker([
            'password',
            'token',
            'secret',
            'credit_card',
        ]);

        $payload = [
            'username' => 'john_doe',
            'email' => 'john@example.com',
            'password' => 'supersecret123',
            'nested' => [
                'user_token' => 'xyz-auth-token',
                'description' => 'Normal text',
                'deep' => [
                    'app_secret' => '999888777',
                    'normal_key' => 12345,
                ],
            ],
            'items' => [
                ['credit_card_number' => '4111222233334444'],
            ],
        ];

        $masked = $masker->mask($payload);

        $this->assertEquals('john_doe', $masked['username']);
        $this->assertEquals('john@example.com', $masked['email']);
        $this->assertEquals('********', $masked['password']);
        $this->assertEquals('********', $masked['nested']['user_token']);
        $this->assertEquals('Normal text', $masked['nested']['description']);
        $this->assertEquals('********', $masked['nested']['deep']['app_secret']);
        $this->assertEquals(12345, $masked['nested']['deep']['normal_key']);
        $this->assertEquals('********', $masked['items'][0]['credit_card_number']);
    }

    public function test_default_config_masks_additional_sensitive_keys(): void
    {
        $masker = new ValueMasker(config('error-notifier.mask_keys'));

        $masked = $masker->mask([
            'passwd' => 'a', 'pwd' => 'b', 'otp' => 'c', 'pin' => 'd', 'pin_code' => 'e',
            'cookie' => 'f', 'session_id' => 'g', 'private_key' => 'h', 'credentials' => 'i',
            'signature' => 'j', 'userPassword' => 'k', 'x-api-key' => 'l',
        ]);

        foreach ($masked as $key => $value) {
            $this->assertSame('********', $value, "Key '{$key}' should be masked");
        }
    }

    public function test_short_keys_only_match_whole_segments(): void
    {
        $masker = new ValueMasker(config('error-notifier.mask_keys'));

        $masked = $masker->mask([
            'shipping' => 'express',
            'spinner' => 'on',
            'option' => 'x',
            'user_pin' => '1234',
            'otpCode' => '000000',
        ]);

        $this->assertSame('express', $masked['shipping']);
        $this->assertSame('on', $masked['spinner']);
        $this->assertSame('x', $masked['option']);
        $this->assertSame('********', $masked['user_pin']);
        $this->assertSame('********', $masked['otpCode']);
    }

    public function test_it_masks_query_string_of_url(): void
    {
        $masker = new ValueMasker(['token', 'signature']);

        $this->assertSame(
            'https://example.com/a?token=********&page=2&signature=********',
            $masker->maskUrl('https://example.com/a?token=abc&page=2&signature=xyz')
        );
        $this->assertSame('https://example.com/a', $masker->maskUrl('https://example.com/a'));
    }
}
