<?php

namespace Tests\Unit;

use App\Libraries\RequestLog;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Tests of the daily search log that goes into the report mail.
 *
 * @internal
 */
final class RequestLogTest extends CIUnitTestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir() . '/jar-request-log-test-' . getmypid() . '.log';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }

        parent::tearDown();
    }

    public function testSearchesAreSentAsATableRowEach(): void
    {
        file_put_contents(
            $this->path,
            "2027-01-02 00:03:48 - title=garso fabrikas limit=40\n2027-01-02 00:04:12 - ids=135163499\n"
        );

        $html = (new RequestLog($this->path))->todayTable();

        $this->assertStringContainsString('<th align="left">Laikas</th><th align="left">Užklausa</th>', $html);
        $this->assertStringContainsString(
            '<td style="padding: 2px 8px; white-space: nowrap;">2027-01-02 00:03:48</td>'
            . '<td style="padding: 2px 8px;">title=garso fabrikas limit=40</td>',
            $html
        );
        $this->assertStringContainsString('>2027-01-02 00:04:12</td>', $html);
        $this->assertStringContainsString('>ids=135163499</td>', $html);
        // The mailer turns line breaks into <br>, so the table has to be one
        // line: a break inside it would end up in the middle of the markup.
        $this->assertStringNotContainsString("\n<tr", $html);
    }

    public function testSearchTextIsEscaped(): void
    {
        file_put_contents($this->path, "2027-01-02 00:03:48 - title=<script>alert(1)</script>\n");

        $html = (new RequestLog($this->path))->todayTable();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('title=&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testNoLogYetMeansNoTable(): void
    {
        $this->assertSame('No user searches today.', (new RequestLog($this->path))->todayTable());
    }
}
