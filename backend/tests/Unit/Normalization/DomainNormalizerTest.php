<?php

namespace Tests\Unit\Normalization;

use App\Services\Normalization\DomainNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DomainNormalizerTest extends TestCase
{
    private DomainNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = new DomainNormalizer;
    }

    public static function acceptedCases(): array
    {
        return [
            'bare domain' => ['example.com', 'example.com'],
            'www prefix' => ['www.example.com', 'example.com'],
            'https scheme' => ['https://example.com', 'example.com'],
            'https + www + trailing slash' => ['https://www.example.com/', 'example.com'],
            'path stripped' => ['https://example.com/some/path', 'example.com'],
            // the exact worked example from task(20260819-055811).md §3
            'full url with query string, spec worked example' => [
                'https://www.example.com/blog/article/?utm_source=test',
                'example.com',
            ],
            'uppercase normalized to lowercase' => ['HTTPS://WWW.EXAMPLE.COM', 'example.com'],
            'trailing dot stripped' => ['example.com.', 'example.com'],
            'port stripped' => ['example.com:8080', 'example.com'],
            'fragment stripped' => ['example.com#section', 'example.com'],
            'two-label public suffix, co.uk' => ['www.example.co.uk', 'example.co.uk'],
            'two-label public suffix, com.au' => ['https://shop.example.com.au/products', 'example.com.au'],
            'subdomain rolls up to registrable domain' => ['blog.example.com', 'example.com'],
            'quotes and whitespace from a pasted spreadsheet cell' => ["  \"example.com\"  ", 'example.com'],
            'idn domain converts to punycode' => ['café.com', 'xn--caf-dma.com'],
        ];
    }

    #[DataProvider('acceptedCases')]
    public function test_accepts_and_normalizes(string $input, string $expected): void
    {
        $result = $this->normalizer->normalize($input);

        $this->assertTrue($result->success, "Expected '$input' to be accepted, got rejection: {$result->errorReason}");
        $this->assertSame($expected, $result->domain);
    }

    public static function rejectedCases(): array
    {
        return [
            'empty string' => ['', 'empty_input'],
            'whitespace only' => ['   ', 'empty_input'],
            'ipv4 address' => ['192.168.1.1', 'ip_address_not_domain'],
            'ipv6 address' => ['::1', 'ip_address_not_domain'],
            'localhost' => ['localhost', 'non_public_host'],
            'bare tld' => ['com', 'bare_tld_not_domain'],
            'email address' => ['someone@example.com', 'email_not_domain'],
            'invalid syntax, double hyphen label edge' => ['-example.com', 'invalid_domain_syntax'],
        ];
    }

    #[DataProvider('rejectedCases')]
    public function test_rejects_invalid_input(string $input, string $expectedReason): void
    {
        $result = $this->normalizer->normalize($input);

        $this->assertFalse($result->success, "Expected '$input' to be rejected but it was accepted as: {$result->domain}");
        $this->assertSame($expectedReason, $result->errorReason);
    }

    public function test_same_registrable_domain_from_different_inputs_is_idempotent(): void
    {
        $a = $this->normalizer->normalize('https://www.Example.com/path');
        $b = $this->normalizer->normalize('EXAMPLE.COM.');

        $this->assertTrue($a->success && $b->success);
        $this->assertSame($a->domain, $b->domain);
    }
}
