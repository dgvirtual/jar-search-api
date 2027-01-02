<?php

namespace App\Commands;

use App\Libraries\JournalParser;
use App\Models\FormModel;
use App\Models\IndividualModel;
use App\Models\JournalPublicationModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Jar;
use Throwable;

/**
 * Imports the names of individual enterprises from the older registry journals.
 *
 * The registry publishes one information journal per day since January 2017
 * and every journal names the individual enterprises and partnerships it
 * mentions. `jar:journal-index` lists them all; this command works through
 * that list batch by batch, the newest journal first, and stores the names of
 * the persons that still have none.
 *
 * Only names are taken from an older journal — the rest of the entry (address,
 * legal status, changes) describes the day of the journal and would overwrite
 * newer data, so it is left alone. A name is only written where the person has
 * no name from any other source yet.
 */
class JarJournalBackfill extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:journal-backfill';
    protected $description = 'Imports individual enterprise names from the older registry journals.';
    protected $usage       = 'jar:journal-backfill [--limit N] [--oid N]';
    protected $options     = [
        '--limit' => 'How many journals to process in this run (default 10).',
        '--oid'   => 'Process one specific journal, whatever its state in the index.',
    ];

    /**
     * Journals per run: a journal download and conversion takes a few seconds,
     * a nightly batch of ten gets through the whole archive in about a year.
     */
    private const DEFAULT_LIMIT = 10;

    public function run(array $params)
    {
        $jar          = config('Jar');
        $publications = new JournalPublicationModel();
        $publications->ensureSchema();

        $individuals = new IndividualModel();
        $formCodes   = (new FormModel())->mapByCode();
        $parser      = new JournalParser();

        // One journal by oid: a spot check of the archive, or a retry of a
        // journal that was marked as not readable.
        $singleOid = $this->intOption($params, 'oid');

        if ($singleOid !== null) {
            $publication = $publications->find($singleOid);

            if ($publication === null) {
                CLI::error('Journal ' . $singleOid . ' is not in the index (run jar:journal-index first).');

                return EXIT_ERROR;
            }

            $this->process($publication, $jar, $parser, $individuals, $formCodes);

            return EXIT_SUCCESS;
        }

        $limit = $this->intOption($params, 'limit') ?? self::DEFAULT_LIMIT;

        if ($publications->pending(1) === []) {
            CLI::write('No journal is waiting to be backfilled.');

            return EXIT_SUCCESS;
        }

        $read    = 0;
        $skipped = 0;
        $stored  = 0;

        // A journal that the daily run already stored is skipped for free, so
        // it does not use up the batch: read until the limit is reached.
        while ($read < $limit) {
            $pending = $publications->pending($limit - $read);

            if ($pending === []) {
                break;
            }

            foreach ($pending as $publication) {
                $outcome = $this->process($publication, $jar, $parser, $individuals, $formCodes);

                if ($outcome['skipped']) {
                    $skipped++;

                    continue;
                }

                $read++;
                $stored += $outcome['names'];

                if ($read >= $limit) {
                    break;
                }
            }
        }

        CLI::write(sprintf(
            'Journal backfill: %d journals read, %d already imported, %d names stored.',
            $read,
            $skipped,
            $stored
        ));

        return EXIT_SUCCESS;
    }

    /**
     * Reads one journal and stores the individual enterprise names it carries.
     *
     * @param array<string, mixed> $publication journal_publications row
     * @param array<string, int>   $formCodes   long form name => code
     *
     * @return array{skipped: bool, names: int}
     */
    private function process(
        array $publication,
        Jar $jar,
        JournalParser $parser,
        IndividualModel $individuals,
        array $formCodes
    ): array {
        $publications = new JournalPublicationModel();
        $oid          = (int) $publication['oid'];

        // The daily journal run already stored the entries of this journal (they
        // are in the journal table), so there is nothing to add.
        if ($this->alreadyImported((string) $publication['number'])) {
            $publications->markProcessed($oid, 'already imported');

            return ['skipped' => true, 'names' => 0];
        }

        $entities = $this->readJournal($jar, $parser, $oid);

        if ($entities === null) {
            $publications->markProcessed($oid, 'not readable');
            CLI::write(
                sprintf('%s (oid %d): could not read the journal.', $publication['number'], $oid),
                'yellow'
            );

            return ['skipped' => false, 'names' => 0];
        }

        $names = $individuals->storeJournalEntities($entities, $formCodes);

        $publications->markProcessed($oid, sprintf('%d entries, %d names', count($entities), $names));

        CLI::write(sprintf(
            '%s  %s  oid %d  entries %d  names %d',
            $publication['published_on'],
            $publication['number'],
            $oid,
            count($entities),
            $names
        ));

        return ['skipped' => false, 'names' => $names];
    }

    /**
     * Downloads one journal, converts its PDF with pdftohtml and parses the
     * registration part of it.
     *
     * @return list<array<string, mixed>>|null null when the journal cannot be read
     */
    private function readJournal(Jar $jar, JournalParser $parser, int $oid): ?array
    {
        $dir = WRITEPATH . 'journal-backfill/' . $oid;

        if (! is_dir($dir) && ! mkdir($dir, 0o775, true) && ! is_dir($dir)) {
            return null;
        }

        try {
            $pdf = @file_get_contents($jar->registryUrl($jar->journalDownloadPath) . $oid, false,
                stream_context_create(['http' => ['timeout' => 120]]));

            if ($pdf === false || $pdf === '') {
                return null;
            }

            file_put_contents($dir . '/content.pdf', $pdf);

            exec('cd ' . escapeshellarg($dir) . ' && pdftohtml -nodrm content.pdf >/dev/null 2>&1');

            $htmlPath = $dir . '/contents.html';

            if (! is_file($htmlPath)) {
                return null;
            }

            return $parser->parseRegistrations((string) file_get_contents($htmlPath));
        } catch (Throwable $e) {
            log_message('warning', 'Journal {oid} could not be read: {message}', [
                'oid'     => $oid,
                'message' => $e->getMessage(),
            ]);

            return null;
        } finally {
            $this->cleanUp($dir);
        }
    }

    /**
     * The daily journal run stores the entries of the journal it processes in
     * the journal table, so the number tells whether a journal was handled.
     */
    private function alreadyImported(string $number): bool
    {
        $db = db_connect();

        if (! $db->tableExists('journal', false)) {
            return false;
        }

        return $db->query('SELECT 1 FROM journal WHERE journal_no = ? LIMIT 1', [$number])->getRowArray() !== null;
    }

    /**
     * Removes the downloaded PDF and the converted HTML of one journal.
     */
    private function cleanUp(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }

    /**
     * Reads an integer option, given either as `--limit 5` (the way the
     * framework parses options) or as `--limit=5` (the way people type it).
     */
    private function intOption(array $params, string $name): ?int
    {
        $value = $params[$name] ?? null;

        if ($value === null) {
            foreach ($params as $param) {
                if (is_string($param) && preg_match('/^--' . preg_quote($name, '/') . '=(\d+)$/', $param, $matches)) {
                    return (int) $matches[1];
                }
            }

            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }
}
