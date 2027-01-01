<?php

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * Public download of the harvested individual enterprise names.
 */
class Download extends BaseController
{
    /**
     * Serves the CSV export of the `individual` table.
     */
    public function individual(): ResponseInterface
    {
        $csv = WRITEPATH . 'individual.csv';

        if (! is_file($csv) || ! is_readable($csv)) {
            return $this->response->setStatusCode(ResponseInterface::HTTP_NOT_FOUND)
                ->setBody('Individual data file not found.');
        }

        $downloadName = 'individual_' . date('Y-m-d', (int) filemtime($csv)) . '.csv';

        return $this->response->download($csv, null)->setFileName($downloadName);
    }
}
