<?php

namespace Tests\Unit\Bulk;

use App\Services\Bulk\BulkDomainParser;
use PHPUnit\Framework\TestCase;

class BulkDomainParserTest extends TestCase
{
    private BulkDomainParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new BulkDomainParser;
    }

    public function test_parse_paste_splits_newlines_commas_and_dedupes(): void
    {
        $result = $this->parser->parsePaste("example.com\nwww.example.com\nfoo.com, bar.com");

        $domains = array_column($result['valid'], 'domain');
        $this->assertSame(['example.com', 'foo.com', 'bar.com'], $domains);
        $this->assertContains('example.com', $result['duplicates']);
        $this->assertFalse($result['over_cap']);
    }

    public function test_invalid_rows_are_reported(): void
    {
        $result = $this->parser->parsePaste("not a domain @@@\nexample.com");

        $this->assertCount(1, $result['valid']);
        $this->assertCount(1, $result['invalid']);
        $this->assertSame('example.com', $result['valid'][0]['domain']);
    }

    public function test_parse_csv_uses_domain_header(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bulk');
        file_put_contents($path, "domain\nexample.com\nwikipedia.org\n");

        $result = $this->parser->parseFile($path, 'domains.csv');
        unlink($path);

        $this->assertSame(['example.com', 'wikipedia.org'], array_column($result['valid'], 'domain'));
    }
}
