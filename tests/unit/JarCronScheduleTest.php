<?php

namespace Tests\Unit;

use App\Commands\JarCron;
use CodeIgniter\CLI\Commands;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionMethod;

/**
 * Tests of the hourly dispatcher schedule.
 *
 * @internal
 */
final class JarCronScheduleTest extends CIUnitTestCase
{
    public function testTheIndividualCsvIsExportedOnceADay(): void
    {
        $exports = [];

        foreach (range(0, 23) as $hour) {
            foreach ($this->jobsAt($hour) as [$command, $name]) {
                if ($command === 'jar:scrape export') {
                    $exports[] = $hour . ': ' . $name;
                }
            }
        }

        $this->assertSame(['23: individual-export'], $exports);
    }

    public function testTheExportRunsBeforeTheDailyReport(): void
    {
        $commands = array_column($this->jobsAt(23), 0);

        $export = array_search('jar:scrape export', $commands, true);
        $report = array_search('jar:scrape report sendemail', $commands, true);

        $this->assertIsInt($export);
        $this->assertIsInt($report);
        $this->assertLessThan($report, $export);
    }

    /**
     * @return list<array{0: string, 1: string}> command and job name
     */
    private function jobsAt(int $hour): array
    {
        $cron   = new JarCron(service('logger'), new Commands());
        $method = new ReflectionMethod($cron, 'jobs');

        return $method->invoke($cron, $hour, 2, 2);
    }
}
