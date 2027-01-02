<?php

namespace App\Commands;

use App\Libraries\JournalParser;
use App\Models\JournalPublicationModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Builds the index of the registry information journals.
 *
 * The registry publishes one journal per day since January 2017 and lists them
 * newest first at `jar/infleid/publications.do`. The command walks that list
 * page by page (100 journals per page) and stores every publication — oid,
 * date, number — in `journal_publications`, so that the backfill can work
 * through them from the freshest to the oldest.
 *
 * The first run indexes everything; afterwards it stops at the first page that
 * adds nothing, so refreshing the index costs a request or two.
 */
class JarJournalIndex extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:journal-index';
    protected $description = 'Builds the index of the published registry journals.';
    protected $usage       = 'jar:journal-index [--pages N]';
    protected $options     = [
        '--pages' => 'Stop after N index pages (100 journals each).',
    ];

    /**
     * Journals per index page.
     */
    private const PAGE_SIZE = 100;

    /**
     * Safety stop for a list that never ends.
     */
    private const MAX_PAGES = 200;

    public function run(array $params)
    {
        $model   = new JournalPublicationModel();
        $parser  = new JournalParser();
        $request = config('Jar');

        $model->ensureSchema();

        $maxPages = $this->intOption($params, 'pages') ?? self::MAX_PAGES;
        $before   = $model->counts();

        for ($page = 1; $page <= $maxPages; $page++) {
            $html = $this->fetchPage($request->registryUrl($request->journalListPath), $page);

            if ($html === null) {
                CLI::error('Could not read index page ' . $page . '.');

                return EXIT_ERROR;
            }

            $rows = $parser->publicationIndex($html);

            if ($rows === []) {
                break;
            }

            $added = $model->addPublications($rows);
            CLI::write(sprintf('page %d: %d journals, %d new', $page, count($rows), $added));

            // The list is newest first: once a page brings nothing new the
            // rest of the index is there already.
            if ($added === 0) {
                break;
            }
        }

        $after = $model->counts();

        CLI::write(sprintf(
            'Journal index: %d publications (%d new), %d processed, %d pending.',
            $after['total'],
            $after['total'] - $before['total'],
            $after['processed'],
            $after['pending']
        ));

        return EXIT_SUCCESS;
    }

    /**
     * Fetches one page of the publications list.
     */
    private function fetchPage(string $listUrl, int $page): ?string
    {
        $url = $listUrl . '?activePage=' . $page . '&pageSize=' . self::PAGE_SIZE . '&persist=yes';

        $context = stream_context_create([
            'http' => ['timeout' => 30, 'header' => "Accept-Charset: UTF-8\r\n"],
        ]);

        $html = @file_get_contents($url, false, $context);

        return $html === false ? null : $html;
    }

    /**
     * Reads an integer option, given either as `--pages 5` (the way the
     * framework parses options) or as `--pages=5` (the way people type it).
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
