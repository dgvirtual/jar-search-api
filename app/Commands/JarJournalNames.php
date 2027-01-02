<?php

namespace App\Commands;

use App\Models\IndividualModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Stores the names of individual enterprises that the registry journal
 * published.
 *
 * The open data of the registry carries only the legal form name for
 * individual enterprises and partnerships, so the real name is scraped from
 * the registry preview page. The information journal prints the real name
 * though, so a person that the journal mentions does not have to be scraped:
 * the name is stored here and the harvester never picks the person up.
 *
 * `jar:journal` runs the same harvest after every journal it processes; this
 * command exists for the backfill and for testing without a new journal.
 *
 * Idempotent: persons that already have a name are left alone.
 */
class JarJournalNames extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:journal-names';
    protected $description = 'Stores the individual enterprise names that the registry journal published.';
    protected $usage       = 'jar:journal-names';

    public function run(array $params)
    {
        $stored = (new IndividualModel())->harvestJournalNames();

        CLI::write(sprintf('Individualių įmonių pavadinimai iš žurnalo: %d', $stored));

        return EXIT_SUCCESS;
    }
}
